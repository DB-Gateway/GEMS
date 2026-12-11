<?php

namespace App\Services;

use App\Models\AccountAreaAccess;
use App\Models\DealershipBranch;
use App\Models\User;
use App\Support\VehicleBranches;

/** Reads and writes the role/area access tables used by the fee template Import/Export. */
class RoleAccessManager
{
    public const CNC_LABELS = [
        'LUZON' => 'CNC Luzon',
        'SOUTH LUZON' => 'CNC South Luzon',
        'NORTH LUZON' => 'CNC North Luzon',
        'VISMIN' => 'CNC VisMin',
    ];

    /** @return list<array{bu: string, branch: string, label: string, region: string}> */
    public static function dealers(): array
    {
        return collect(VehicleBranches::buEntries())
            ->filter(fn (array $e) => $e['region'] !== null)
            ->map(fn (array $e) => [
                'bu' => $e['bu'],
                'branch' => $e['branch'],
                'label' => $e['business_unit'],
                'region' => $e['region'],
            ])
            ->sortBy(fn (array $e) => $e['bu'].'|'.$e['label'], SORT_NATURAL)
            ->values()
            ->all();
    }

    /** @return array<string, array{lto_admin: bool, central_admin: bool, cnc_groups: list<string>}> */
    public static function accounts(): array
    {
        $map = AccountAreaAccess::map();
        $rows = [];
        foreach (User::REGIONS as $area) {
            $rows[$area] = $map[$area] ?? ['lto_admin' => true, 'central_admin' => true, 'cnc_groups' => []];
        }

        return $rows;
    }

    public static function cncText(array $groups): string
    {
        $labels = [];
        foreach (User::CNC_GROUPS as $g) {
            if (in_array($g, $groups, true)) {
                $labels[] = self::CNC_LABELS[$g];
            }
        }

        return implode(' + ', $labels);
    }

    /** @return list<string>|null null when a token is not a known CNC group */
    public static function parseCnc(string $text): ?array
    {
        $groups = [];
        foreach (preg_split('/[+,\/;]/', $text) as $token) {
            $key = strtoupper(preg_replace('/[^A-Za-z]/', '', preg_replace('/^\s*CNC/i', '', trim($token))));
            if ($key === '') {
                continue;
            }
            $found = null;
            foreach (User::CNC_GROUPS as $g) {
                if (str_replace(' ', '', $g) === $key) {
                    $found = $g;
                }
            }
            if ($found === null) {
                return null;
            }
            $groups[] = $found;
        }

        return array_values(array_unique($groups));
    }

    public static function saveDealerArea(string $branchName, string $region): void
    {
        $entry = VehicleBranches::find($branchName);
        if (! $entry || $entry['region'] === $region) {
            return;
        }

        DealershipBranch::query()->updateOrCreate(
            ['branch' => $entry['branch']],
            ['region' => $region, 'brand' => $entry['brand'], 'label' => $entry['label'] ?? $entry['branch']]
        );

        // Dealer-side accounts follow their branch's area.
        User::query()
            ->whereIn('role', [User::ROLE_DEALERS, User::ROLE_GM, User::ROLE_DEALER_GM])
            ->whereIn('branch', VehicleBranches::namesFor($entry['branch']))
            ->get()
            ->each(fn (User $user) => $user->update(['region' => $region]));

        VehicleBranches::clearCache();
    }

    public static function saveAccountRow(string $area, bool $ltoAdmin, bool $centralAdmin, array $cncGroups): void
    {
        AccountAreaAccess::query()->updateOrCreate(['area' => $area], [
            'lto_admin' => $ltoAdmin,
            'central_admin' => $centralAdmin,
            'cnc_groups' => array_values($cncGroups),
        ]);
        AccountAreaAccess::flush();
    }
}
