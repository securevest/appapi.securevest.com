<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Daily check that each customer's Naira wallet matches their real VFD balance.
 * Matched customers are only counted; anything else is kept as an item.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reconciliation_runs', function (Blueprint $table) {
            $table->id();
            $table->string('status', 20)->default('queued');      // queued | running | completed | failed | skipped
            $table->string('trigger', 20);                        // schedule | admin
            $table->unsignedBigInteger('started_by_admin_id')->nullable();
            $table->unsignedInteger('customers_checked')->default(0);
            $table->unsignedInteger('matched')->default(0);
            $table->unsignedInteger('differences')->default(0);
            $table->unsignedInteger('in_progress')->default(0);
            $table->unsignedInteger('unreachable')->default(0);
            $table->decimal('total_wallet_ngn', 18, 2)->default(0);
            $table->decimal('total_vfd_ngn', 18, 2)->default(0);
            $table->decimal('corporate_balance', 18, 2)->nullable();
            $table->decimal('savings_liability', 18, 2)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->string('error', 1000)->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });

        Schema::create('reconciliation_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reconciliation_run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained();
            $table->string('vfd_account_number', 20);
            $table->decimal('wallet_balance', 15, 2);
            $table->decimal('vfd_balance', 15, 2)->nullable();
            $table->decimal('difference', 15, 2)->nullable();      // VFD minus wallet
            $table->string('outcome', 20);                         // difference | in_progress | unreachable
            $table->json('in_flight')->nullable();                 // what was still waiting for the bank
            $table->string('status', 20)->default('open');         // open | resolved
            $table->unsignedBigInteger('resolved_by_admin_id')->nullable();
            $table->string('resolution_notes', 1000)->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['reconciliation_run_id', 'outcome']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reconciliation_items');
        Schema::dropIfExists('reconciliation_runs');
    }
};
