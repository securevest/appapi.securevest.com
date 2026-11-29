<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Evidence of every KYC check: what was checked, the outcome and the
        // score. Never the selfie, never the full BVN or NIN.
        Schema::create('kyc_verifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('step', 30);      // bvn_lookup, liveness, face_match, account_creation, nin, address
            $table->string('outcome', 10);   // passed, failed, error
            $table->string('provider', 20)->default('vfd');
            $table->string('provider_code', 20)->nullable();
            $table->decimal('score', 8, 4)->nullable(); // liveness probability, face similarity or name match
            $table->string('message')->nullable();
            $table->json('meta')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['user_id', 'step']);
            $table->index('created_at');
        });

        Schema::table('users', function (Blueprint $table) {
            // Keyed hashes so a BVN or NIN can be checked for re-use without
            // decrypting every row. The encrypted values stay in bvn / nin.
            $table->string('bvn_hash', 64)->nullable()->index()->after('bvn');
            $table->string('nin_hash', 64)->nullable()->index()->after('nin');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['bvn_hash']);
            $table->dropIndex(['nin_hash']);
            $table->dropColumn(['bvn_hash', 'nin_hash']);
        });

        Schema::dropIfExists('kyc_verifications');
    }
};