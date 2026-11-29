<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Calculated automatically by aml:score-customers.
            $table->unsignedTinyInteger('risk_score')->nullable()->after('status');
            $table->enum('risk_level', ['low', 'medium', 'high'])->nullable()->after('risk_score');
            $table->json('risk_factors')->nullable()->after('risk_level');
            $table->timestamp('risk_assessed_at')->nullable()->after('risk_factors');

            // Manual decision by the MLCO; takes precedence over risk_level.
            $table->enum('risk_override_level', ['low', 'medium', 'high'])->nullable()->after('risk_assessed_at');
            $table->string('risk_override_reason', 500)->nullable()->after('risk_override_level');
            $table->foreignId('risk_override_by')->nullable()->after('risk_override_reason')
                ->constrained('admins')->nullOnDelete();
            $table->timestamp('risk_override_at')->nullable()->after('risk_override_by');

            $table->index('risk_level');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('risk_override_by');
            $table->dropIndex(['risk_level']);
            $table->dropColumn([
                'risk_score', 'risk_level', 'risk_factors', 'risk_assessed_at',
                'risk_override_level', 'risk_override_reason', 'risk_override_at',
            ]);
        });
    }
};