<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('account_status_logs', function (Blueprint $table) {
            $table->dropForeign(['changed_by']);
            // changed_by now just stores an admin ID loosely, not a strict FK,
            // since it can reference either an Admin or (rarely) a User acting
            // on their own account — keeping it unconstrained avoids needing
            // a polymorphic column pair for what's a low-volume audit field.
        });
    }

    public function down(): void
    {
        Schema::table('account_status_logs', function (Blueprint $table) {
            $table->foreign('changed_by')->references('id')->on('users')->nullOnDelete();
        });
    }

};
