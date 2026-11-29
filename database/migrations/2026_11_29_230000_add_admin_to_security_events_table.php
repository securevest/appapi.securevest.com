<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Security events can now be about an admin account as well as a customer.
 * Exactly one of user_id / admin_id is set on each row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('security_events', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable()->change();
            $table->foreignId('admin_id')->nullable()->after('user_id')->constrained('admins')->nullOnDelete();
            $table->index(['admin_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::table('security_events', function (Blueprint $table) {
            $table->dropIndex(['admin_id', 'type']);
            $table->dropConstrainedForeignId('admin_id');
            // user_id stays nullable: admin-only rows would block making it required again.
        });
    }
};
