<?php

namespace Database\Seeders;

use App\Models\User;
use App\Services\ModuleAccountRepository;
use App\Services\PortalAccess;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Throwable;

class PortalModuleAccountSeeder extends Seeder
{
    public function run(ModuleAccountRepository $accounts, PortalAccess $access): void
    {
        $centralSource = config('portal.central_source');
        $connection = config('portal.sources.'.$centralSource.'.connection');

        User::on($connection)->where('is_active', true)->whereIn('user_type', ['ADMIN', 'ITMANAGER', 'ITDIVISIONHEAD'])->orderBy('id')->each(
            function (User $user) use ($accounts, $access, $connection): void {
                $sources = array_values(array_intersect($access->allowedCards($user->user_type), config('portal.central_web_cards')));
                foreach ($sources as $source) {
                    try {
                        $requiresDivisionIdentity = $source === 'dealer-concern' && $user->user_type === 'ITDIVISIONHEAD';
                        // Native IT supervisors are the IT Manager's signing identity.
                        $managerCandidates = $source === 'dealer-concern' && $user->user_type === 'ITMANAGER'
                            ? $accounts->findByCanonicalRole($source, 'IT SUPERVISOR')
                            : [];
                        $mapping = DB::connection($connection)->table('portal_module_accounts')
                            ->where('user_id', $user->getKey())->where('source', $source)->first();
                        if ($mapping) {
                            // Only stale IT leadership bootstrap mappings may be repaired automatically.
                            // Administrator-selected accounts and scoped user assignments stay unchanged.
                            if (! in_array($user->user_type, ['ITMANAGER', 'ITDIVISIONHEAD'], true) || ! in_array($mapping->match_type, ['exact', 'fallback'], true)) {
                                continue;
                            }
                            $existing = $accounts->find($source, $mapping->native_user_id);
                            if ($existing && $existing['user_type'] === $mapping->expected_native_user_type
                                && (! $requiresDivisionIdentity || $existing['user_type'] === 'ITDIVISIONHEAD')
                                && ($managerCandidates === [] || $existing['user_type'] === 'IT SUPERVISOR')
                                && $access->nativeSupportsCard($existing, $source)) {
                                continue;
                            }
                        }
                        $candidates = $managerCandidates ?: $accounts->findByCanonicalRole($source, $user->user_type);
                        $matchType = 'exact';

                        // Final approval must use a distinct Division Head identity in Dealer Concern.
                        if ($candidates === [] && ! $requiresDivisionIdentity && in_array($user->user_type, config('portal.central_roles_with_fallbacks', []), true)) {
                            $fallbackRole = config('portal.central_fallback_roles.'.$source);
                            $candidates = is_string($fallbackRole)
                                ? $accounts->findByCanonicalRole($source, $fallbackRole)
                                : [];
                            $matchType = 'fallback';
                        }
                    } catch (Throwable) {
                        $this->command?->warn("Could not read {$source} while mapping {$user->username}.");

                        continue;
                    }

                    if ($candidates === []) {
                        $this->command?->warn("No active {$source} account can be mapped to {$user->username}.");

                        continue;
                    }

                    $mapping = DB::connection($connection)->table('portal_module_accounts')
                        ->where('user_id', $user->getKey())
                        ->where('source', $source)
                        ->first();
                    $candidate = collect($candidates)->first(
                        fn (array $account) => (string) $account['id'] === (string) ($mapping->native_user_id ?? '')
                    ) ?? $candidates[0];

                    if ($mapping
                        && (string) $mapping->native_user_id === (string) $candidate['id']
                        && $mapping->expected_native_user_type === $candidate['user_type']
                        && $mapping->match_type === $matchType) {
                        continue;
                    }

                    $values = [
                        'native_user_id' => $candidate['id'],
                        'expected_native_user_type' => $candidate['user_type'],
                        'match_type' => $matchType,
                        'updated_at' => now(),
                    ];
                    if (! $mapping) {
                        $values['created_at'] = now();
                    }
                    DB::connection($connection)->table('portal_module_accounts')->updateOrInsert(
                        ['user_id' => $user->getKey(), 'source' => $source],
                        $values
                    );
                }
            }
        );
    }
}
