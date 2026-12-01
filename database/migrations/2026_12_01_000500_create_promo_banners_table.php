<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The banners in the home screen carousel, managed from the dashboard.
 * Starts with the three banners the app used to have built in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promo_banners', function (Blueprint $table) {
            $table->id();
            $table->string('title', 60);
            $table->string('body', 140);
            $table->string('icon', 20);
            $table->string('tint', 10)->default('gold');
            $table->string('action', 30);
            $table->string('url', 255)->nullable();     // only for action "link"
            $table->string('button_label', 20)->default('Go');
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->unsignedBigInteger('updated_by_admin_id')->nullable();
            $table->timestamps();

            $table->index(['is_active', 'sort_order']);
        });

        $now = now();
        $rows = [
            ['title' => 'Savings Challenge 2026', 'body' => 'Start small daily, finish big in 2026.', 'icon' => 'savings', 'tint' => 'gold', 'action' => 'savings', 'sort_order' => 1],
            ['title' => 'Buy data instantly', 'body' => 'Get data bundles for any network, right from your wallet.', 'icon' => 'data', 'tint' => 'green', 'action' => 'data', 'sort_order' => 2],
            ['title' => 'Get your SecureVest card', 'body' => 'Get a dollar card for seamless spending online.', 'icon' => 'card', 'tint' => 'red', 'action' => 'cards', 'sort_order' => 3],
        ];

        foreach ($rows as $row) {
            DB::table('promo_banners')->insert($row + [
                'button_label' => 'Go',
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('promo_banners');
    }
};
