<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds the 'finance' admin role.
 *
 * MySQL: the original MODIFY statement. SQLite (local tests): the same
 * change through Laravel's column modifier.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->apply(['super_admin', 'support', 'compliance', 'finance']);
    }

    public function down(): void
    {
        // Move any finance admins to support first, so the column can shrink.
        DB::table('admins')->where('role', 'finance')->update(['role' => 'support']);

        $this->apply(['super_admin', 'support', 'compliance']);
    }

    private function apply(array $values): void
    {
        if (DB::getDriverName() === 'mysql') {
            $list = "'" . implode("','", $values) . "'";
            DB::statement("ALTER TABLE admins MODIFY role ENUM({$list}) NOT NULL DEFAULT 'support'");

            return;
        }

        Schema::table('admins', function (Blueprint $table) use ($values) {
            $table->enum('role', $values)->default('support')->change();
        });
    }
};
