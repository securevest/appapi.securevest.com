<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transfer_orders', function (Blueprint $table) {
            // SecureVest's earnings: the SecureVest fee on successful bank transfers.
            $table->decimal('profit', 15, 2)->nullable()->after('total');
        });

        // Transfers already completed.
        DB::table('transfer_orders')->where('status', 'successful')->where('kind', 'bank')
            ->update(['profit' => DB::raw('securevest_fee')]);
        DB::table('transfer_orders')->where('status', 'successful')->where('kind', 'user')
            ->update(['profit' => 0]);
    }

    public function down(): void
    {
        Schema::table('transfer_orders', function (Blueprint $table) {
            $table->dropColumn('profit');
        });
    }
};
