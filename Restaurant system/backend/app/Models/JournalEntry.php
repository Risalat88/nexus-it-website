<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class JournalEntry extends Model
{
    const UPDATED_AT = null;

    // Fallback when MariaDB triggers are unavailable. shortcut: query-builder update()/delete() bypass this; verifyChain() still detects it.
    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Journal entries are append-only; post a reversal.'));
        static::deleting(fn () => throw new LogicException('Journal entries are append-only; post a reversal.'));
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class);
    }
}
