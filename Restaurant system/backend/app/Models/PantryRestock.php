<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PantryRestock extends Model
{
    public function sim(): BelongsTo
    {
        return $this->belongsTo(MfsPersonalSim::class, 'mfs_personal_sim_id');
    }
}
