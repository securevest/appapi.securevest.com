<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per outgoing transfer, with the full fee breakdown.
        Schema::create('transfer_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('kind', 10);                              // bank, user
            $table->string('reference', 60)->unique();               // VFD reference of the transfer
            $table->string('fee_reference', 60)->nullable()->unique(); // VFD reference of the fee sweep

            $table->unsignedBigInteger('transaction_id')->nullable();          // sender's debit
            $table->unsignedBigInteger('reversal_transaction_id')->nullable(); // sender's refund, if failed
            $table->unsignedBigInteger('recipient_user_id')->nullable();
            $table->unsignedBigInteger('recipient_transaction_id')->nullable();

            $table->string('bank_code', 20)->nullable();
            $table->string('bank_name')->nullable();
            $table->string('account_number', 20)->nullable();
            $table->string('account_name')->nullable();

            $table->decimal('amount', 15, 2);
            $table->decimal('vfd_charge', 15, 2)->default(0);
            $table->decimal('stamp_duty', 15, 2)->default(0);
            $table->decimal('securevest_fee', 15, 2)->default(0);
            $table->decimal('fee_total', 15, 2)->default(0);
            $table->decimal('total', 15, 2);

            $table->string('status', 15)->default('pending')->index();          // pending, successful, failed
            $table->string('fee_status', 15)->default('not_needed')->index();   // not_needed, pending, swept
            $table->unsignedInteger('fee_attempts')->default(0);
            $table->timestamp('fee_alerted_at')->nullable();

            $table->text('failure_reason')->nullable();
            $table->string('narration')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transfer_orders');
    }
};