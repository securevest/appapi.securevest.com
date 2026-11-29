<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per movement of money between a wallet and savings.
        // Its reference is the VFD transfer reference, so the two always match.
        Schema::create('savings_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('savings_plan_id')->nullable()->index();
            $table->string('reference', 60)->unique();
            $table->string('direction', 10);            // in: wallet -> savings (out: next piece)
            $table->string('operation', 30);            // create_fixed, create_flexi, top_up, contribution
            $table->decimal('amount', 15, 2);
            $table->string('narration');
            $table->json('payload')->nullable();        // plan details for a plan created on completion
            $table->string('status', 15)->default('reserved')->index(); // reserved, completed, reversed, review
            $table->text('failure_reason')->nullable();
            $table->unsignedBigInteger('wallet_transaction_id')->nullable();
            $table->unsignedBigInteger('reversal_transaction_id')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('savings_movements');
    }
};