<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transactions', function (Blueprint $table) {
            $table->id();
            $table->string('reference')->unique(); // your internal reference, e.g. TXN-XXXXXXXX

            $table->foreignId('user_id')->constrained();
            $table->foreignId('transaction_category_id')->nullable()->constrained();
            $table->foreignId('merchant_id')->nullable()->constrained(); // for airtime/data/bills
            $table->foreignId('beneficiary_id')->nullable()->constrained(); // for transfers

            // Direction and nature
            $table->enum('type', ['credit', 'debit']);
            $table->enum('channel', ['app', 'ussd', 'web', 'api'])->default('app');

            // Currency and amounts
            $table->enum('currency', ['NGN', 'USD']);
            $table->decimal('amount', 15, 2);
            $table->decimal('fee', 15, 2)->default(0);
            $table->decimal('total_amount', 15, 2); // amount + fee, for debits

            // Balance snapshots — both currencies captured regardless of which
            // one this transaction moved, so you always have a full picture
            $table->decimal('ngn_balance_before', 15, 2);
            $table->decimal('ngn_balance_after', 15, 2);
            $table->decimal('usd_balance_before', 15, 2);
            $table->decimal('usd_balance_after', 15, 2);

            // Status and lifecycle
            $table->enum('status', ['pending', 'successful', 'failed', 'reversed'])->default('pending');
            $table->string('failure_reason')->nullable();
            $table->timestamp('initiated_at')->useCurrent();
            $table->timestamp('completed_at')->nullable();

            // BaaS partner linkage
            $table->string('provider')->nullable(); // e.g. your BaaS partner's name
            $table->string('provider_reference')->nullable(); // their transaction ID
            $table->json('provider_response')->nullable(); // raw response for debugging/reconciliation

            // Context
            $table->string('narration')->nullable(); // user-facing description
            $table->string('ip_address')->nullable();
            $table->foreignId('device_id')->nullable()->constrained('devices')->nullOnDelete();
            $table->json('metadata')->nullable(); // anything category-specific (e.g. phone number for airtime)

            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['user_id', 'created_at']);
            $table->index('provider_reference');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transactions');
    }
};