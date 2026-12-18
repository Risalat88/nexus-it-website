<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class SendSms implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $phone, public string $message) {}

    public function handle(): void
    {
        // shortcut: Automas gateway not wired yet (no API credentials/spec); logs only. Call its HTTP API here.
        Log::notice('SMS', ['phone' => $this->phone, 'message' => $this->message]);
    }
}
