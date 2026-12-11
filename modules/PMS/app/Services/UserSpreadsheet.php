<?php

namespace App\Services;

use App\Support\SimpleXlsxWriter;

class UserSpreadsheet
{
    public const HEADERS = [
        'Name',
        'Username',
        'Role / Designation',
        'Dealer / Branch',
    ];

    public function export(iterable $users): string
    {
        $rows = (function () use ($users) {
            foreach ($users as $user) {
                yield [
                    $user->name,
                    $user->username,
                    $user->role_label,
                    $user->dealer?->name ?? ($user->area ?: 'All areas'),
                ];
            }
        })();

        return SimpleXlsxWriter::table(self::HEADERS, $rows, 'Users', [32, 25, 24, 36]);
    }
}
