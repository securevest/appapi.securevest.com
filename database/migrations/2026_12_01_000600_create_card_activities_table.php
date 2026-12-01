<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card activity seen at Swychr (charges, declines, refunds), picked up by
 * cards:sync-activity so customers get an alert without a Swychr webhook.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('card_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('virtual_card_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->string('provider_txn_id', 100);
            $table->string('type', 40)->nullable();
            $table->string('status', 40)->nullable();
            $table->decimal('amount', 15, 2)->default(0);
            $table->string('currency', 3)->default('USD');
            $table->string('merchant', 150)->nullable();
            $table->string('description', 255)->nullable();
            $table->timestamp('occurred_at')->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->timestamps();

            $table->unique(['virtual_card_id', 'provider_txn_id']);
            $table->index(['user_id', 'occurred_at']);
        });

        Schema::table('virtual_cards', function (Blueprint $table) {
            // Null = never checked: the first check saves history without alerting.
            $table->timestamp('activity_synced_at')->nullable()->after('balance_updated_at');
        });
    }

    public function down(): void
    {
        Schema::table('virtual_cards', fn (Blueprint $table) => $table->dropColumn('activity_synced_at'));
        Schema::dropIfExists('card_activities');
    }
};
