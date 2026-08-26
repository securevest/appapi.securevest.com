<?php

namespace Database\Seeders;

use App\Models\BillProvider;
use Illuminate\Database\Seeder;

class BillProvidersSeeder extends Seeder
{
    public function run(): void
    {
        // Airtime/Data networks — external_reference.network_id matches
        // DataStation's Network List (MTN=1, GLO=2, 9MOBILE=3, AIRTEL=4).
        $mtn = BillProvider::updateOrCreate(['code' => 'mtn'], [
            'category' => 'data', 'name' => 'MTN', 'logo_url' => 'mtn.png',
            'meta' => ['prefixes' => ['0803','0806','0703','0706','0813','0816','0810','0814','0903','0906','0913','0916']],
            'sort_order' => 1,
            'external_reference' => ['network_id' => 1],
        ]);
        BillProvider::updateOrCreate(['code' => 'mtn_airtime'], [
            'category' => 'airtime', 'name' => 'MTN', 'logo_url' => 'mtn.png',
            'meta' => ['prefixes' => ['0803','0806','0703','0706','0813','0816','0810','0814','0903','0906','0913','0916']],
            'sort_order' => 1,
            'external_reference' => ['network_id' => 1],
        ]);

        $airtel = BillProvider::updateOrCreate(['code' => 'airtel'], [
            'category' => 'data', 'name' => 'Airtel', 'logo_url' => 'airtel.png',
            'meta' => ['prefixes' => ['0802','0808','0708','0812','0701','0902','0901','0904','0907','0912']],
            'sort_order' => 2,
            'external_reference' => ['network_id' => 4],
        ]);
        BillProvider::updateOrCreate(['code' => 'airtel_airtime'], [
            'category' => 'airtime', 'name' => 'Airtel', 'logo_url' => 'airtel.png',
            'meta' => ['prefixes' => ['0802','0808','0708','0812','0701','0902','0901','0904','0907','0912']],
            'sort_order' => 2,
            'external_reference' => ['network_id' => 4],
        ]);

        $glo = BillProvider::updateOrCreate(['code' => 'glo'], [
            'category' => 'data', 'name' => 'Glo', 'logo_url' => 'glo.png',
            'meta' => ['prefixes' => ['0805','0807','0705','0815','0811','0905','0915']],
            'sort_order' => 3,
            'external_reference' => ['network_id' => 2],
        ]);
        BillProvider::updateOrCreate(['code' => 'glo_airtime'], [
            'category' => 'airtime', 'name' => 'Glo', 'logo_url' => 'glo.png',
            'meta' => ['prefixes' => ['0805','0807','0705','0815','0811','0905','0915']],
            'sort_order' => 3,
            'external_reference' => ['network_id' => 2],
        ]);

        $mobile9 = BillProvider::updateOrCreate(['code' => '9mobile'], [
            'category' => 'data', 'name' => '9mobile', 'logo_url' => 'mobile.png',
            'meta' => ['prefixes' => ['0809','0817','0818','0908','0909']],
            'sort_order' => 4,
            'external_reference' => ['network_id' => 3],
        ]);
        BillProvider::updateOrCreate(['code' => '9mobile_airtime'], [
            'category' => 'airtime', 'name' => '9mobile', 'logo_url' => 'mobile.png',
            'meta' => ['prefixes' => ['0809','0817','0818','0908','0909']],
            'sort_order' => 4,
            'external_reference' => ['network_id' => 3],
        ]);

        // Data bundles — using real DataStation Data IDs and prices from
        // their pricing page (subset — cheapest few per network for a
        // manageable initial catalog; more can be added via admin later).
        $mtn->plans()->createMany([
            ['name' => '75.0MB', 'validity' => '1 day', 'price' => 74.0, 'sort_order' => 1, 'external_reference' => ['plan_id' => 321]],
            ['name' => '110.0MB', 'validity' => '1 day', 'price' => 98.0, 'sort_order' => 2, 'external_reference' => ['plan_id' => 320]],
            ['name' => '500.0MB', 'validity' => '30 days', 'price' => 195.0, 'sort_order' => 3, 'external_reference' => ['plan_id' => 184]],
            ['name' => '1.0GB', 'validity' => '30days', 'price' => 785.0, 'sort_order' => 4, 'external_reference' => ['plan_id' => 417]],
            ['name' => '2.0GB', 'validity' => '30 days', 'price' => 1455.0, 'sort_order' => 5, 'external_reference' => ['plan_id' => 345]],
            ['name' => '5.0GB', 'validity' => '30 days', 'price' => 2750.0, 'sort_order' => 6, 'external_reference' => ['plan_id' => 406]],
            ['name' => '10.0GB', 'validity' => '(+10mins+2gb YouTube) 30 days', 'price' => 4365.0, 'sort_order' => 7, 'external_reference' => ['plan_id' => 351]],
        ]);

        $airtel->plans()->createMany([
            ['name' => '150.0MB', 'validity' => '1 day', 'price' => 55.0, 'sort_order' => 1, 'external_reference' => ['plan_id' => 310]],
            ['name' => '500.0MB', 'validity' => '1 day', 'price' => 355.0, 'sort_order' => 2, 'external_reference' => ['plan_id' => 428]],
            ['name' => '1.0GB', 'validity' => '7 days', 'price' => 814.0, 'sort_order' => 3, 'external_reference' => ['plan_id' => 373]],
            ['name' => '2.0GB', 'validity' => '30 days', 'price' => 1514.0, 'sort_order' => 4, 'external_reference' => ['plan_id' => 375]],
            ['name' => '4.0GB', 'validity' => '30days', 'price' => 2514.0, 'sort_order' => 5, 'external_reference' => ['plan_id' => 377]],
            ['name' => '10.0GB', 'validity' => '7 days', 'price' => 3014.0, 'sort_order' => 6, 'external_reference' => ['plan_id' => 379]],
        ]);

        $glo->plans()->createMany([
            ['name' => '500.0MB', 'validity' => '30 days', 'price' => 195.0, 'sort_order' => 1, 'external_reference' => ['plan_id' => 203]],
            ['name' => '1.0GB', 'validity' => '30 days', 'price' => 390.0, 'sort_order' => 2, 'external_reference' => ['plan_id' => 194]],
            ['name' => '2.0GB', 'validity' => '30days', 'price' => 780.0, 'sort_order' => 3, 'external_reference' => ['plan_id' => 195]],
            ['name' => '3.0GB', 'validity' => '30days', 'price' => 1170.0, 'sort_order' => 4, 'external_reference' => ['plan_id' => 196]],
            ['name' => '5.0GB', 'validity' => '30days', 'price' => 1950.0, 'sort_order' => 5, 'external_reference' => ['plan_id' => 197]],
            ['name' => '10.0GB', 'validity' => '30days', 'price' => 3900.0, 'sort_order' => 6, 'external_reference' => ['plan_id' => 200]],
        ]);

        $mobile9->plans()->createMany([
            ['name' => '500.0MB', 'validity' => '30 days', 'price' => 237.0, 'sort_order' => 1, 'external_reference' => ['plan_id' => 221]],
            ['name' => '1.0GB', 'validity' => '30 days', 'price' => 475.0, 'sort_order' => 2, 'external_reference' => ['plan_id' => 183]],
            ['name' => '2.0GB', 'validity' => '30 days', 'price' => 950.0, 'sort_order' => 3, 'external_reference' => ['plan_id' => 185]],
            ['name' => '5.0GB', 'validity' => '30 days', 'price' => 2375.0, 'sort_order' => 4, 'external_reference' => ['plan_id' => 188]],
            ['name' => '10.0GB', 'validity' => '30 days', 'price' => 4750.0, 'sort_order' => 5, 'external_reference' => ['plan_id' => 189]],
        ]);

        // Electricity DiscOs — name must exactly match DataStation's
        // Disco List string (sent as disco_name), external_reference
        // kept for consistency/reference even though the name itself
        // is what's sent to the API.
        $discos = [
            ['name' => 'Ikeja Electric', 'code' => 'ikeja', 'external_id' => 1],
            ['name' => 'Eko Electric', 'code' => 'eko', 'external_id' => 2],
            ['name' => 'Abuja Electric', 'code' => 'abuja', 'external_id' => 3],
            ['name' => 'Kano Electric', 'code' => 'kano', 'external_id' => 4],
            ['name' => 'Enugu Electric', 'code' => 'enugu', 'external_id' => 5],
            ['name' => 'Port Harcourt Electric', 'code' => 'phed', 'external_id' => 6],
            ['name' => 'Ibadan Electric', 'code' => 'ibadan', 'external_id' => 7],
            ['name' => 'Kaduna Electric', 'code' => 'kaduna', 'external_id' => 8],
            ['name' => 'Jos Electric', 'code' => 'jos', 'external_id' => 9],
            ['name' => 'Benin Electric', 'code' => 'benin', 'external_id' => 10],
            ['name' => 'Yola Electric', 'code' => 'yola', 'external_id' => 11],
        ];
        foreach ($discos as $i => $disco) {
            BillProvider::updateOrCreate(['code' => $disco['code']], [
                'category' => 'electricity',
                'name' => $disco['name'],
                'sort_order' => $i + 1,
                'external_reference' => ['disco_name' => $disco['name'], 'disco_id' => $disco['external_id']],
            ]);
        }

        // Cable providers — cablename ID matches DataStation's Cable List
        // (GOTV=1, DSTV=2, STARTIME=3). Package prices/IDs match their
        // Cable Plan List exactly.
        $dstv = BillProvider::updateOrCreate(['code' => 'dstv'], [
            'category' => 'cable', 'name' => 'DSTV', 'sort_order' => 1,
            'external_reference' => ['cablename_id' => 2],
        ]);
        $dstv->plans()->createMany([
            ['name' => 'DStv Padi', 'validity' => '1 month', 'price' => 4400, 'sort_order' => 1, 'external_reference' => ['cableplan_id' => 20]],
            ['name' => 'DStv Yanga', 'validity' => '1 month', 'price' => 6000, 'sort_order' => 2, 'external_reference' => ['cableplan_id' => 6]],
            ['name' => 'DStv Confam', 'validity' => '1 month', 'price' => 11000, 'sort_order' => 3, 'external_reference' => ['cableplan_id' => 19]],
            ['name' => 'DStv Compact', 'validity' => '1 month', 'price' => 19000, 'sort_order' => 4, 'external_reference' => ['cableplan_id' => 7]],
            ['name' => 'DStv Compact Plus', 'validity' => '1 month', 'price' => 30000, 'sort_order' => 5, 'external_reference' => ['cableplan_id' => 8]],
            ['name' => 'DStv Premium', 'validity' => '1 month', 'price' => 44500, 'sort_order' => 6, 'external_reference' => ['cableplan_id' => 9]],
        ]);

        $gotv = BillProvider::updateOrCreate(['code' => 'gotv'], [
            'category' => 'cable', 'name' => 'GOtv', 'sort_order' => 2,
            'external_reference' => ['cablename_id' => 1],
        ]);
        $gotv->plans()->createMany([
            ['name' => 'GOtv Smallie - Monthly', 'validity' => '1 month', 'price' => 1900, 'sort_order' => 1, 'external_reference' => ['cableplan_id' => 34]],
            ['name' => 'GOtv Jinja', 'validity' => '1 month', 'price' => 3900, 'sort_order' => 2, 'external_reference' => ['cableplan_id' => 16]],
            ['name' => 'GOtv Jolli', 'validity' => '1 month', 'price' => 5800, 'sort_order' => 3, 'external_reference' => ['cableplan_id' => 17]],
            ['name' => 'GOtv Max', 'validity' => '1 month', 'price' => 8500, 'sort_order' => 4, 'external_reference' => ['cableplan_id' => 2]],
            ['name' => 'GOtv Supa - monthly', 'validity' => '1 month', 'price' => 11400, 'sort_order' => 5, 'external_reference' => ['cableplan_id' => 47]],
        ]);

        $startimes = BillProvider::updateOrCreate(['code' => 'startimes'], [
            'category' => 'cable', 'name' => 'StarTimes', 'sort_order' => 3,
            'external_reference' => ['cablename_id' => 3],
        ]);
        $startimes->plans()->createMany([
            ['name' => 'Nova - 2100 Naira - 1 Month', 'validity' => '1 month', 'price' => 2100, 'sort_order' => 1, 'external_reference' => ['cableplan_id' => 14]],
            ['name' => 'Basic - 4000 Naira - 1 Month', 'validity' => '1 month', 'price' => 4000, 'sort_order' => 2, 'external_reference' => ['cableplan_id' => 49]],
            ['name' => 'Smart - 5100 Naira - 1 Month', 'validity' => '1 month', 'price' => 5100, 'sort_order' => 3, 'external_reference' => ['cableplan_id' => 13]],
            ['name' => 'Classic -6000 Naira - 1 Month', 'validity' => '1 month', 'price' => 6000, 'sort_order' => 4, 'external_reference' => ['cableplan_id' => 11]],
            ['name' => 'Super - 9800 Naira - 1 Month', 'validity' => '1 month', 'price' => 9800, 'sort_order' => 5, 'external_reference' => ['cableplan_id' => 15]],
        ]);
    }
}