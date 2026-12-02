<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * aml_alerts.rule becomes a plain string, so new rules (tier_balance_exceeded)
 * can be raised. The allowed values live in App\Models\AmlAlert::RULES.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('aml_alerts', function (Blueprint $table) {
            $table->string('rule', 50)->change();
        });
    }

    public function down(): void
    {
        // Left as a string: narrowing it back could fail on existing rows.
    }
};
