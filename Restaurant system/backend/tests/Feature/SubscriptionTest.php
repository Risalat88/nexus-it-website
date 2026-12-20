<?php

namespace Tests\Feature;

use App\Models\MealSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SubscriptionTest extends TestCase
{
    use RefreshDatabase;

    private int $brandId;

    private int $biryani;

    private int $khichuri;

    private int $zoneId;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(today()->setTime(10, 0));
        $this->brandId = DB::table('virtual_brands')->insertGetId(['name' => 'Biryani Box', 'slug' => 'biryani-box']);
        $this->biryani = DB::table('menu_items')->insertGetId(['virtual_brand_id' => $this->brandId, 'name' => 'Biryani', 'price' => 200]);
        $this->khichuri = DB::table('menu_items')->insertGetId(['virtual_brand_id' => $this->brandId, 'name' => 'Khichuri', 'price' => 150]);
        $rice = DB::table('raw_ingredients')->insertGetId(['name' => 'Rice', 'unit' => 'kg', 'current_qty' => 10]);
        DB::table('recipe_bom_lines')->insert(['menu_item_id' => $this->biryani, 'raw_ingredient_id' => $rice, 'qty' => 0.25, 'wastage_pct' => 0]);
        $this->zoneId = DB::table('delivery_zones')->insertGetId(['name' => 'Gulshan', 'radius_km' => 3, 'sla_minutes' => 30, 'base_fee' => 50]);
        $this->customer = User::factory()->create(['role' => 'customer']);
        Sanctum::actingAs($this->customer);
    }

    public function test_create_plan_builds_calendar_and_skip_or_pause_extend_end_date(): void
    {
        $start = today()->addDay()->toDateString();
        $sub = $this->postJson('/api/v1/subscriptions', ['menu_item_ids' => [$this->biryani], 'plan_days' => 15, 'plan_type' => 'lunch', 'start_date' => $start])
            ->assertCreated()->assertJsonPath('price', '2550.00')->json();
        $this->assertSame(15, DB::table('subscription_calendar')->where('meal_subscription_id', $sub['subscription_id'])->count());
        $this->assertSame(today()->addDays(15)->toDateString(), $sub['end_date']);

        $day3 = today()->addDays(3)->toDateString();
        $this->patchJson("/api/v1/subscriptions/{$sub['subscription_id']}/calendar/{$day3}", ['action' => 'skip'])
            ->assertOk()->assertJsonPath('end_date', today()->addDays(16)->toDateString());
        $this->patchJson("/api/v1/subscriptions/{$sub['subscription_id']}/calendar/".today()->addDays(4)->toDateString(), ['action' => 'pause'])
            ->assertOk()->assertJsonPath('end_date', today()->addDays(17)->toDateString());
        $this->patchJson("/api/v1/subscriptions/{$sub['subscription_id']}/calendar/{$day3}", ['action' => 'skip'])->assertStatus(422);

        $this->patchJson("/api/v1/subscriptions/{$sub['subscription_id']}/calendar/".today()->addDays(5)->toDateString(), ['action' => 'swap', 'menu_item_id' => $this->khichuri])
            ->assertOk();
        $days = collect($this->getJson("/api/v1/subscriptions/{$sub['subscription_id']}/calendar")->assertOk()->json('days'))->keyBy('date');
        $this->assertSame('swapped', $days[today()->addDays(5)->toDateString()]['status']);
        $this->assertSame($this->khichuri, $days[today()->addDays(5)->toDateString()]['menu'][0]['menu_item_id']);
        $this->assertCount(17, $days);
    }

    public function test_changes_close_at_the_evening_cutoff_and_others_cannot_edit(): void
    {
        $subId = $this->postJson('/api/v1/subscriptions', ['menu_item_ids' => [$this->biryani], 'plan_days' => 15, 'plan_type' => 'lunch', 'start_date' => today()->addDays(2)->toDateString()])
            ->json('subscription_id');
        $day = today()->addDays(2)->toDateString();

        $this->travelTo(today()->addDay()->setTime(20, 1));
        $this->patchJson("/api/v1/subscriptions/{$subId}/calendar/{$day}", ['action' => 'skip'])->assertStatus(422);

        Sanctum::actingAs(User::factory()->create(['role' => 'customer']));
        $this->getJson("/api/v1/subscriptions/{$subId}/calendar")->assertNotFound();
    }

    public function test_piggyback_addon_rides_free_before_cutoff_and_lands_on_prep_sheet(): void
    {
        $subId = $this->postJson('/api/v1/subscriptions', ['menu_item_ids' => [$this->biryani], 'plan_days' => 15, 'plan_type' => 'lunch', 'start_date' => today()->addDay()->toDateString()])
            ->json('subscription_id');
        MealSubscription::whereKey($subId)->update(['status' => 'active']);
        $tomorrow = today()->addDay()->toDateString();
        $calendarId = DB::table('subscription_calendar')->where('meal_subscription_id', $subId)->where('date', $tomorrow)->value('id');

        $addon = fn () => $this->postJson('/api/v1/orders', [
            'items' => [['menu_item_id' => $this->khichuri, 'qty' => 2]], 'payment_method' => 'cod',
            'delivery_zone_id' => $this->zoneId, 'drop_lat' => 23.78, 'drop_lng' => 90.41, 'subscription_calendar_id' => $calendarId,
        ])->assertCreated();

        $addon()->assertJsonPath('delivery_fee', '0.00')->assertJsonPath('total', '300.00');
        $this->assertSame(0, DB::table('quota_locks')->count());

        $this->travelTo(today()->setTime(20, 30));
        $addon()->assertJsonPath('delivery_fee', '50.00');

        Sanctum::actingAs(User::factory()->create(['role' => 'kitchen']));
        $sheet = $this->getJson("/api/v1/kitchen/prep-sheet?date={$tomorrow}")->assertOk()->json();
        $items = collect($sheet['items'])->keyBy('menu_item_id');
        $this->assertSame(1, $items[$this->biryani]['subscription_qty']);
        $this->assertSame(4, $items[$this->khichuri]['addon_qty']);
        $this->assertEquals(0.25, $sheet['ingredients'][0]['qty_needed']);
    }
}
