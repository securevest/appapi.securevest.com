<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('virtual_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            $table->string('bank_name');
            $table->string('bank_code'); // NIBSS bank code
            $table->string('account_number', 10);
            $table->string('account_name');

            $table->string('provider'); // which simulated/real rail issued this
            $table->string('provider_reference')->nullable(); // their account ID
            $table->json('provider_response')->nullable(); // raw response for audit/debug

            $table->enum('status', ['active', 'inactive', 'failed'])->default('active');
            $table->text('failure_reason')->nullable();

            $table->timestamps();

            $table->unique(['user_id', 'bank_code']); // one account per bank per user
            $table->index('account_number');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('virtual_accounts');
    }
};