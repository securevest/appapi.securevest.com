<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();

            // Identity
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('username')->unique();
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('phone_number')->unique()->nullable();
            $table->timestamp('phone_verified_at')->nullable();

            // Auth
            $table->string('password');
            $table->string('pin')->nullable(); // hashed 4-digit transaction PIN
            $table->timestamp('pin_set_at')->nullable();

            // KYC / tiering
            $table->unsignedTinyInteger('tier')->default(0); // 0,1,2,3
            $table->date('date_of_birth')->nullable();
            $table->enum('gender', ['male', 'female', 'other'])->nullable();
            $table->text('nin')->nullable(); // encrypted cast — see model
            $table->timestamp('nin_verified_at')->nullable();
            $table->text('bvn')->nullable(); // encrypted cast — for later tiers
            $table->timestamp('bvn_verified_at')->nullable();
            $table->string('address_line')->nullable();
            $table->string('city')->nullable();
            $table->string('state')->nullable();
            $table->string('country')->default('Nigeria');
            $table->timestamp('address_verified_at')->nullable();
            $table->string('profile_photo_url')->nullable();

            // Wallet balances
            $table->decimal('ngn_balance', 15, 2)->default(0);
            $table->decimal('usd_balance', 15, 2)->default(0);

            // OTP (shared across email verification, password reset, etc.)
            $table->string('otp_code')->nullable();
            $table->timestamp('otp_expires_at')->nullable();
            $table->enum('otp_purpose', [
                'email_verification',
                'phone_verification',
                'password_reset',
                'pin_reset',
                'transaction_approval',
                'login'
            ])->nullable();
            $table->unsignedTinyInteger('otp_attempts')->default(0);

            // Referrals
            $table->string('referral_code')->unique()->nullable();
            $table->foreignId('referred_by')->nullable()->constrained('users')->nullOnDelete();

            // Account status & meta
            $table->enum('status', ['active', 'suspended', 'deactivated'])->default('active');
            $table->string('device_token')->nullable(); // for push notifications
            $table->timestamp('last_login_at')->nullable();
            $table->string('remember_token', 100)->nullable();

            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('users');
    }
};