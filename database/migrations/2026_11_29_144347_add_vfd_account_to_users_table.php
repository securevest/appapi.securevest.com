<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // The customer's own account at VFD, created at Tier 1 KYC (piece 2).
            $table->string('vfd_account_number', 20)->nullable()->unique()->after('referral_code');
            $table->string('vfd_account_name')->nullable()->after('vfd_account_number');
            $table->timestamp('vfd_account_created_at')->nullable()->after('vfd_account_name');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['vfd_account_number']);
            $table->dropColumn(['vfd_account_number', 'vfd_account_name', 'vfd_account_created_at']);
        });
    }
};