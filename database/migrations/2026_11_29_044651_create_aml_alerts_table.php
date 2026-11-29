<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('aml_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            $table->string('rule');          // structuring, pass_through, large_transaction, velocity, frequency
            $table->enum('severity', ['low', 'medium', 'high']);
            $table->string('window_key');    // stops the same alert being raised twice
            $table->string('summary');
            $table->json('details')->nullable(); // amounts, counts, transaction IDs

            $table->enum('status', ['open', 'under_review', 'escalated', 'dismissed'])->default('open');
            $table->foreignId('reviewed_by')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_notes')->nullable();
            $table->timestamp('escalated_at')->nullable(); // when it was sent to VFD-MFB

            $table->timestamps();

            $table->unique(['user_id', 'rule', 'window_key']);
            $table->index(['status', 'severity']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('aml_alerts');
    }
};