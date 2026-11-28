<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_audit_logs', function (Blueprint $table) {
            $table->id();

            $table->foreignId('admin_id')->nullable()->constrained('admins')->nullOnDelete();
            // Copied at the time of the action, so the record survives even
            // if the admin is later renamed, re-roled or removed.
            $table->string('admin_email')->nullable();
            $table->string('admin_role')->nullable();

            $table->string('action'); // e.g. "POST api/admin/users/{user}/suspend"
            $table->nullableMorphs('target'); // the record acted on, e.g. a User or CardRequest
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->json('metadata')->nullable(); // route params + sanitised input

            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent')->nullable();

            $table->timestamp('created_at')->useCurrent();

            $table->index(['admin_id', 'created_at']);
            $table->index('action');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_audit_logs');
    }
};