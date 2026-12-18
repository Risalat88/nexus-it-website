<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class SendCustomerPush implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $userId, public string $message) {}

    public function handle(): void
    {
        // shortcut: FCM is not wired yet; logs only. Send through FCM here once the project credentials exist.
        Log::notice('Customer push', ['user_id' => $this->userId, 'message' => $this->message]);
    }
}
