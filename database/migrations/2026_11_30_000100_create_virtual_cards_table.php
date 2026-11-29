<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Cardholder profile at Swychr, and the documents behind it.
        Schema::table('users', function (Blueprint $table) {
            $table->string('card_holder_id', 100)->nullable()->unique();
            $table->timestamp('card_holder_created_at')->nullable();
            $table->string('card_id_type', 30)->nullable();
            $table->text('card_id_number')->nullable();          // encrypted
            $table->date('card_id_expiry')->nullable();
            $table->string('card_id_image_path')->nullable();
            $table->string('card_selfie_path')->nullable();
            $table->json('card_billing_address')->nullable();
            $table->timestamp('card_kyc_uploaded_at')->nullable();
        });

        Schema::create('virtual_cards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->string('provider', 20)->default('swychr');
            $table->string('card_id', 100)->unique();             // Swychr's card id
            $table->string('card_type', 20);                     // VISA | MASTERCARD
            $table->string('masked_pan', 30)->nullable();
            $table->string('expiry', 10)->nullable();
            $table->string('currency', 3)->default('USD');
            $table->decimal('balance', 15, 2)->default(0);        // last balance seen at Swychr
            $table->timestamp('balance_updated_at')->nullable();
            $table->string('status', 20)->default('active');      // active | frozen | terminated
            $table->timestamp('terminated_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
        });

        // Card fees are now in dollars (Settings > Cards). The old Naira and
        // physical-card keys stay in the table but are no longer editable or used.
        $now = now();

        foreach ([
            ['card_creation_fee_usd', '1.00', 'Fee for creating a USD virtual card'],
            ['card_min_funding_usd', '2.00', 'Smallest first funding for a new card'],
            ['card_max_funding_usd', '1000.00', 'Largest single funding of a card'],
            ['card_funding_fee_percent', '2.00', 'Fee on each card funding (% of the amount)'],
            ['card_withdrawal_fee_percent', '3.00', 'Fee on each withdrawal from a card (% of the amount)'],
        ] as [$key, $value, $description]) {
            DB::table('card_settings')->updateOrInsert(
                ['key' => $key],
                ['value' => $value, 'type' => 'decimal', 'description' => $description, 'created_at' => $now, 'updated_at' => $now],
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('virtual_cards');

        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['card_holder_id']);
            $table->dropColumn([
                'card_holder_id', 'card_holder_created_at', 'card_id_type', 'card_id_number', 'card_id_expiry',
                'card_id_image_path', 'card_selfie_path', 'card_billing_address', 'card_kyc_uploaded_at',
            ]);
        });

        DB::table('card_settings')->whereIn('key', [
            'card_creation_fee_usd', 'card_min_funding_usd', 'card_max_funding_usd',
            'card_funding_fee_percent', 'card_withdrawal_fee_percent',
        ])->delete();
    }
};
