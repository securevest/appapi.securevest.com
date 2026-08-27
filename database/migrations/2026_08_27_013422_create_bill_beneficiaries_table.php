<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bill_beneficiaries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->enum('type', ['airtime', 'data']);
            $table->string('provider'); // bill_providers.code at time of save
            $table->string('recipient'); // phone number
            $table->string('label')->nullable(); // optional custom nickname
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'type', 'recipient']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bill_beneficiaries');
    }
};