<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * bill_payments becomes the full record of a bill: what was taken, the VFD
 * move, what the provider said, the refund, and any admin review.
 *
 * The old status column only allowed 'successful' and 'failed', so the
 * 'pending' the old code wrote could not be saved. Status is now free text.
 * transaction_id stays: it is the wallet debit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bill_payments', function (Blueprint $table) {
            $table->string('type', 20)->change();
            $table->string('meter_type', 20)->nullable()->change();
            $table->string('status', 20)->default('charging')->change();
        });

        Schema::table('bill_payments', function (Blueprint $table) {
            $table->string('reference', 40)->nullable()->unique()->after('transaction_id');
            $table->foreignId('bill_provider_id')->nullable()->after('provider')->constrained('bill_providers')->nullOnDelete();
            $table->string('plan_code', 50)->nullable()->after('plan_name');      // data bundle id or cable plan id
            $table->string('customer_name', 150)->nullable()->after('recipient'); // from meter / smart card check
            $table->decimal('cost_price', 15, 2)->nullable()->after('amount');    // what the provider charged
            $table->decimal('profit', 15, 2)->nullable()->after('cost_price');
            $table->string('token', 100)->nullable()->after('provider_reference'); // electricity
            $table->string('vfd_reference', 60)->nullable()->unique();
            $table->string('refund_vfd_reference', 60)->nullable()->unique();
            $table->unsignedSmallInteger('refund_attempts')->default(0);
            $table->unsignedBigInteger('reversal_transaction_id')->nullable();
            $table->string('failure_reason', 1000)->nullable();
            $table->unsignedBigInteger('reviewed_by_admin_id')->nullable();
            $table->string('review_notes', 1000)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('completed_at')->nullable();

            $table->index(['status', 'created_at']);
        });

        // Old rows: successful -> completed, failed -> reversed (the old code refunded them).
        DB::table('bill_payments')->where('status', 'successful')->update(['status' => 'completed']);
        DB::table('bill_payments')->where('status', 'failed')->update(['status' => 'reversed']);
        DB::table('bill_payments')->where('status', 'pending')->update(['status' => 'review', 'failure_reason' => 'Left pending by the old bills code. Check the provider.']);

        $now = now();

        if (!DB::table('transaction_categories')->where('slug', 'cable')->exists()) {
            DB::table('transaction_categories')->insert([
                'name' => 'Cable TV', 'slug' => 'cable', 'icon' => 'tv', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('bill_payments', function (Blueprint $table) {
            $table->dropIndex(['status', 'created_at']);
            $table->dropConstrainedForeignId('bill_provider_id');
            $table->dropUnique(['reference']);
            $table->dropUnique(['vfd_reference']);
            $table->dropUnique(['refund_vfd_reference']);
            $table->dropColumn([
                'reference', 'plan_code', 'customer_name', 'cost_price', 'profit', 'token',
                'vfd_reference', 'refund_vfd_reference', 'refund_attempts', 'reversal_transaction_id',
                'failure_reason', 'reviewed_by_admin_id', 'review_notes', 'reviewed_at', 'completed_at',
            ]);
        });
    }
};
