<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wallet guard, the DuraPay way:
 *   - a 30-minute check of recently active customers, plus the nightly full check
 *   - a wallet holding MORE than its VFD account (nothing in flight) is frozen
 *   - a morning check of the corporate account against what SecureVest owes
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('wallet_frozen_at')->nullable()->index();
        });

        Schema::create('wallet_freezes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->string('source', 30);                         // reconciliation
            $table->foreignId('reconciliation_item_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('wallet_balance', 15, 2)->nullable();
            $table->decimal('vfd_balance', 15, 2)->nullable();
            $table->string('reason', 500);
            $table->timestamp('frozen_at');
            $table->timestamp('unfrozen_at')->nullable();
            $table->unsignedBigInteger('unfrozen_by_admin_id')->nullable();
            $table->string('unfreeze_reason', 1000)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'unfrozen_at']);
        });

        Schema::table('reconciliation_runs', function (Blueprint $table) {
            $table->string('scope', 10)->default('all')->after('trigger'); // all | active
            $table->unsignedInteger('wallets_frozen')->default(0)->after('unreachable');
        });

        Schema::table('reconciliation_items', function (Blueprint $table) {
            $table->boolean('is_new')->default(true)->after('outcome');     // not already open from an earlier run
            $table->boolean('froze_wallet')->default(false)->after('is_new');
        });

        Schema::create('pool_checks', function (Blueprint $table) {
            $table->id();
            $table->string('status', 20);                         // ok | short | dropping | unavailable
            $table->decimal('corporate_balance', 18, 2)->nullable();
            $table->decimal('savings_owed', 18, 2)->default(0);
            $table->decimal('usd_owed', 18, 2)->default(0);       // in dollars
            $table->decimal('usd_rate', 15, 2)->nullable();       // naira per $1 used (sell rate)
            $table->decimal('usd_owed_ngn', 18, 2)->default(0);
            $table->decimal('refunds_owed', 18, 2)->default(0);
            $table->decimal('total_owed', 18, 2)->default(0);
            $table->decimal('cover', 18, 2)->nullable();          // corporate balance - total owed
            $table->decimal('previous_balance', 18, 2)->nullable();
            $table->decimal('change_percent', 8, 2)->nullable();
            $table->string('note', 1000)->nullable();
            $table->timestamp('emailed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pool_checks');

        Schema::table('reconciliation_items', function (Blueprint $table) {
            $table->dropColumn(['is_new', 'froze_wallet']);
        });

        Schema::table('reconciliation_runs', function (Blueprint $table) {
            $table->dropColumn(['scope', 'wallets_frozen']);
        });

        Schema::dropIfExists('wallet_freezes');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('wallet_frozen_at');
        });
    }
};
