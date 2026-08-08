<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('merchants', function (Blueprint $table) {
            $table->id();
            $table->string('name'); // e.g. "MTN", "DSTV", "Ikeja Electric"
            $table->string('slug')->unique();
            $table->string('logo_url')->nullable();
            $table->foreignId('transaction_category_id')->constrained();
            $table->string('provider_code')->nullable(); // biller code from your BaaS/bills-payment provider
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('merchants');
    }
};