<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('savings_plans', function (Blueprint $table) {
            // Target-specific
            $table->string('category')->nullable()->after('title');

            // Shared: Fixed's "disable interest" and Flexi's "Halal option"
            // are the same concept — opting out of interest entirely.
            $table->boolean('interest_disabled')->default(false)->after('interest_rate');

            // Target's custom deduction time-of-day
            $table->boolean('custom_deduction_time')->default(false)->after('auto_debit');
            $table->time('deduction_time')->nullable()->after('custom_deduction_time');

            // Interest actually earned so far — separate from saved_amount,
            // which tracks principal/contributions only.
            $table->decimal('interest_earned', 15, 2)->default(0)->after('saved_amount');
        });
    }

    public function down(): void
    {
        Schema::table('savings_plans', function (Blueprint $table) {
            $table->dropColumn([
                'category',
                'interest_disabled',
                'custom_deduction_time',
                'deduction_time',
                'interest_earned',
            ]);
        });
    }
};