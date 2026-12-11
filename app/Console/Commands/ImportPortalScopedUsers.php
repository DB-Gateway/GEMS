<?php

namespace App\Console\Commands;

use App\Services\PortalScopedUsers;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use RuntimeException;

class ImportPortalScopedUsers extends Command
{
    protected $signature = 'portal:import-scoped-users {--dry-run : Inspect users without changing the portal database} {--export= : Save the account list to a CSV file without passwords}';

    protected $description = 'Provision department support, dealer, and regional technician portal users from their native accounts';

    public function handle(PortalScopedUsers $users): int
    {
        $plan = $users->plan();
        $this->table(['Role', 'Accounts'], collect($plan['entries'])->countBy('user_type')->map(fn ($count, $role) => [$role, $count])->values());
        foreach ($plan['warnings'] as $warning) {
            $this->warn($warning);
        }
        if (! $this->option('dry-run')) {
            $result = $users->provision($plan, (string) env('GETMS_BOOTSTRAP_PASSWORD'));
            $this->info("Created {$result['created']} portal users; preserved {$result['preserved']} existing imported users.");
        }
        if ($path = $this->option('export')) {
            if (! str_ends_with(strtolower($path), '.csv')) {
                throw new RuntimeException('The export path must end in .csv.');
            }
            File::ensureDirectoryExists(dirname($path));
            $handle = fopen($path, 'wb');
            if (! $handle) {
                throw new RuntimeException('The account export could not be opened.');
            }
            try {
                fputcsv($handle, ['Username', 'Name', 'Role', 'Department / area / branch / region', 'PMS account ID', 'Dealer Concern account ID', 'IT Inventory account ID'], ',', '"', '');
                foreach ($plan['entries'] as $entry) {
                    fputcsv($handle, [$entry['username'], $entry['name'], $entry['user_type'], $entry['scope_label'],
                        $entry['mappings']['pms'] ?? '', $entry['mappings']['dealer-concern'] ?? '', $entry['mappings']['it-asset'] ?? ''], ',', '"', '');
                }
            } finally {
                fclose($handle);
            }
            $this->info('Account list saved to '.$path.'.');
        }

        return self::SUCCESS;
    }
}
