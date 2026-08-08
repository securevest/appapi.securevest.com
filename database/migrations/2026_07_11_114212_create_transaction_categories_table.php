<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transaction_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name'); // e.g. "Savings", "Airtime", "Data", "Electricity", "Transfer"
            $table->string('slug')->unique(); // e.g. "savings", "airtime", "transfer"
            $table->string('icon')->nullable(); // icon identifier for the app UI
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transaction_categories');
    }
};