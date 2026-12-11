<?php

namespace Database\Seeders;

use App\Models\Dealer;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class ActiveBusinessUnitSeeder extends Seeder
{
    /** @var list<int> */
    private const ACTIVE_BUSINESS_UNIT_SOURCE_NUMBERS = [
        106, 107, 108, 109, 110, 111, 112, 113,
        114, 115, 116, 117, 118, 119, 120, 121,
    ];

    /** @var array<int, string> */
    private const USERNAME_OVERRIDES = [
        // `ojmakati` is already assigned to an existing Omoda Jaecoo Makati account.
        110 => 'ojmakati110',
    ];

    /**
     * Add only the newly identified branches. Existing dealer records are
     * deliberately left untouched, including their names and contact data.
     */
    public function run(): void
    {
        $dealers = json_decode(
            file_get_contents(database_path('data/dealers.json')),
            true,
            flags: JSON_THROW_ON_ERROR
        );

        foreach ($dealers as $dealer) {
            if (! in_array($dealer['source_no'], self::ACTIVE_BUSINESS_UNIT_SOURCE_NUMBERS, true)) {
                continue;
            }

            $branch = Dealer::where('source_no', $dealer['source_no'])->first()
                ?? Dealer::where('name', $dealer['name'])->first();

            if (! $branch) {
                $branch = Dealer::create($dealer);
            }

            $username = self::USERNAME_OVERRIDES[$branch->source_no] ?? Str::slug($branch->name, '');
            if (User::withTrashed()->where('dealer_id', $branch->id)->where('role', 'dealer')->exists()
                || User::withTrashed()->where('username', $username)->exists()) {
                continue;
            }

            User::create([
                'dealer_id' => $branch->id,
                'name' => $branch->name,
                'username' => $username,
                'designation' => 'Dealer Representative',
                'role' => 'dealer',
                'is_active' => true,
                'password' => User::defaultPasswordForRole('dealer'),
                'must_change_password' => true,
            ]);
        }
    }
}
