<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Rates and limits set by finance on the dashboard (Settings > Dollar rates).
        Schema::create('fx_settings', function (Blueprint $table) {
            $table->string('key', 50)->primary();
            $table->decimal('value', 15, 2);
            $table->unsignedBigInteger('updated_by_admin_id')->nullable();
            $table->timestamps();
        });

        $now = now();

        // Starting values only. Conversions stay off (FX_ENABLED=false) until
        // finance sets the real rates.
        DB::table('fx_settings')->insert([
            ['key' => 'usd_buy_rate', 'value' => 1650, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'usd_sell_rate', 'value' => 1600, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'max_usd_balance', 'value' => 500, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'min_conversion_usd', 'value' => 1, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'max_rate_age_hours', 'value' => 24, 'created_at' => $now, 'updated_at' => $now],
        ]);

        Schema::create('currency_conversions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->string('reference', 40)->unique();
            $table->string('direction', 20);                 // ngn_to_usd | usd_to_ngn
            $table->decimal('ngn_amount', 15, 2);
            $table->decimal('usd_amount', 15, 2);
            $table->decimal('rate', 15, 2);                  // naira per $1 that was applied
            $table->string('status', 20)->default('reserved'); // reserved | completed | reversed
            $table->string('vfd_reference', 60)->nullable()->unique();
            $table->unsignedBigInteger('debit_transaction_id')->nullable();
            $table->unsignedBigInteger('credit_transaction_id')->nullable();
            $table->unsignedBigInteger('reversal_transaction_id')->nullable();
            $table->string('failure_reason', 1000)->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('currency_conversions');
        Schema::dropIfExists('fx_settings');
    }
};
