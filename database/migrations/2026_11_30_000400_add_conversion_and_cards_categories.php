<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Dollar conversions and card payments were recorded without a category,
 * because these two categories did not exist yet.
 */
return new class extends Migration
{
    private const CATEGORIES = [
        ['name' => 'Dollar conversion', 'slug' => 'conversion', 'icon' => 'repeat'],
        ['name' => 'Cards', 'slug' => 'cards', 'icon' => 'credit-card'],
    ];

    public function up(): void
    {
        $now = now();

        foreach (self::CATEGORIES as $category) {
            if (!DB::table('transaction_categories')->where('slug', $category['slug'])->exists()) {
                DB::table('transaction_categories')->insert($category + ['is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
            }
        }

        // Give the category to what was already recorded.
        foreach (['conversion' => 'FX-%', 'cards' => 'CRD-%'] as $slug => $prefix) {
            $id = DB::table('transaction_categories')->where('slug', $slug)->value('id');

            DB::table('transactions')
                ->whereNull('transaction_category_id')
                ->where('reference', 'like', $prefix)
                ->update(['transaction_category_id' => $id]);
        }
    }

    public function down(): void
    {
        // Categories stay: transactions point at them.
    }
};
