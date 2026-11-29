<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admins', function (Blueprint $table) {
            $table->text('totp_secret')->nullable()->after('password_changed_at');          // encrypted
            $table->timestamp('totp_enabled_at')->nullable()->after('totp_secret');
            $table->unsignedBigInteger('totp_last_used_step')->nullable()->after('totp_enabled_at'); // blocks code reuse
            $table->json('totp_backup_codes')->nullable()->after('totp_last_used_step');      // hashes only
        });
    }

    public function down(): void
    {
        Schema::table('admins', function (Blueprint $table) {
            $table->dropColumn(['totp_secret', 'totp_enabled_at', 'totp_last_used_step', 'totp_backup_codes']);
        });
    }
};