<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("
            ALTER TABLE users MODIFY otp_purpose
            ENUM('email_verification','phone_verification','password_reset','pin_reset','transaction_approval','login','nin_phone_verification','password_change','pin_change')
            NULL
        ");
    }

    public function down(): void
    {
        DB::statement("
            ALTER TABLE users MODIFY otp_purpose
            ENUM('email_verification','phone_verification','password_reset','pin_reset','transaction_approval','login','nin_phone_verification')
            NULL
        ");
    }
};