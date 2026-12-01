<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Firebase push token of each phone. devices.push_token already exists
 * on some databases, so only what's missing is added.
 */
return new class extends Migration
{
    public function up(): void
    {
        $hasToken = Schema::hasColumn('devices', 'push_token');
        $hasUpdatedAt = Schema::hasColumn('devices', 'push_token_updated_at');

        Schema::table('devices', function (Blueprint $table) use ($hasToken, $hasUpdatedAt) {
            if (!$hasToken) {
                $table->string('push_token', 255)->nullable()->index();
            }
            if (!$hasUpdatedAt) {
                $table->timestamp('push_token_updated_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('devices', 'push_token_updated_at')) {
            Schema::table('devices', fn (Blueprint $table) => $table->dropColumn('push_token_updated_at'));
        }
    }
};
