<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            $table->string('device_id'); // unique hardware/installation identifier
            $table->enum('platform', ['ios', 'android'])->nullable();
            $table->string('device_model')->nullable(); // e.g. "iPhone 14 Pro", "SM-A135F"
            $table->string('os_version')->nullable(); // e.g. "iOS 17.4", "Android 13"
            $table->string('app_version')->nullable(); // your app's version at time of use
            $table->string('push_token')->nullable(); // FCM/APNs token

            $table->string('ip_address')->nullable();
            $table->string('user_agent')->nullable();

            $table->boolean('is_trusted')->default(false); // e.g. after PIN/OTP confirmed on this device
            $table->timestamp('last_used_at')->nullable();

            $table->timestamps();

            $table->unique(['user_id', 'device_id']);
            $table->index('ip_address');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('devices');
    }
};