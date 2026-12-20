<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Single row (id 1); one database per client. */
class TenantLicense extends Model
{
    protected $attributes = ['plan_tier' => 'starter_mobile_only', 'status' => 'active', 'maps_provider' => 'osm'];

    protected $casts = ['paid_until' => 'date', 'grace_ends_at' => 'datetime', 'updated_by_dcc_at' => 'datetime'];

    public static function current(): self
    {
        return static::firstOrNew(['id' => 1]);
    }
}
