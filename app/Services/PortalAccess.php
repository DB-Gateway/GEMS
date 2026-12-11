<?php

namespace App\Services;

class PortalAccess
{
    public function isAdministrator(array $account): bool
    {
        return ($account['source'] ?? null) === config('portal.central_source')
            && $this->canonicalRole($account['user_type'] ?? '') === 'ADMIN';
    }

    public function canonicalRole(string $role): string
    {
        $role = preg_replace('/\s+/', ' ', str_replace(['_', '-'], ' ', strtoupper(trim($role))));

        return match ($role) {
            'ADMIN', 'ADMINISTRATOR', 'SYSTEM ADMIN', 'SYSTEM ADMINISTRATOR', 'GAC ADMINISTRATOR', 'GATEWAY ADMINISTRATOR', 'COMPLIANCE ADMINISTRATOR', 'ITADMIN', 'IT ADMIN' => 'ADMIN',
            'DEPT HEAD SYSTEM ADMIN', 'DEPARTMENT HEAD SYSTEM ADMIN', 'DEPARTMENT HEAD SYSTEM ADMINISTRATOR' => 'ADMIN',
            'ITMANAGER', 'IT MANAGER' => 'ITMANAGER',
            'ITDIVISIONHEAD', 'IT DIVISION HEAD', 'IT DIVISIONHEAD' => 'ITDIVISIONHEAD',
            'GM', 'GENERAL MANAGER' => 'GM',
            'GRM', 'GENERAL RETAIL MANAGER' => 'GRM',
            'BOM', 'BRANCH OPERATIONS MANAGER', 'BUSINESS OPERATIONS MANAGER' => 'BOM',
            'PM MANAGER', 'PM ADMIN' => 'PM MANAGER',
            'DIAL A', 'DIAL A LEAD', 'DIAL LEAD', 'PM SUPPORT' => 'DIAL-A',
            'CE', 'CE SERVICE', 'CUSTOMER EXPERIENCE SERVICE', 'CUSTOMER EXPERIENCE (CE) SERVICE' => 'CE SERVICE',
            'JC', 'JOB CONTROLLER' => 'JOB CONTROLLER',
            'SM', 'SALES MANAGER', 'SALES MGR' => 'SALES MANAGER',
            'WS', 'WS SUP', 'WS.SUP', 'WORKSHOP', 'WORKSHOP SUP', 'WORKSHOP SUPERVISOR', 'WORSHOP SUP' => 'WORKSHOP SUP',
            'ASM', 'ASM(AFTERSALES MANAGER)', 'ASM (AFTERSALES MANAGER)', 'AFTERSALES MANAGER', 'AS MGR' => 'ASM',
            'PARTS', 'PART SUPERVISOR', 'PARTS SUPERVISOR' => 'PARTS SUPERVISOR',
            '5S USERS', '5S UTILITIES', '5S SERVICE', '5S SALES', 'SERVICE 5S', 'SALES 5S', 'UTILITIES', 'UTILITY', 'RESTROOM' => '5S USERS',
            'DEPT SUPPORT', 'DEPARTMENT SUPPORT' => 'DEPT SUPPORT',
            'DEALER', 'DEALERS', 'DEALER USER', 'DEALER USERS' => 'DEALER',
            'LTO SUPERVISOR', 'LTO MANAGER', 'SUPERVISOR' => 'LTO SUPERVISOR',
            'LTO STAFF' => 'LTO STAFF',
            'LTO ADMIN' => 'LTO ADMIN',
            'TECHNICIAN', 'TECHNICIAN USER', 'TECHNICIAN USERS' => 'TECHNICIAN USERS',
            'PICKUP PERSONNEL' => 'PICKUP PERSONNEL',
            'SECURITY OIC' => 'SECURITY OIC',
            'SECURITY GUARD' => 'SECURITY GUARD',
            default => $role,
        };
    }

    // Native module roles retain their own web permissions. Central users use assignments below.
    public function allowedCards(string $role): array
    {
        return match ($this->canonicalRole($role)) {
            'ADMIN', 'ITMANAGER', 'ITDIVISIONHEAD' => config('portal.central_web_cards', []),
            'GM' => ['gac', 'dealer-concern', 'nvpdi', 'pms', 'glps'],
            'GRM', 'BOM' => ['gac', 'dealer-concern', 'nvpdi', 'pms'],
            'PM MANAGER' => ['pms'],
            'DIAL-A' => ['pms', 'dealer-concern'],
            'DEALER' => ['pms', 'dealer-concern', 'glps'],
            'LTO SUPERVISOR', 'LTO STAFF', 'LTO ADMIN' => ['glps'],
            'CE SERVICE', 'JOB CONTROLLER', 'SALES MANAGER', 'WORKSHOP SUP', 'ASM', 'PARTS SUPERVISOR', '5S USERS' => ['gac'],
            'DEPT SUPPORT', 'IT SUPPORT', 'IT SUPERVISOR' => ['dealer-concern'],
            'TECHNICIAN USERS' => ['it-asset'],
            'PICKUP PERSONNEL', 'SECURITY OIC', 'SECURITY GUARD' => ['nvpdi'],
            default => [],
        };
    }

    public function allowedCardsFor(array $account): array
    {
        if (($account['source'] ?? null) === config('portal.central_source')) {
            if (empty($account['id'])) {
                return [];
            }
            $cards = [];
            foreach (config('portal.central_web_cards', []) as $card) {
                $native = app(PortalModuleAccounts::class)->find($account, $card);
                if ($native && $this->nativeSupportsCard($native, $card)) {
                    $cards[] = $card;
                }
            }

            return $cards;
        }

        return array_values(array_filter($this->allowedNativeCards($account['user_type'] ?? ''),
            fn ($card) => $this->nativeSupportsCard($account, $card)
        ));
    }

    public function sourceForCard(string $card): ?string
    {
        $settings = config('portal.cards.'.$card);

        return $settings['mobile_source'] ?? (! empty($settings['module']) ? $card : null);
    }

    public function nativeSupportsCard(array $native, string $card): bool
    {
        return $native['source'] === $this->sourceForCard($card)
            && in_array($card, $this->allowedNativeCards($native['user_type']), true)
            && ($card !== 'pdi-mobile' || in_array($native['user_type'], ['PICKUP PERSONNEL', 'SECURITY OIC', 'SECURITY GUARD'], true));
    }

    private function allowedNativeCards(string $role): array
    {
        // Native role permissions stay independent of central portal assignments.
        $mobile = match ($this->canonicalRole($role)) {
            'ADMIN', 'ITMANAGER', 'ITDIVISIONHEAD' => ['gac-mobile', 'pdi-mobile'],
            'CE SERVICE', 'JOB CONTROLLER', 'SALES MANAGER', 'WORKSHOP SUP', 'ASM', 'PARTS SUPERVISOR', '5S USERS' => ['gac-mobile'],
            'PICKUP PERSONNEL', 'SECURITY OIC', 'SECURITY GUARD' => ['pdi-mobile'],
            default => [],
        };

        return array_merge($this->allowedCards($role), $mobile);
    }
}
