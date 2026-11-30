<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Switches super admins turn on and off from the dashboard.
 *
 * vfd: whether SecureVest talks to VFD (transfers, bills, KYC, account
 * opening, reconciliation). Replaces VFD_ENABLED in the server settings;
 * it starts with whatever VFD_ENABLED is when this migration runs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('system_switches', function (Blueprint $table) {
            $table->string('key', 50)->primary();
            $table->boolean('enabled')->default(false);
            $table->string('reason', 500)->nullable();
            $table->unsignedBigInteger('updated_by_admin_id')->nullable();
            $table->timestamps();
        });

        DB::table('system_switches')->insert([
            'key' => 'vfd',
            'enabled' => (bool) config('vfd.enabled', false),
            'reason' => 'Starting value, taken from VFD_ENABLED',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('system_switches');
    }
};
