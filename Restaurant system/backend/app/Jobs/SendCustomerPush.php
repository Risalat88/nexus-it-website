<?php

namespace App\Jobs;

use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

/** Web Push to the customer's PWA; SMS when no push reaches them. shortcut: FCM for the Flutter apps is not wired yet. */
class SendCustomerPush implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $userId, public string $message, public ?string $url = null) {}

    public function handle(): void
    {
        $user = User::find($this->userId);
        if (! $user) {
            return;
        }

        $delivered = false;
        $subscriptions = DB::table('push_subscriptions')->where('user_id', $user->id)->get();
        $vapid = config('system.vapid');
        if ($subscriptions->isNotEmpty() && $vapid['public_key'] && $vapid['private_key']) {
            $push = new WebPush(['VAPID' => ['subject' => $vapid['subject'], 'publicKey' => $vapid['public_key'], 'privateKey' => $vapid['private_key']]]);
            $payload = json_encode(['title' => config('app.name'), 'body' => $this->message, 'url' => $this->url ?? '/']);
            foreach ($subscriptions as $s) {
                $push->queueNotification(Subscription::create(['endpoint' => $s->endpoint, 'publicKey' => $s->p256dh, 'authToken' => $s->auth]), $payload);
            }
            foreach ($push->flush() as $report) {
                if ($report->isSuccess()) {
                    $delivered = true;
                } elseif ($report->isSubscriptionExpired()) {
                    DB::table('push_subscriptions')->where('endpoint', $report->getEndpoint())->delete();
                }
            }
        }

        if (! $delivered && $user->phone) {
            SendSms::dispatchSync($user->phone, $this->message);
        }
    }
}
