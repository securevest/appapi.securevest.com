<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Support contact details shown in the app, set from the dashboard.
 * Starts with the defaults in config/support.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_settings', function (Blueprint $table) {
            $table->string('key', 30)->primary();
            $table->string('value', 150)->nullable();
            $table->unsignedBigInteger('updated_by_admin_id')->nullable();
            $table->timestamps();
        });

        foreach (config('support.defaults') as $key => $value) {
            DB::table('support_settings')->insert([
                'key' => $key,
                'value' => $value,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('support_settings');
    }
};
