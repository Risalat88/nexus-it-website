<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SubscriptionCalendar extends Model
{
    protected $table = 'subscription_calendar';

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(MealSubscription::class, 'meal_subscription_id');
    }
}
