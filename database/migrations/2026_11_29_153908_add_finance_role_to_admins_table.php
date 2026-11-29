<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE admins MODIFY role ENUM('super_admin','support','compliance','finance') NOT NULL DEFAULT 'support'");
    }

    public function down(): void
    {
        // Move any finance admins to support first, so the column can shrink.
        DB::table('admins')->where('role', 'finance')->update(['role' => 'support']);

        DB::statement("ALTER TABLE admins MODIFY role ENUM('super_admin','support','compliance') NOT NULL DEFAULT 'support'");
    }
};