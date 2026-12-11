<?php

namespace Database\Seeders;

use App\Services\PortalScopedUsers;
use Illuminate\Database\Seeder;

class PortalScopedUserSeeder extends Seeder
{
    public function run(PortalScopedUsers $users): void
    {
        $plan = $users->plan();
        foreach ($plan['warnings'] as $warning) {
            $this->command?->warn($warning);
        }
        $result = $users->provision($plan, (string) env('GETMS_BOOTSTRAP_PASSWORD'));
        $this->command?->info("Created {$result['created']} scoped portal users; preserved {$result['preserved']} existing users.");
    }
}
