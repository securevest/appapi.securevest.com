<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One append-only history for every admin setting change (savings, transfers,
 * cards, referrals). Takes over transfer_setting_changes, keeping its rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::rename('transfer_setting_changes', 'setting_changes');

        Schema::table('setting_changes', function (Blueprint $table) {
            $table->string('group', 20)->default('transfers')->after('id');
            $table->decimal('old_value', 15, 2)->nullable()->change();
            $table->index(['group', 'key']);
        });
    }

    public function down(): void
    {
        Schema::table('setting_changes', function (Blueprint $table) {
            $table->dropIndex(['group', 'key']);
            $table->dropColumn('group');
        });

        Schema::rename('setting_changes', 'transfer_setting_changes');
    }
};