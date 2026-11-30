<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds 'pending' to bill_payments.status and makes it the default.
 *
 * MySQL: the original MODIFY statement. SQLite (local tests): the same
 * change through Laravel's column modifier.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->apply(['pending', 'successful', 'failed'], 'pending');
    }

    public function down(): void
    {
        $this->apply(['successful', 'failed'], 'successful');
    }

    private function apply(array $values, string $default): void
    {
        if (DB::getDriverName() === 'mysql') {
            $list = "'" . implode("', '", $values) . "'";
            DB::statement("ALTER TABLE bill_payments MODIFY status ENUM({$list}) DEFAULT '{$default}'");

            return;
        }

        Schema::table('bill_payments', function (Blueprint $table) use ($values, $default) {
            $table->enum('status', $values)->nullable()->default($default)->change();
        });
    }
};
