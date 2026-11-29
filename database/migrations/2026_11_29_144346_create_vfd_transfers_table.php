<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vfd_transfers', function (Blueprint $table) {
            $table->id();

            // Financial history must never disappear with a user row.
            $table->foreignId('user_id')->constrained()->restrictOnDelete();

            $table->string('reference', 60)->unique(); // same reference = same movement, never sent twice
            $table->string('direction', 30);           // debit_to_pool, credit_from_pool, user_to_user, user_to_bank
            $table->string('transfer_kind', 10);       // intra, inter
            $table->string('purpose', 50);             // savings_deposit, savings_withdrawal, transfer, ...

            $table->string('from_account', 20);
            $table->string('to_account', 20);
            $table->string('to_bank_code', 20)->nullable();
            $table->string('to_name')->nullable();

            $table->decimal('amount', 15, 2);
            $table->string('status', 15)->default('pending'); // pending, successful, failed
            $table->text('failure_reason')->nullable();

            $table->string('vfd_code', 10)->nullable();
            $table->string('vfd_reference')->nullable();
            $table->string('session_id')->nullable();
            $table->string('narration')->nullable();
            $table->json('response')->nullable();

            $table->unsignedInteger('check_attempts')->default(0);
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('stale_alerted_at')->nullable();
            $table->timestamp('completed_at')->nullable();

            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['user_id', 'created_at']);
            $table->index('session_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vfd_transfers');
    }
};