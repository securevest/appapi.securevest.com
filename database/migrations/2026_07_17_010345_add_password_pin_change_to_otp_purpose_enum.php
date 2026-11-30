<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds 'password_change' and 'pin_change' to users.otp_purpose.
 *
 * MySQL: the original MODIFY statement. SQLite (local tests): the same
 * change through Laravel's column modifier.
 */
return new class extends Migration
{
    private const BEFORE = ['email_verification', 'phone_verification', 'password_reset', 'pin_reset', 'transaction_approval', 'login', 'nin_phone_verification'];
    private const AFTER = ['email_verification', 'phone_verification', 'password_reset', 'pin_reset', 'transaction_approval', 'login', 'nin_phone_verification', 'password_change', 'pin_change'];

    public function up(): void
    {
        $this->apply(self::AFTER);
    }

    public function down(): void
    {
        $this->apply(self::BEFORE);
    }

    private function apply(array $values): void
    {
        if (DB::getDriverName() === 'mysql') {
            $list = "'" . implode("','", $values) . "'";
            DB::statement("ALTER TABLE users MODIFY otp_purpose ENUM({$list}) NULL");

            return;
        }

        Schema::table('users', function (Blueprint $table) use ($values) {
            $table->enum('otp_purpose', $values)->nullable()->change();
        });
    }
};
