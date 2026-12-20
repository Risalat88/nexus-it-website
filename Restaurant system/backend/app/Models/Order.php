<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    protected $hidden = ['pickup_pin', 'delivery_otp'];

    protected function casts(): array
    {
        return [
            'pickup_pin' => 'encrypted',
            'delivery_otp' => 'encrypted',
            'picked_up_at' => 'datetime',
            'delivered_at' => 'datetime',
        ];
    }
}
