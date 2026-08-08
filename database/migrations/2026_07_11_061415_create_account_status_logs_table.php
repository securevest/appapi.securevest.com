<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_status_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            $table->enum('status', ['active', 'suspended', 'deactivated'])->comment('status after this change');
            $table->string('reason')->nullable();
            $table->text('notes')->nullable(); // internal compliance/admin notes

            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete(); // admin who made the change, if applicable
            $table->boolean('is_system_generated')->default(false); // e.g. auto-suspended after failed PIN attempts

            $table->timestamp('effective_at')->useCurrent();
            $table->timestamp('lifted_at')->nullable(); // when suspension/deactivation was reversed, if ever

            $table->timestamps();

            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_status_logs');
    }
};