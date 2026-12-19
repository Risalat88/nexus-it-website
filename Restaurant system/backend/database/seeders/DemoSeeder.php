<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

// Local demo menu: php artisan db:seed --class=DemoSeeder (safe to re-run; refreshes today's quotas).
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        // Creates staff with a shared known password: test machines only.
        if (! app()->environment(['local', 'testing'])) {
            throw new \RuntimeException('DemoSeeder runs only where APP_ENV is local or testing.');
        }
        $now = now();
        $brand = function (string $name, string $slug) use ($now) {
            DB::table('virtual_brands')->updateOrInsert(['slug' => $slug], ['name' => $name, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);

            return DB::table('virtual_brands')->where('slug', $slug)->value('id');
        };
        $item = function (int $brandId, string $sku, string $name, float $price, ?int $kcal, ?float $protein, bool $active = true, bool $combo = false) use ($now) {
            DB::table('menu_items')->updateOrInsert(['sku' => $sku], ['virtual_brand_id' => $brandId, 'name' => $name, 'price' => $price, 'kcal' => $kcal,
                'protein_g' => $protein, 'is_combo' => $combo, 'is_active' => $active, 'is_sold_out' => false, 'created_at' => $now, 'updated_at' => $now]);

            return DB::table('menu_items')->where('sku', $sku)->value('id');
        };

        $biryani = $brand('Biryani Box', 'biryani-box');
        $khichuri = $brand('Khichuri House', 'khichuri-house');
        $bowl = $brand('Bowl Co.', 'bowl-co');

        $menu = [
            $item($biryani, 'BB-KACCHI', 'Kacchi Biryani', 220, 640, 32) => 3,
            $item($biryani, 'BB-TEHARI', 'Beef Tehari', 160, 580, 28) => 20,
            $item($biryani, 'BB-MOROG', 'Morog Polao', 190, 600, 30) => 15,
            $item($khichuri, 'KH-BHUNA', 'Bhuna Khichuri', 180, 610, 22) => 0,
            $item($khichuri, 'KH-LENTIL', 'Lentil Khichuri with Egg', 140, 520, 18) => 25,
            $item($bowl, 'BC-CHICKEN', 'Grilled Chicken Bowl', 260, 520, 41, combo: true) => 12,
            $item($bowl, 'BC-SALAD', 'Chickpea Salad Bowl', 200, 430, 17) => 10,
        ];

        // Combo parts stay inactive so they only appear inside the bowl builder.
        $brown = $item($bowl, 'BC-BROWN-RICE', 'Brown rice', 0, 220, 5, active: false);
        $white = $item($bowl, 'BC-WHITE-RICE', 'White rice', 0, 240, 4, active: false);
        $egg = $item($bowl, 'BC-EXTRA-EGG', 'Extra egg', 0, 78, 6, active: false);
        $beans = $item($bowl, 'BC-BEANS', 'Black beans', 0, 110, 7, active: false);

        $bowlId = array_keys($menu)[5];
        DB::table('combo_groups')->where('menu_item_id', $bowlId)->delete();
        foreach ([['Base', 1, 1, [[$brown, 0], [$white, 0]]], ['Extras', 0, 2, [[$egg, 30], [$beans, 25]]]] as $i => [$name, $min, $max, $opts]) {
            $groupId = DB::table('combo_groups')->insertGetId(['menu_item_id' => $bowlId, 'name' => $name, 'min_select' => $min, 'max_select' => $max,
                'sort_order' => $i, 'created_at' => $now, 'updated_at' => $now]);
            foreach ($opts as $j => [$optId, $extra]) {
                DB::table('combo_options')->insert(['combo_group_id' => $groupId, 'menu_item_id' => $optId, 'extra_price' => $extra,
                    'sort_order' => $j, 'created_at' => $now, 'updated_at' => $now]);
            }
        }

        foreach ($menu as $id => $qty) {
            DB::table('daily_quotas')->updateOrInsert(['date' => today()->toDateString(), 'menu_item_id' => $id],
                ['total_qty' => $qty, 'on_demand_qty' => $qty, 'subscription_reserved_qty' => 0, 'soft_locked_qty' => 0, 'created_at' => $now, 'updated_at' => $now]);
        }

        // Test staff for real-device testing; never run this seeder on the live server.
        foreach ([['Test Manager', 'manager@nexis.test', '01700000002', 'manager'], ['Test Kitchen', 'kitchen@nexis.test', '01700000004', 'kitchen'],
            ['Test Rider', null, '01700000003', 'rider']] as [$name, $email, $phone, $role]) {
            DB::table('users')->updateOrInsert(['phone' => $phone], ['name' => $name, 'email' => $email, 'role' => $role,
                'password' => $email ? Hash::make('nexis-test-2026') : null, 'created_at' => $now, 'updated_at' => $now]);
        }
        DB::table('rider_profiles')->updateOrInsert(['user_id' => DB::table('users')->where('phone', '01700000003')->value('id')],
            ['kyc_status' => 'verified', 'cod_deposit_balance' => 1000, 'cod_cap' => 500, 'created_at' => $now, 'updated_at' => $now]);

        foreach ([['Gulshan', 3, 30, 50, 20], ['Banani', 4, 35, 60, 25], ['Dhanmondi', 6, 45, 80, 30]] as [$name, $km, $sla, $fee, $bonus]) {
            DB::table('delivery_zones')->updateOrInsert(['name' => $name], ['radius_km' => $km, 'sla_minutes' => $sla, 'base_fee' => $fee,
                'on_time_bonus' => $bonus, 'late_base_fee' => $fee - 10, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        }
    }
}
