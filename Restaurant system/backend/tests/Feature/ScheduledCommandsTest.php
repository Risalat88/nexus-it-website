<?php

namespace Tests\Feature;

use App\Models\JournalEntry;
use App\Models\User;
use App\Services\InventoryQuotaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PDO;
use Tests\TestCase;

class ScheduledCommandsTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/nxbk-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        config(['backup.key' => base64_encode(random_bytes(32)), 'backup.path' => "{$this->dir}/backups"]);
    }

    protected function tearDown(): void
    {
        foreach (array_merge(glob("{$this->dir}/backups/*") ?: [], glob("{$this->dir}/*") ?: []) as $f) {
            is_file($f) && unlink($f);
        }
        is_dir("{$this->dir}/backups") && rmdir("{$this->dir}/backups");
        rmdir($this->dir);
        parent::tearDown();
    }

    public function test_backup_is_encrypted_verified_and_recorded(): void
    {
        $db = "{$this->dir}/source.sqlite";
        (new PDO("sqlite:{$db}"))->exec("CREATE TABLE t (v TEXT); INSERT INTO t VALUES ('secret-customer-data');");
        config(['database.connections.probe' => ['driver' => 'sqlite', 'database' => $db, 'prefix' => '']]);

        $this->artisan('backup:database', ['--connection' => 'probe'])->assertSuccessful();

        $run = DB::table('backup_runs')->first();
        $file = "{$this->dir}/backups/{$run->file}";
        $this->assertSame('verified', $run->status);
        $this->assertSame(hash_file('sha256', $file), $run->sha256);
        $this->assertSame(filesize($file), (int) $run->size_bytes);
        $this->assertStringNotContainsString('secret-customer-data', file_get_contents($file));
        $this->assertNotNull(DB::table('system_status')->where('key', 'last_verified_backup_at')->value('value'));
        $this->assertCount(1, glob("{$this->dir}/backups/*"));
        $this->assertSame('local', $run->storage);
        $this->assertSame('not_configured', DB::table('system_status')->where('key', 'backup_offsite')->value('value'));

        $this->artisan('backup:decrypt', ['file' => $file, 'output' => "{$this->dir}/restored.sqlite"])->assertSuccessful();
        $this->assertFileEquals($db, "{$this->dir}/restored.sqlite");
    }

    public function test_offsite_copy_is_recorded_only_when_it_lands(): void
    {
        $db = "{$this->dir}/source.sqlite";
        (new PDO("sqlite:{$db}"))->exec('CREATE TABLE t (v TEXT)');
        config(['database.connections.probe' => ['driver' => 'sqlite', 'database' => $db, 'prefix' => ''], 'backup.offsite_disk' => 'offsite']);
        Storage::fake('offsite');

        $this->artisan('backup:database', ['--connection' => 'probe'])->assertSuccessful();
        $run = DB::table('backup_runs')->first();
        $this->assertSame('s3', $run->storage);
        Storage::disk('offsite')->assertExists("backups/{$run->file}");

        Storage::set('offsite', \Mockery::mock(\Illuminate\Contracts\Filesystem\Filesystem::class, ['writeStream' => false]));
        $this->travel(1)->seconds();
        $this->artisan('backup:database', ['--connection' => 'probe'])->assertFailed();
        $last = DB::table('backup_runs')->orderByDesc('id')->first();
        $this->assertSame(['verified', 'local'], [$last->status, $last->storage]);
        $this->assertStringStartsWith('Off-site upload failed', $last->error);
        $this->assertSame('failed', DB::table('system_status')->where('key', 'backup_offsite')->value('value'));
    }

    public function test_failed_backup_never_records_success(): void
    {
        config(['backup.dump_binary' => 'no-such-dump-binary']); // MariaDB: dump tool missing; SQLite: in-memory DB cannot be copied
        $this->artisan('backup:database')->assertFailed();

        config(['backup.key' => null]);
        $db = "{$this->dir}/source.sqlite";
        (new PDO("sqlite:{$db}"))->exec('CREATE TABLE t (v TEXT)');
        config(['database.connections.probe' => ['driver' => 'sqlite', 'database' => $db, 'prefix' => '']]);
        $this->artisan('backup:database', ['--connection' => 'probe'])->assertFailed();

        $this->assertSame(['failed', 'failed'], DB::table('backup_runs')->orderBy('id')->pluck('status')->all());
        $this->assertNull(DB::table('system_status')->where('key', 'last_verified_backup_at')->value('value'));
        $this->assertSame([], glob("{$this->dir}/backups/*") ?: []);
    }

    public function test_gps_prune_keeps_the_last_seven_days(): void
    {
        $brand = DB::table('virtual_brands')->insertGetId(['name' => 'B', 'slug' => 'b']);
        $order = DB::table('orders')->insertGetId(['virtual_brand_id' => $brand, 'mode' => 'on_demand']);
        DB::table('order_gps_pings')->insert([
            ['order_id' => $order, 'lat' => 23.7, 'lng' => 90.4, 'recorded_at' => now()->subDays(8)],
            ['order_id' => $order, 'lat' => 23.7, 'lng' => 90.4, 'recorded_at' => now()->subDays(6)],
        ]);

        $this->artisan('gps:prune')->assertSuccessful();

        $this->assertSame(1, DB::table('order_gps_pings')->count());
    }

    public function test_morning_prep_reserves_quota_saves_sheet_and_recognizes_once(): void
    {
        Storage::fake();
        $brand = DB::table('virtual_brands')->insertGetId(['name' => 'B', 'slug' => 'b']);
        $item = DB::table('menu_items')->insertGetId(['virtual_brand_id' => $brand, 'name' => 'Biryani', 'price' => 200]);
        app(InventoryQuotaService::class)->publishQuotas(today()->toDateString(), [$item => 5]);
        $sub = DB::table('meal_subscriptions')->insertGetId([
            'customer_id' => User::factory()->create()->id, 'virtual_brand_id' => $brand, 'plan_days' => 15, 'plan_type' => 'lunch',
            'status' => 'active', 'price' => 3000, 'start_date' => today()->subDay(), 'end_date' => today()->addDays(13),
        ]);
        $selection = json_encode([['menu_item_id' => $item, 'qty' => 1]]);
        DB::table('subscription_calendar')->insert([
            ['meal_subscription_id' => $sub, 'date' => today()->subDay()->toDateString(), 'status' => 'delivered', 'menu_selection_json' => $selection],
            ['meal_subscription_id' => $sub, 'date' => today()->toDateString(), 'status' => 'scheduled', 'menu_selection_json' => $selection],
        ]);

        $this->artisan('restaurant:morning-prep')->assertSuccessful();
        $this->artisan('restaurant:morning-prep')->assertSuccessful();

        $quota = DB::table('daily_quotas')->where('menu_item_id', $item)->first();
        $this->assertSame([1, 5, 6], [(int) $quota->subscription_reserved_qty, (int) $quota->on_demand_qty, (int) $quota->total_qty]);
        Storage::assertExists('prep-sheets/'.today()->toDateString().'.json');
        $this->assertSame(1, JournalEntry::where('event', 'subscription_meal')->count());
    }

    public function test_hosting_check_fails_without_heartbeat_and_passes_with_it(): void
    {
        $this->artisan('hosting:check')->assertFailed();

        Artisan::call('schedule:run'); // runs the heartbeat, among others
        DB::table('system_status')->insert(['key' => 'last_verified_backup_at', 'value' => now()->toIso8601String(), 'updated_at' => now()]);

        $this->assertNotNull(DB::table('system_status')->where('key', 'cron_heartbeat_at')->value('value'));
        $this->artisan('hosting:check', ['--verify-ledger' => true])->assertSuccessful();
    }

    public function test_schedule_has_the_cron_replacements(): void
    {
        Artisan::call('schedule:list');
        $list = Artisan::output();

        foreach (['cron-heartbeat', 'queue:work '.config('queue.default').' --stop-when-empty --max-time=50', 'release-quota-locks', 'restaurant:morning-prep', 'gps:prune --days=7', 'backup:database'] as $task) {
            $this->assertStringContainsString($task, $list);
        }
    }
}
