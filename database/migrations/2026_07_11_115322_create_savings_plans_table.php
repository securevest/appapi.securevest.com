<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('savings_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            $table->enum('type', ['fixed', 'flexi', 'target']);
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('icon')->nullable();

            $table->enum('currency', ['NGN', 'USD'])->default('NGN');
            $table->decimal('saved_amount', 15, 2)->default(0);

            // Target-specific
            $table->decimal('target_amount', 15, 2)->nullable();
            $table->date('target_date')->nullable();
            $table->enum('frequency', ['one_time', 'daily', 'weekly', 'monthly'])->nullable();
            $table->decimal('contribution_amount', 15, 2)->nullable();
            $table->date('next_contribution_date')->nullable();
            $table->boolean('auto_debit')->default(false);

            // Fixed-specific
            $table->decimal('principal_amount', 15, 2)->nullable(); // initial lump sum
            $table->decimal('interest_rate', 5, 2)->nullable(); // annual %, e.g. 12.50
            $table->unsignedSmallInteger('tenure_days')->nullable(); // 30, 60, 90, 180, 365
            $table->date('start_date')->nullable();
            $table->date('maturity_date')->nullable();
            $table->decimal('early_withdrawal_penalty_rate', 5, 2)->nullable(); // % penalty
            $table->boolean('auto_renew')->default(false);

            // Shared lifecycle
            $table->boolean('is_locked')->default(false);
            $table->enum('status', ['active', 'completed', 'cancelled', 'withdrawn', 'matured'])->default('active');
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index(['user_id', 'type', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('savings_plans');
    }
};