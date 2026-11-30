<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tier 3: the customer's address and proof document, waiting for a
 * compliance officer to approve or reject it in the dashboard.
 *
 * The document itself lives on the private KYC disk; only its path is here.
 * Rows are kept after a decision as evidence of the check.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kyc_address_submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();

            $table->string('address_line', 255);
            $table->string('city', 100);
            $table->string('state', 50);

            $table->string('document_type', 30);      // utility_bill, bank_statement, tenancy_agreement, government_letter
            $table->date('document_date');            // date printed on the document
            $table->string('document_disk', 30);
            $table->string('document_path', 255);
            $table->string('document_mime', 50);
            $table->unsignedInteger('document_size');

            $table->string('status', 20)->default('pending'); // pending, approved, rejected
            $table->foreignId('reviewed_by')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('rejection_reason', 500)->nullable(); // shown to the customer
            $table->text('review_notes')->nullable();            // internal only

            $table->string('vfd_upgrade_error', 255)->nullable();
            $table->timestamp('vfd_upgraded_at')->nullable();

            $table->string('ip_address', 45)->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kyc_address_submissions');
    }
};
