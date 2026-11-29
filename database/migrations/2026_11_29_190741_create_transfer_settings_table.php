<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transfer_settings', function (Blueprint $table) {
            $table->string('key', 50)->primary();
            $table->string('label');
            $table->string('description', 500)->nullable();
            $table->decimal('value', 15, 2);
            $table->decimal('min_value', 15, 2)->default(0);
            $table->decimal('max_value', 15, 2);
            $table->unsignedBigInteger('updated_by_admin_id')->nullable();
            $table->timestamps();
        });

        // Append-only history of every change.
        Schema::create('transfer_setting_changes', function (Blueprint $table) {
            $table->id();
            $table->string('key', 50)->index();
            $table->decimal('old_value', 15, 2);
            $table->decimal('new_value', 15, 2);
            $table->string('reason', 500);
            $table->unsignedBigInteger('admin_id');
            $table->string('admin_name');
            $table->string('admin_email');
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        $now = now();

        DB::table('transfer_settings')->insert([
            [
                'key' => 'securevest_fee',
                'label' => 'SecureVest transfer fee',
                'description' => "SecureVest's own charge on each bank transfer, added to VFD's charge.",
                'value' => 5, 'min_value' => 0, 'max_value' => 1000,
                'created_at' => $now, 'updated_at' => $now,
            ],
            [
                'key' => 'vfd_charge',
                'label' => 'VFD transfer charge',
                'description' => 'What VFD charges SecureVest for each bank transfer. Change this only when VFD changes its pricing.',
                'value' => 10, 'min_value' => 0, 'max_value' => 500,
                'created_at' => $now, 'updated_at' => $now,
            ],
            [
                'key' => 'stamp_duty',
                'label' => 'Stamp duty',
                'description' => 'Electronic money transfer levy, charged on bank transfers at or above the threshold.',
                'value' => 50, 'min_value' => 0, 'max_value' => 500,
                'created_at' => $now, 'updated_at' => $now,
            ],
            [
                'key' => 'stamp_duty_threshold',
                'label' => 'Stamp duty applies from',
                'description' => 'Bank transfers of this amount or more pay stamp duty.',
                'value' => 10000, 'min_value' => 0, 'max_value' => 10000000,
                'created_at' => $now, 'updated_at' => $now,
            ],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('transfer_setting_changes');
        Schema::dropIfExists('transfer_settings');
    }
};