<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->enum('screening_status', ['pending', 'cleared', 'rejected'])->default('pending')->after('tier')->index();
            $table->timestamp('screened_at')->nullable()->after('screening_status');
            $table->unsignedBigInteger('screened_by_admin_id')->nullable()->after('screened_at');
        });

        // Append-only: one row per screening decision, never edited or deleted.
        Schema::create('sanctions_screenings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('admin_id')->index();
            $table->string('admin_name');
            $table->string('admin_email');
            $table->enum('outcome', ['clear', 'potential_match', 'confirmed_match']);
            $table->enum('decision', ['approved', 'rejected']);
            $table->string('previous_status', 20);
            $table->json('lists_checked');
            $table->json('customer_snapshot');   // name and date of birth as screened
            $table->text('notes')->nullable();
            $table->string('evidence_reference')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sanctions_screenings');

        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['screening_status']);
            $table->dropColumn(['screening_status', 'screened_at', 'screened_by_admin_id']);
        });
    }
};