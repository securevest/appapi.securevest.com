<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A card frozen by SecureVest (suspected fraud) can only be unfrozen by an admin. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('virtual_cards', function (Blueprint $table) {
            $table->timestamp('frozen_by_admin_at')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('virtual_cards', function (Blueprint $table) {
            $table->dropColumn('frozen_by_admin_at');
        });
    }
};
