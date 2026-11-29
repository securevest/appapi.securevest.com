<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('aml_alert_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('aml_alert_id')->constrained('aml_alerts')->cascadeOnDelete();

            $table->foreignId('admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->string('admin_email')->nullable(); // kept even if the admin is removed

            $table->string('from_status');
            $table->string('to_status');
            $table->text('notes')->nullable();
            $table->json('metadata')->nullable(); // e.g. VFD reference

            $table->timestamp('created_at')->useCurrent();

            $table->index(['aml_alert_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('aml_alert_actions');
    }
};