<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bill_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('transaction_id')->constrained()->cascadeOnDelete();

            $table->enum('type', ['airtime', 'data', 'electricity', 'cable']);
            $table->string('provider'); // e.g. 'mtn', 'ikeja', 'dstv'
            $table->string('recipient'); // phone number, meter number, or smart card number
            $table->string('plan_name')->nullable(); // data bundle or cable package name; null for airtime/electricity
            $table->enum('meter_type', ['prepaid', 'postpaid'])->nullable(); // electricity only

            $table->decimal('amount', 15, 2);
            $table->enum('status', ['successful', 'failed'])->default('successful');
            $table->string('provider_reference')->nullable(); // simulated token/reference
            $table->json('provider_response')->nullable();

            $table->timestamps();

            $table->index(['user_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bill_payments');
    }
};