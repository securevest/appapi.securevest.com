<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bill settings changed by finance in Settings. Starts with the data plan
 * markup that was in BILLS_DATA_MARKUP (₦20 if it was not set).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bill_settings', function (Blueprint $table) {
            $table->string('key', 50)->primary();
            $table->decimal('value', 15, 2);
            $table->unsignedBigInteger('updated_by_admin_id')->nullable();
            $table->timestamps();
        });

        DB::table('bill_settings')->insert([
            'key' => 'data_markup',
            'value' => max(0, (float) config('bills.data.markup', 20)),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('bill_settings');
    }
};
