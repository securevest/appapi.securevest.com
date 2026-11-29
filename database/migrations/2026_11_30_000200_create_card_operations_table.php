<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every money operation on a card: create (with first funding), fund, withdraw.
 * The record of what was taken, what the provider said, and how it ended.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('card_operations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('virtual_card_id')->nullable()->constrained('virtual_cards');
            $table->string('reference', 40)->unique();
            $table->string('operation', 20);                  // create | fund | withdraw
            $table->string('card_type', 20)->nullable();      // create only
            $table->decimal('usd_amount', 15, 2);             // to the card, or out of the card
            $table->decimal('usd_fee', 15, 2)->default(0);
            $table->decimal('usd_total', 15, 2);              // create/fund: paid; withdraw: credited (amount - fee)
            $table->string('paid_in', 3)->nullable();         // USD | NGN (create/fund)
            $table->decimal('ngn_amount', 15, 2)->nullable(); // when paid in Naira
            $table->decimal('rate', 15, 2)->nullable();       // naira per $1 applied
            $table->string('status', 20);
            $table->string('vfd_reference', 60)->nullable()->unique();
            $table->string('refund_vfd_reference', 60)->nullable()->unique();
            $table->unsignedSmallInteger('refund_attempts')->default(0);
            $table->json('provider_response')->nullable();    // redacted
            $table->unsignedBigInteger('debit_transaction_id')->nullable();
            $table->unsignedBigInteger('credit_transaction_id')->nullable();
            $table->unsignedBigInteger('reversal_transaction_id')->nullable();
            $table->string('failure_reason', 1000)->nullable();
            $table->unsignedBigInteger('reviewed_by_admin_id')->nullable();
            $table->string('review_notes', 1000)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('card_operations');
    }
};
