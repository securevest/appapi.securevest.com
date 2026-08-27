<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('card_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->enum('card_type', ['virtual', 'physical']);
            $table->enum('currency', ['NGN', 'USD']);
            $table->string('scheme'); // 'Verve' or 'Visa'

            // Physical-only fields
            $table->string('delivery_address')->nullable();
            $table->string('delivery_city')->nullable();
            $table->string('delivery_state')->nullable();

            // Fee actually charged at request time (0 for physical, until
            // Sudo's sales-negotiated pricing is known)
            $table->decimal('fee', 10, 2)->default(0);
            $table->foreignId('transaction_id')->nullable()->constrained()->nullOnDelete();

            // Lifecycle: virtual cards can auto-progress to 'issued' once
            // Sudo's API is integrated; physical cards stay 'pending'
            // until an admin manually fulfills them.
            $table->enum('status', ['pending', 'processing', 'issued', 'rejected'])->default('pending');
            $table->text('admin_notes')->nullable();
            $table->foreignId('fulfilled_by')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamp('fulfilled_at')->nullable();

            // Sudo card reference once actually issued
            $table->string('sudo_card_id')->nullable();
            $table->string('masked_pan')->nullable(); // e.g. "5399 •••• •••• 4471"

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('card_requests');
    }
};