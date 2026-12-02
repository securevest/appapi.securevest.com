<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * cards: whether customers can use SecureVest dollar cards. Replaces
 * CARDS_ENABLED in the server settings; it starts with whatever
 * CARDS_ENABLED is when this migration runs.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('system_switches')->insertOrIgnore([
            'key' => 'cards',
            'enabled' => (bool) config('cards.enabled', false),
            'reason' => 'Starting value, taken from CARDS_ENABLED',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('system_switches')->where('key', 'cards')->delete();
    }
};
