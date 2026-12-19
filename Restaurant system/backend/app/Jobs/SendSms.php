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
        // Sign-in codes are credentials: only the local test PC (no gateway yet) may log them in the clear.
        Log::notice('SMS', app()->environment('local')
            ? ['phone' => $this->phone, 'message' => $this->message]
            : ['phone' => substr($this->phone, 0, 3).'*****'.substr($this->phone, -3), 'message' => preg_replace('/\d{4,}/', '[redacted]', $this->message)]);
    }
}
