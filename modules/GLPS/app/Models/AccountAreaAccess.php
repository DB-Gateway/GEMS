<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class AccountAreaAccess extends Model
{
    protected $table = 'account_area_access';

    protected $fillable = ['area', 'lto_admin', 'central_admin', 'cnc_groups'];

    protected function casts(): array
    {
        return [
            'lto_admin' => 'boolean',
            'central_admin' => 'boolean',
            'cnc_groups' => 'array',
        ];
    }

    private static ?array $cache = null;

    public static function flush(): void
    {
        self::$cache = null;
    }

    /** @return array<string, array{lto_admin: bool, central_admin: bool, cnc_groups: list<string>}> keyed by area */
    public static function map(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        $map = [];
        try {
            if (Schema::hasTable('account_area_access')) {
                foreach (self::query()->get() as $row) {
                    $map[$row->area] = [
                        'lto_admin' => (bool) $row->lto_admin,
                        'central_admin' => (bool) $row->central_admin,
                        'cnc_groups' => array_values($row->cnc_groups ?? []),
                    ];
                }
            }
        } catch (\Throwable $e) {
        }

        return self::$cache = $map;
    }

    /** CNC group => list of areas, or null when the table is unavailable. */
    public static function cncAreaMap(): ?array
    {
        $map = self::map();
        if ($map === []) {
            return null;
        }

        $groups = [];
        foreach (User::CNC_GROUPS as $group) {
            $groups[$group] = [];
        }
        foreach ($map as $area => $row) {
            foreach ($row['cnc_groups'] as $group) {
                $groups[$group][] = $area;
            }
        }

        return $groups;
    }

    public static function roleAllowsArea(string $column, ?string $area): bool
    {
        $map = self::map();
        if ($map === [] || $area === null || $area === '') {
            return true;
        }

        return (bool) ($map[$area][$column] ?? false);
    }
}
