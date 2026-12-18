<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class JournalLine extends Model
{
    public $timestamps = false;

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Journal lines are append-only; post a reversal.'));
        static::deleting(fn () => throw new LogicException('Journal lines are append-only; post a reversal.'));
    }
}
