<?php

namespace App\Services;

use Illuminate\Support\Str;
use RuntimeException;

class PortalScopedUsers
{
    public function __construct(
        private ModuleAccountRepository $accounts,
        private PortalAdministration $administration
    ) {}

    public function plan(): array
    {
        $gdc = $this->accounts->connection('dealer-concern');
        $pms = $this->accounts->connection('pms');
        $inventory = $this->accounts->connection('it-asset');
        $entries = [];
        $warnings = [];

        $support = $gdc->table('users as u')->leftJoin('departments as d', 'd.name', '=', 'u.department')
            ->whereIn('u.system_role', ['department_support', 'it_support'])->where('u.account_status', 'active')
            ->select('u.id', 'u.name', 'u.department', 'd.code')->orderBy('u.id')->get();
        $departmentCounts = $support->countBy('department');
        foreach ($support as $user) {
            if (! $user->department) {
                $warnings[] = "Support account #{$user->id} has no department; it was skipped.";

                continue;
            }
            $code = $user->code ?: Str::upper(Str::slug($user->department, '_'));
            $suffix = $departmentCounts[$user->department] > 1 ? '.'.$user->id : '';
            $entries[] = $this->entry('DEPT SUPPORT', 'Gateway.DEPTSUPPORT.'.$code.$suffix,
                $user->name, $user->department, 'dealer-concern', $user->id,
                ['dealer-concern' => $user->id]);
        }

        $dealers = $gdc->table('users as u')->join('branches as b', 'b.id', '=', 'u.branch_id')
            ->leftJoin('areas as a', 'a.id', '=', 'u.area_id')
            ->where('u.system_role', 'dealer_user')->where('u.account_status', 'active')
            ->select('u.id', 'u.name', 'u.branch_id', 'b.name as branch', 'b.address', 'a.name as area')->orderBy('u.id')->get();
        $byBranch = $dealers->groupBy(fn ($user) => $this->key($user->branch));
        $assignments = $gdc->table('user_branch_assignments')->get()->groupBy('user_id');
        $matchedGdc = [];

        $pmsDealers = $pms->table('users as u')->leftJoin('dealers as d', 'd.id', '=', 'u.dealer_id')
            ->where('u.role', 'dealer')->where('u.is_active', true)->whereNull('u.deleted_at')
            ->select('u.id', 'u.name', 'u.username', 'd.name as branch', 'd.address', 'd.area')->orderBy('u.id')->get();
        foreach ($pmsDealers as $user) {
            if (! $user->branch) {
                $warnings[] = "PMS dealer account #{$user->id} has no dealership; it was skipped.";

                continue;
            }
            $candidates = $byBranch[$this->key($user->branch)] ?? collect();
            if ($candidates->isEmpty()) {
                $address = $this->key($user->address ?? '');
                $candidates = $dealers->filter(function ($candidate) use ($address) {
                    $nativeAddress = $this->key($candidate->address ?? '');

                    // A unique full street address also identifies sites renamed in one module.
                    return strlen($address) >= 24 && strlen($nativeAddress) >= 24
                        && (str_contains($address, $nativeAddress) || str_contains($nativeAddress, $address));
                })->values();
            }
            $mappings = ['pms' => $user->id];
            $scope = $user->area.' · '.$user->branch;
            if ($candidates->count() === 1) {
                $native = $candidates->first();
                $mappings['dealer-concern'] = $native->id;
                $matchedGdc[$native->id] = true;
                $scope = $native->area.' · '.$native->branch;
                $branchCount = count($assignments[$native->id] ?? []);
                if ($branchCount > 1) {
                    $scope .= ' · '.$branchCount.' assigned branches';
                }
            } else {
                $warnings[] = "PMS dealer {$user->username}: no unique Dealer Concern branch match; only PMS was assigned.";
            }
            $entries[] = $this->entry('DEALER', 'Gateway.DEALER.'.$user->username,
                $user->name, $scope, 'pms', $user->id, $mappings);
        }

        foreach ($dealers as $user) {
            if (isset($matchedGdc[$user->id])) {
                continue;
            }
            $entries[] = $this->entry('DEALER', 'Gateway.DEALER.GDC.'.$user->id,
                $user->name, $user->area.' · '.$user->branch, 'dealer-concern', $user->id,
                ['dealer-concern' => $user->id]);
            $warnings[] = "Dealer Concern account #{$user->id} has no matched PMS account; only Dealer Concern was assigned.";
        }

        $technicians = $inventory->table('users')->where('is_admin', false)
            ->whereIn('assigned_region', ['NCR', 'Visayas', 'Mindanao'])->orderBy('id')->get(['id', 'name', 'assigned_region']);
        $regionCounts = $technicians->countBy('assigned_region');
        foreach ($technicians as $user) {
            $suffix = $regionCounts[$user->assigned_region] > 1 ? '.'.$user->id : '';
            $entries[] = $this->entry('TECHNICIAN USERS', 'Gateway.TECHNICIAN.'.Str::upper($user->assigned_region).$suffix,
                $user->name, $user->assigned_region, 'it-asset', $user->id, ['it-asset' => $user->id]);
        }

        return compact('entries', 'warnings');
    }

    public function provision(array $plan, string $password): array
    {
        if (strlen($password) < 12 || strlen($password) > 72) {
            throw new RuntimeException('GETMS_BOOTSTRAP_PASSWORD must contain between 12 and 72 bytes.');
        }
        $connection = $this->administration->connection();

        return $connection->transaction(function () use ($connection, $plan, $password) {
            $created = 0;
            $preserved = 0;
            foreach ($plan['entries'] as $entry) {
                $existing = $connection->table('users')->where('provisioned_source', $entry['provisioned_source'])
                    ->where('provisioned_native_user_id', $entry['provisioned_native_user_id'])->first();
                if ($existing) {
                    // Repeated imports preserve administrator edits, password changes, and removed assignments.
                    $preserved++;

                    continue;
                }
                if ($connection->table('users')->whereRaw('LOWER(username) = ?', [Str::lower($entry['username'])])
                    ->orWhereRaw('LOWER(email) = ?', [Str::lower($entry['email'])])->exists()) {
                    throw new RuntimeException("Portal identity {$entry['username']} already exists outside this import. No accounts were changed.");
                }
                $mappings = $entry['mappings'];
                unset($entry['mappings']);
                $userId = $connection->table('users')->insertGetId($entry + [
                    'password' => password_hash($password, PASSWORD_BCRYPT, ['cost' => config('hashing.bcrypt.rounds', 12)]),
                    'is_active' => true, 'must_change_password' => true, 'created_at' => now(), 'updated_at' => now(),
                ]);
                foreach ($mappings as $source => $nativeId) {
                    $native = $this->accounts->find($source, $nativeId);
                    if (! $native || ! app(PortalAccess::class)->nativeSupportsCard($native, $source)) {
                        throw new RuntimeException("Native {$source} account #{$nativeId} is no longer permitted. No accounts were changed.");
                    }
                    $connection->table('portal_module_accounts')->insert([
                        'user_id' => $userId, 'source' => $source, 'native_user_id' => $nativeId,
                        'expected_native_user_type' => $native['user_type'], 'match_type' => 'scoped-import',
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
                $created++;
            }

            // Replace the old single-account role examples only after the real users exist.
            foreach (['Gateway.DEPTSUPPORT' => 'DEPT SUPPORT', 'Gateway.DEALER' => 'DEALER', 'Gateway.TECHNICIAN' => 'TECHNICIAN USERS'] as $username => $role) {
                if (collect($plan['entries'])->contains('user_type', $role)) {
                    $connection->table('users')->where('username', $username)->where('user_type', $role)
                        ->whereNull('provisioned_source')->update(['is_active' => false, 'updated_at' => now()]);
                }
            }

            return compact('created', 'preserved');
        });
    }

    private function entry(string $role, string $username, string $name, string $scope, string $source, int $id, array $mappings): array
    {
        $username = preg_replace('/[^A-Za-z0-9._-]/', '.', $username);

        return [
            'name' => $name, 'username' => $username, 'email' => Str::lower($username).'@gateway.local',
            'user_type' => $role, 'scope_label' => $scope,
            'provisioned_source' => $source, 'provisioned_native_user_id' => $id, 'mappings' => $mappings,
        ];
    }

    private function key(string $value): string
    {
        return preg_replace('/[^a-z0-9]/', '', Str::lower(Str::ascii($value)));
    }
}
