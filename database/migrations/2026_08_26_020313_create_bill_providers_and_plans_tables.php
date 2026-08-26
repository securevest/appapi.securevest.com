<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bill_providers', function (Blueprint $table) {
            $table->id();
            $table->enum('category', ['airtime', 'data', 'electricity', 'cable']);
            $table->string('name'); // "MTN", "Ikeja Electric", "DSTV"
            $table->string('code')->unique(); // "mtn", "ikeja", "dstv"
            $table->string('logo_url')->nullable();
            $table->json('meta')->nullable(); // e.g. phone prefixes for network detection
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('bill_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bill_provider_id')->constrained()->cascadeOnDelete();
            $table->string('name'); // "1GB", "Padi", "Compact Plus"
            $table->string('validity')->nullable(); // "30 days", "1 month"
            $table->decimal('price', 15, 2);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bill_plans');
        Schema::dropIfExists('bill_providers');
    }
};