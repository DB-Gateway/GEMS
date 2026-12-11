<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Throwable;

class PortalModuleAccounts
{
    public function __construct(private ModuleAccountRepository $accounts) {}

    public function find(array $portalAccount, string $source): ?array
    {
        if (($portalAccount['source'] ?? null) !== config('portal.central_source')) {
            return null;
        }

        $native = null;
        try {
            $mapping = DB::connection(config('portal.sources.'.config('portal.central_source').'.connection'))
                ->table('portal_module_accounts')
                ->where('user_id', $portalAccount['id'])
                ->where('source', $source)
                ->first();
            if ($mapping) {
                $candidate = $this->accounts->find($source, $mapping->native_user_id);
                if ($candidate && $candidate['user_type'] === $mapping->expected_native_user_type) {
                    $native = $candidate;
                }
            }
        } catch (Throwable) {
            $native = null;
        }

        return $native ?? $this->administratorFallback($portalAccount, $source);
    }

    /**
     * Central administrators own an administrator account in every module; use the
     * first active one when the stored mapping is missing or no longer valid.
     */
    private function administratorFallback(array $portalAccount, string $source): ?array
    {
        $role = $portalAccount['user_type'] ?? '';
        $fallbackRole = config('portal.central_fallback_roles.'.$source);
        if (app(PortalAccess::class)->canonicalRole($role) !== 'ADMIN' || ! $fallbackRole) {
            return null;
        }

        try {
            $candidates = $this->accounts->findByCanonicalRole($source, $fallbackRole);
        } catch (Throwable) {
            return null;
        }

        return $candidates[0] ?? null;
    }
}
