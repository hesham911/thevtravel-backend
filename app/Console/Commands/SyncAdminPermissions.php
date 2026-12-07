<?php

namespace App\Console\Commands;

use App\Support\Authorization\AdminPermissionSync;
use Illuminate\Console\Command;

/**
 * Brings this database's admin permissions up to the catalogue.
 *
 * Safe to run at any time and on any installation: it only ever creates what
 * is missing and refreshes labels, and the only role it writes to is
 * `super_admin`. The catalogue migration runs the same operation, so an
 * ordinary deployment needs nothing here — this exists for an operator who
 * wants to check or repair an installation without a migration.
 */
class SyncAdminPermissions extends Command
{
    protected $signature = 'permissions:sync {--dry-run : Report what would change and write nothing}';

    protected $description = 'Create any admin permissions this database is missing and top up the super admin role';

    public function handle(AdminPermissionSync $sync): int
    {
        if ($this->option('dry-run')) {
            $missing = $sync->missing();

            if ($missing === []) {
                $this->info('Permission catalogue is already complete.');

                return self::SUCCESS;
            }

            $this->warn(count($missing).' permission(s) missing from this database:');
            foreach ($missing as $name) {
                $this->line("  - {$name}");
            }

            return self::SUCCESS;
        }

        $result = $sync->run();

        if ($result['created'] === [] && $result['granted_to_super_admin'] === []) {
            $this->info('Permission catalogue is already complete. Nothing changed.');

            return self::SUCCESS;
        }

        foreach ($result['created'] as $name) {
            $this->line("Created permission: {$name}");
        }

        foreach ($result['granted_to_super_admin'] as $name) {
            $this->line("Granted to super_admin: {$name}");
        }

        $this->info('Permission catalogue synchronised.');

        return self::SUCCESS;
    }
}
