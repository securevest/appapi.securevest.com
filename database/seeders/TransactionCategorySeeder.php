<?php
namespace Database\Seeders;
use App\Models\TransactionCategory;
use Illuminate\Database\Seeder;
class TransactionCategorySeeder extends Seeder
{
    public function run(): void
    {
        $categories = [
            ['name' => 'Transfer', 'slug' => 'transfer', 'icon' => 'send'],
            ['name' => 'Savings', 'slug' => 'savings', 'icon' => 'savings'],
            ['name' => 'Airtime', 'slug' => 'airtime', 'icon' => 'phone'],
            ['name' => 'Data', 'slug' => 'data', 'icon' => 'wifi'],
            ['name' => 'Electricity', 'slug' => 'electricity', 'icon' => 'bolt'],
            ['name' => 'Funding', 'slug' => 'funding', 'icon' => 'account_balance'],
            ['name' => 'Referral', 'slug' => 'referral', 'icon' => 'people_outline'],
        ];
        foreach ($categories as $category) {
            TransactionCategory::firstOrCreate(['slug' => $category['slug']], $category);
        }
    }
}