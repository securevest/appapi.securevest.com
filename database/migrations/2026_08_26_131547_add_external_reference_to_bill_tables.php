<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('bill_providers', 'external_reference')) {
            Schema::table('bill_providers', function (Blueprint $table) {
                $table->json('external_reference')->nullable()->after('meta');
            });
        }

        if (!Schema::hasColumn('bill_plans', 'external_reference')) {
            Schema::table('bill_plans', function (Blueprint $table) {
                $table->json('external_reference')->nullable()->after('price');
            });
        }
    }

    public function down(): void
    {
        Schema::table('bill_providers', function (Blueprint $table) {
            $table->dropColumn('external_reference');
        });
        Schema::table('bill_plans', function (Blueprint $table) {
            $table->dropColumn('external_reference');
        });
    }
};