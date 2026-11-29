<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Empties every table except reference data, ss for a clean start before launch.
 *
 *   php artisan app:wipe-customer-data
 *       dry run: shows what would be emptied and what is kept
 *
 *   php artisan app:wipe-customer-data --force --confirm=<database name>
 *       does it
 *
 * Take a database snapshot first. This cannot be undone.
 */
class WipeCustomerData extends Command
{
    /** Reference data that survives. Everything else is emptied. */
    private const KEEP = [
        'migrations',
        'savings_settings',
        'card_settings',
        'referral_settings',
        'transaction_categories',
        'bill_providers',
        'bill_plans',
    ];

    protected $signature = 'app:wipe-customer-data
        {--force : Actually empty the tables}
        {--confirm= : Must equal the database name}';

    protected $description = 'Empty all customer, admin and log tables, keeping reference data';

    public function handle(): int
    {
        $database = DB::getDatabaseName();

        $tables = collect(DB::select('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"'))
            ->map(fn ($row) => array_values((array) $row)[0])
            ->sort()
            ->values();

        $wipe = $tables->reject(fn ($t) => in_array($t, self::KEEP, true))->values();
        $keep = $tables->filter(fn ($t) => in_array($t, self::KEEP, true))->values();

        $count = fn (string $t) => (int) DB::table($t)->count();

        $this->info("Database: {$database}");
        $this->table(['Will be EMPTIED', 'Rows'], $wipe->map(fn ($t) => [$t, $count($t)])->all());
        $this->table(['Will be KEPT', 'Rows'], $keep->map(fn ($t) => [$t, $count($t)])->all());

        if (!$this->option('force')) {
            $this->warn('Dry run: nothing changed. To wipe, run with --force --confirm=' . $database);
            return self::SUCCESS;
        }

        if ($this->option('confirm') !== $database) {
            $this->error("Refused: --confirm must equal the database name ({$database}).");
            return self::FAILURE;
        }

        Log::critical('app:wipe-customer-data started', ['database' => $database, 'tables' => $wipe->all()]);

        DB::statement('SET FOREIGN_KEY_CHECKS=0');

        try {
            foreach ($wipe as $table) {
                DB::table($table)->truncate();
                $this->line("emptied {$table}");
            }
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

        // Pending KYC, idempotency keys, locks and cached settings.
        try {
            Cache::flush();
            $this->line('cache flushed');
        } catch (\Throwable $e) {
            $this->warn('Cache flush failed: ' . $e->getMessage());
        }

        Log::critical('app:wipe-customer-data finished', ['database' => $database, 'tables_emptied' => $wipe->count()]);

        $this->info('Done. ' . $wipe->count() . ' table(s) emptied, ' . $keep->count() . ' kept.');

        return self::SUCCESS;
    }
}