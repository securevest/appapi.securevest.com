<?php

namespace Database\Seeders;

use App\Models\BillPlan;
use App\Models\BillProvider;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * SecureVest's bill catalog, taken from DuraPay's (same providers, same IDs):
 *
 *   airtime      MTN, GLO, AIRTEL, 9MOBILE        DataStation network IDs
 *   data         MTN, GLO, AIRTEL, 9MOBILE        plans come live from MostCheapest
 *   electricity  11 discos                        MostCheapest disco IDs
 *   cable TV     GOtv, DStv, StarTimes + 37 packages, DuraPay's prices
 *
 * Airtime and data providers get the phone prefixes the app uses to detect
 * the network, unless they already have some.
 *
 * Safe to run again. A provider that already exists in the same category with
 * the same name keeps its code (the app uses it) and gets its details filled in.
 * Cable packages are matched by name; packages of these providers that are not
 * in this list are switched off, never deleted.
 *
 *   php artisan db:seed --class=BillCatalogSeeder
 */
class BillCatalogSeeder extends Seeder
{
    private const NETWORKS = [
        // name, DataStation network id, preferred code
        ['MTN', 1, 'mtn'],
        ['GLO', 2, 'glo'],
        ['AIRTEL', 4, 'airtel'],
        ['9MOBILE', 3, '9mobile'],
    ];

    /** Phone prefixes the app uses to detect the network. */
    private const PREFIXES = [
        'MTN' => ['0703', '0704', '0706', '0707', '0803', '0806', '0810', '0813', '0814', '0816', '0903', '0906', '0913', '0916'],
        'GLO' => ['0705', '0805', '0807', '0811', '0815', '0905', '0915'],
        'AIRTEL' => ['0701', '0708', '0802', '0808', '0812', '0901', '0902', '0904', '0907', '0911', '0912'],
        '9MOBILE' => ['0809', '0817', '0818', '0908', '0909'],
    ];

    private const DISCOS = [
        // disco_id, name (MostCheapest uses it for meter checks), preferred code
        [18, 'Ikeja Electric', 'ikeja'],
        [19, 'Ibadan Electric', 'ibadan'],
        [20, 'Eko Electric', 'eko'],
        [21, 'Port Harcourt Electric', 'portharcourt'],
        [22, 'Kaduna Electric', 'kaduna'],
        [23, 'Kano Electric', 'kano'],
        [24, 'Jos Electric', 'jos'],
        [25, 'Abuja Electric', 'abuja'],
        [26, 'Enugu Electric', 'enugu'],
        [28, 'Yola Electric', 'yola'],
        [29, 'Benin Electric', 'benin'],
    ];

    private const CABLE = [
        // display name, MostCheapest cable name, preferred code, packages: [name, price, MostCheapest plan id]
        ['GOtv', 'GOTV', 'gotv', [
            ['GOtv Smallie Monthly', 1900, '34'],
            ['GOtv Jinja', 3900, '16'],
            ['GOtv Smallie Quarterly', 5100, '35'],
            ['GOtv', 5100, '51'],
            ['GOtv Jolli', 5800, '17'],
            ['GOtv Max', 8500, '2'],
            ['GOtv Supa', 11400, '48'],
            ['GOtv Smallie Yearly', 15000, '36'],
            ['GOtv Supa Plus', 16800, '50'],
        ]],
        ['DStv', 'DSTV', 'dstv', [
            ['DStv Padi', 4400, '20'],
            ['ExtraView Access', 5000, '33'],
            ['DStv Yanga', 6000, '6'],
            ['DStv', 6000, '52'],
            ['DStv Padi + ExtraView', 10400, '28'],
            ['DStv Confam', 11000, '19'],
            ['DStv Yanga + ExtraView', 12000, '27'],
            ['DStv Asia', 14900, '23'],
            ['DStv Confam + ExtraView', 17000, '26'],
            ['DStv Compact', 19000, '7'],
            ['DStv Compact + ExtraView', 20700, '29'],
            ['DStv Compact Plus', 30000, '8'],
            ['DStv Compact Plus + ExtraView', 30000, '31'],
            ['DStv Premium', 44500, '9'],
            ['DStv Premium Asia', 50500, '25'],
            ['DStv Premium French', 69000, '24'],
        ]],
        ['StarTimes', 'STARTIME', 'startimes', [
            ['Nova Weekly', 700, '37'],
            ['Basic Weekly', 1400, '38'],
            ['Smart Weekly', 1700, '39'],
            ['Nova Monthly', 2100, '14'],
            ['Classic Weekly', 2300, '40'],
            ['Super Weekly', 3000, '41'],
            ['Basic Monthly', 4000, '12'],
            ['Startime', 4000, '53'],
            ['Smart Monthly', 4700, '13'],
            ['Classic Monthly', 6000, '11'],
            ['Special Monthly', 8800, '49'],
            ['Super Monthly', 9500, '15'],
        ]],
    ];

    public function run(): void
    {
        foreach (self::NETWORKS as $i => [$name, $networkId, $code]) {
            foreach ([
                $this->provider('airtime', $name, $code, ['network_id' => $networkId], $i + 1),
                $this->provider('data', $name, $code, ['network' => $name], $i + 1, $code . '-data'),
            ] as $provider) {
                $meta = (array) $provider->meta;

                if (empty($meta['prefixes'])) {
                    $provider->update(['meta' => array_merge($meta, ['prefixes' => self::PREFIXES[$name]])]);
                }
            }
        }

        foreach (self::DISCOS as $i => [$discoId, $name, $code]) {
            $this->provider('electricity', $name, $code, ['disco_id' => $discoId, 'disco_name' => $name], $i + 1);
        }

        foreach (self::CABLE as $i => [$name, $cableName, $code, $packages]) {
            $provider = $this->provider('cable', $name, $code, ['cablename' => $cableName], $i + 1, null, [$cableName, $code]);
            $this->packages($provider, $packages);
        }

        $this->command?->info('Bill catalog seeded: ' . BillProvider::count() . ' providers, ' . BillPlan::whereIn('bill_provider_id', BillProvider::where('category', 'cable')->pluck('id'))->where('is_active', true)->count() . ' active cable packages.');
    }

    /**
     * Find the provider in this category by name (or by code), fill in its
     * details, or create it with a code no other provider uses.
     */
    private function provider(string $category, string $name, string $code, array $reference, int $sortOrder, ?string $fallbackCode = null, array $aliases = []): BillProvider
    {
        $names = array_map('strtolower', array_merge([$name], $aliases));

        $provider = BillProvider::where('category', $category)
            ->get()
            ->first(fn (BillProvider $p) => in_array(strtolower($p->name), $names, true) || in_array(strtolower($p->code), array_merge([$code], $fallbackCode ? [$fallbackCode] : []), true));

        if ($provider) {
            $provider->update([
                'external_reference' => array_merge((array) $provider->external_reference, $reference),
                'is_active' => true,
            ]);

            return $provider;
        }

        return BillProvider::create([
            'category' => $category,
            'name' => $name,
            'code' => $this->freeCode($code, $fallbackCode),
            'external_reference' => $reference,
            'is_active' => true,
            'sort_order' => $sortOrder,
        ]);
    }

    private function freeCode(string $code, ?string $fallback): string
    {
        foreach (array_filter([$code, $fallback]) as $candidate) {
            if (!BillProvider::where('code', $candidate)->exists()) {
                return $candidate;
            }
        }

        $base = $fallback ?? $code;
        $n = 2;

        while (BillProvider::where('code', "{$base}-{$n}")->exists()) {
            $n++;
        }

        return Str::limit("{$base}-{$n}", 50, '');
    }

    private function packages(BillProvider $provider, array $packages): void
    {
        $kept = [];

        foreach ($packages as $i => [$name, $price, $planId]) {
            $plan = BillPlan::where('bill_provider_id', $provider->id)->where('name', $name)->first();

            $values = [
                'price' => $price,
                'external_reference' => ['cableplan_id' => $planId],
                'is_active' => true,
                'sort_order' => $i + 1,
            ];

            if ($plan) {
                $plan->update($values);
            } else {
                $plan = BillPlan::create($values + ['bill_provider_id' => $provider->id, 'name' => $name]);
            }

            $kept[] = $plan->id;
        }

        BillPlan::where('bill_provider_id', $provider->id)->whereNotIn('id', $kept)->update(['is_active' => false]);
    }
}
