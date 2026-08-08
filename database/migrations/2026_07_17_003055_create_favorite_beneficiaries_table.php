<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('favorite_beneficiaries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            // Exactly one of these two should be set — a favorite is
            // either a bank beneficiary or a SecureVest user, never both.
            $table->foreignId('beneficiary_id')->nullable()->constrained('beneficiaries')->cascadeOnDelete();
            $table->foreignId('favorite_user_id')->nullable()->constrained('users')->cascadeOnDelete();

            $table->timestamps();

            $table->unique(['user_id', 'beneficiary_id']);
            $table->unique(['user_id', 'favorite_user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('favorite_beneficiaries');
    }
};