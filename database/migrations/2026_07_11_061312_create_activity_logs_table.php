<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();

            $table->string('action'); // e.g. 'login', 'pin_verified', 'kyc_submitted', 'transfer_initiated'
            $table->string('description')->nullable(); // human-readable detail
            $table->json('metadata')->nullable(); // structured extra data (amounts, IDs, etc.)

            $table->string('ip_address')->nullable();
            $table->string('user_agent')->nullable();
            $table->foreignId('device_id')->nullable()->constrained('devices')->nullOnDelete();

            // Polymorphic subject — lets a log entry point at any related model
            // (e.g. a Transaction, a KycVerification) without a table per action type
            $table->nullableMorphs('subject');

            $table->timestamp('created_at')->useCurrent();

            $table->index(['user_id', 'action']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_logs');
    }
};