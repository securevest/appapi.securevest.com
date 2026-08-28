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
        Schema::table('card_requests', function (Blueprint $table) {
            $table->decimal('balance', 15, 2)->default(0)->after('fee');
        });
    }
    public function down(): void
    {
        Schema::table('card_requests', function (Blueprint $table) {
            $table->dropColumn('balance');
        });
    }
    
};
