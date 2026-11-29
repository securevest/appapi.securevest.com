<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per genuine VFD inward-credit notification, stored before processing.
        Schema::create('vfd_inward_credits', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 100)->unique();   // a deposit can only ever be credited once
            $table->string('session_id', 100)->nullable()->index();
            $table->string('account_number', 20)->index();
            $table->decimal('amount', 15, 2);

            $table->string('originator_account_number', 20)->nullable();
            $table->string('originator_account_name')->nullable();
            $table->string('originator_bank', 50)->nullable();
            $table->string('originator_narration')->nullable();
            $table->string('vfd_timestamp', 50)->nullable();

            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->unsignedBigInteger('transaction_id')->nullable();

            $table->string('status', 15)->default('received')->index(); // received, credited, held, ignored, rejected
            $table->text('reason')->nullable();
            $table->decimal('live_balance', 15, 2)->nullable();

            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('alerted_at')->nullable();
            $table->timestamp('credited_at')->nullable();

            $table->json('payload');
            $table->string('ip_address', 45)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vfd_inward_credits');
    }
};