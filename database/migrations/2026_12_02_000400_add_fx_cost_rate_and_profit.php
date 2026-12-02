<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Finance sets this on the dashboard; 0 = not set yet (no profit recorded).
        if (!DB::table('fx_settings')->where('key', 'usd_cost_rate')->exists()) {
            DB::table('fx_settings')->insert([
                'key' => 'usd_cost_rate',
                'value' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        Schema::table('currency_conversions', function (Blueprint $table) {
            $table->decimal('cost_rate', 15, 2)->nullable()->after('rate'); // what SecureVest paid for $1
            $table->decimal('profit', 15, 2)->nullable()->after('cost_rate');
        });
    }

    public function down(): void
    {
        Schema::table('currency_conversions', function (Blueprint $table) {
            $table->dropColumn(['cost_rate', 'profit']);
        });

        DB::table('fx_settings')->where('key', 'usd_cost_rate')->delete();
    }
};
