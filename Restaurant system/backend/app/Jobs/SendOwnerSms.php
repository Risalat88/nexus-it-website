<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class SendOwnerSms implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $message) {}

    public function handle(): void
    {
        // shortcut: no SMS gateway chosen yet; logs only. Send via the gateway here once one is picked.
        Log::notice('Owner SMS', ['message' => $this->message]);
    }
}
