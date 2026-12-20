<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Live rider position: Redis hot key on VPS, order_gps_latest on shared hosting; history pings throttled in both. */
class GpsRelayService
{
    private const HOT_TTL = 300;

    private const DB_LATEST_EVERY = 30;

    private const PING_EVERY = 15;

    public function record(Order $order, array $fix): void
    {
        $point = ['lat' => $fix['lat'], 'lng' => $fix['lng'], 'heading' => $fix['heading'] ?? null, 'speed' => $fix['speed'] ?? null];
        $redis = $this->redis();

        if ($redis) {
            Cache::put($this->key($order->id), (object) ($point + ['updated_at' => now()->toDateTimeString()]), self::HOT_TTL);
        }
        // Cache::add is atomic: only the first fix in each window reaches MariaDB.
        if (! $redis || Cache::add("{$this->key($order->id)}:db", 1, self::DB_LATEST_EVERY)) {
            DB::table('order_gps_latest')->upsert([$point + ['order_id' => $order->id, 'updated_at' => now()]], ['order_id'], ['lat', 'lng', 'heading', 'speed', 'updated_at']);
        }
        if (Cache::add("{$this->key($order->id)}:ping", 1, self::PING_EVERY)) {
            DB::table('order_gps_pings')->insert($point + ['order_id' => $order->id, 'recorded_at' => $fix['recorded_at'] ?? now()]);
        }
    }

    public function latest(Order $order): ?object
    {
        return ($this->redis() ? Cache::get($this->key($order->id)) : null)
            ?? DB::table('order_gps_latest')->where('order_id', $order->id)->first();
    }

    public function clear(Order $order): void
    {
        DB::table('order_gps_latest')->where('order_id', $order->id)->delete();
        Cache::forget($this->key($order->id));
    }

    private function key(int $orderId): string
    {
        return "order_gps:{$orderId}";
    }

    private function redis(): bool
    {
        return config('cache.default') === 'redis';
    }
}
