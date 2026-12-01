<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * New-device checks start now. Every phone already signed in is trusted, so
 * nobody is asked for a selfie on the day this goes live.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('devices')->update(['is_trusted' => true]);
    }

    public function down(): void
    {
        // Nothing to undo: trust was already the behaviour before.
    }
};
