<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('beneficiaries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            $table->string('account_number');
            $table->string('account_name');
            $table->string('bank_name');
            $table->string('bank_code')->nullable(); // NIBSS bank code, from your BaaS partner
            $table->boolean('is_favorite')->default(false);
            $table->timestamp('last_used_at')->nullable();

            $table->timestamps();

            $table->unique(['user_id', 'account_number', 'bank_code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('beneficiaries');
    }
};