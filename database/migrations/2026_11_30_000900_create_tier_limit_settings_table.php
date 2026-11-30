<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Daily limits and maximum balances per KYC tier, changed by admins in
 * Settings. Starting values are the ones agreed with VFD.
 *
 * tier_3_max_balance = 0 means no cap.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tier_limit_settings', function (Blueprint $table) {
            $table->string('key', 50)->primary();
            $table->decimal('value', 15, 2);
            $table->unsignedBigInteger('updated_by_admin_id')->nullable();
            $table->timestamps();
        });

        $now = now();

        DB::table('tier_limit_settings')->insert([
            ['key' => 'tier_1_daily_limit', 'value' => 50000, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'tier_2_daily_limit', 'value' => 200000, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'tier_3_daily_limit', 'value' => 1000000, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'tier_1_max_balance', 'value' => 300000, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'tier_2_max_balance', 'value' => 500000, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'tier_3_max_balance', 'value' => 0, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('tier_limit_settings');
    }
};
