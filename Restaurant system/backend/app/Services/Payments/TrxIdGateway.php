<?php

namespace App\Services\Payments;

use App\Contracts\MfsGateway;
use App\Models\MfsPersonalSim;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\InventoryQuotaService;
use App\Services\OrderService;
use App\Services\RestaurantLedgerService;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

class TrxIdGateway implements MfsGateway
{
    /** Switch to the next SIM once a SIM has taken this share of its monthly cap. */
    public const ROTATE_AT = 0.8;

    public const AWAITING = ['pending', 'auto_matched'];

    private const WEBHOOK_MAX_SKEW_SECONDS = 300;

    public function __construct(
        private InventoryQuotaService $inventory,
        private RestaurantLedgerService $ledger,
        private OrderService $orders,
    ) {}

    public function activeSim(string $provider): MfsPersonalSim
    {
        $month = now()->format('Y-m');

        return MfsPersonalSim::where('provider', $provider)->where('is_active', true)->orderBy('id')->get()
            ->first(fn (MfsPersonalSim $sim) => $this->usedThisMonth($sim, $month) < self::ROTATE_AT * (float) $sim->monthly_cap)
            ?? throw new DomainException("No {$provider} number is accepting payments right now.");
    }

    public function checkout(Order $order, string $provider, string $payerPhone): array
    {
        $this->assertEnabled();
        if ($order->status !== 'pending_payment' || $order->payment_method !== $provider || $this->minor($order->total) <= 0) {
            throw new DomainException('This order is not awaiting payment.');
        }

        $payment = DB::transaction(function () use ($order, $provider, $payerPhone) {
            $existing = Payment::where('order_id', $order->id)->whereIn('status', self::AWAITING)->lockForUpdate()->first();
            if ($existing) {
                return $existing;
            }
            // One unverified payment per phone, so a phone cannot hold many fake quota locks.
            // shortcut: two simultaneous checkouts from one phone can both pass; add a unique pending key if abused.
            if (Payment::where('payer_phone', $payerPhone)->where('mode', 'trxid')->whereIn('status', self::AWAITING)->exists()) {
                throw new ConflictHttpException('This phone number already has a payment waiting for verification.');
            }
            if ($this->orders->usesTodaysQuota($order) && ! DB::table('quota_locks')->where('order_id', $order->id)->exists()) {
                $this->inventory->lockQuota($order);
            }

            return Payment::forceCreate([
                'order_id' => $order->id,
                'method' => $provider,
                'mode' => 'trxid',
                'mfs_personal_sim_id' => $this->activeSim($provider)->id,
                'payer_phone' => $payerPhone,
                'amount' => $order->total,
                'status' => 'pending',
            ]);
        });

        return [
            'payment_id' => $payment->id,
            'provider' => $payment->method,
            'send_to' => $payment->sim->number,
            'amount' => number_format((float) $payment->amount, 2, '.', ''),
            'note' => 'Use "Send Money" only (not Cash Out or Payment). Send the exact amount, then submit your TrxID and the last 4 digits of your number.',
            'expires_at' => ($expires = DB::table('quota_locks')->where('order_id', $order->id)->min('expires_at'))
                ? \Illuminate\Support\Carbon::parse($expires)->toIso8601String() : null,
        ];
    }

    public function submitTrxId(Payment $payment, string $payerPhone, string $trxId, string $senderLast4): Payment
    {
        $this->assertEnabled();
        if ($payment->mode !== 'trxid' || $payment->status !== 'pending' || $payment->trx_id !== null || $payment->payer_phone !== $payerPhone) {
            throw new DomainException('This payment cannot take a TrxID.');
        }

        try {
            DB::transaction(function () use ($payment, $trxId, $senderLast4) {
                $payment->forceFill(['trx_id' => strtoupper(trim($trxId)), 'sender_last4' => $senderLast4])->save();
                $this->orders->transition(Order::whereKey($payment->order_id)->lockForUpdate()->first(), 'pending_approval');
            });
        } catch (UniqueConstraintViolationException) {
            throw new ConflictHttpException('This TrxID has already been used.');
        }

        return $payment;
    }

    /** Signed SMS-reader webhook: marks a submitted TrxID auto_matched when SIM and exact amount agree. */
    public function handleWebhook(Request $request): array
    {
        $this->assertEnabled();
        $secret = config('payments.sms_reader.secret') ?: throw new NotFoundHttpException;
        $timestamp = (int) $request->header('X-Timestamp');
        $expected = hash_hmac('sha256', $timestamp.'.'.$request->getContent(), $secret);
        if (abs(time() - $timestamp) > self::WEBHOOK_MAX_SKEW_SECONDS || ! hash_equals($expected, (string) $request->header('X-Signature'))) {
            throw new UnauthorizedHttpException('HMAC', 'Invalid signature.');
        }

        $data = $request->validate([
            'provider' => ['required', 'in:bkash,nagad'],
            'sim_number' => ['required', 'string', 'max:20'],
            'trx_id' => ['required', 'string', 'max:64'],
            'amount' => ['required', 'numeric', 'gt:0'],
        ]);

        $payment = Payment::with('sim')->where('method', $data['provider'])->where('trx_id', strtoupper(trim($data['trx_id'])))
            ->where('status', 'pending')->first();
        // shortcut: an SMS that arrives before the customer submits the TrxID is not stored; the manager approves by hand.
        if (! $payment || $payment->sim?->number !== $data['sim_number']) {
            return ['matched' => false, 'reason' => 'no_pending_payment'];
        }
        if ($this->minor($data['amount']) !== $this->minor($payment->amount)) {
            return ['matched' => false, 'reason' => 'amount_mismatch'];
        }

        $payment->forceFill(['status' => 'auto_matched', 'received_amount' => $data['amount']])->save();
        Order::whereKey($payment->order_id)->update(['updated_at' => now()]); // so the Client PC's next sync picks it up

        return ['matched' => true, 'payment_id' => $payment->id];
    }

    /** Manager App / Client PC only: exact amount, commit quota, record SIM usage, post journal, queue KOT. */
    public function approve(Order $order, User $manager, string|float|null $receivedAmount = null): Payment
    {
        $this->assertEnabled();

        return DB::transaction(function () use ($order, $manager, $receivedAmount) {
            $order = Order::whereKey($order->id)->lockForUpdate()->first();
            $payment = Payment::where('order_id', $order->id)->where('mode', 'trxid')->whereIn('status', self::AWAITING)
                ->whereNotNull('trx_id')->lockForUpdate()->first()
                ?? throw new DomainException('No submitted TrxID payment to approve for this order.');
            if ($order->status !== 'pending_approval') {
                throw new DomainException('This order is not awaiting approval.');
            }

            $received = $receivedAmount ?? $payment->received_amount ?? throw new DomainException('Confirm the amount received on the SIM.');
            if ($this->minor($received) !== $this->minor($order->total) || $this->minor($payment->amount) !== $this->minor($order->total)) {
                throw new DomainException('Amount received must equal the order grand total exactly.');
            }

            // A lock that expired while the customer was paying is taken again; 409 if the dish sold out meanwhile.
            $this->orders->commitQuotaFor($order);

            $payment->forceFill([
                'status' => 'approved', 'received_amount' => $received, 'approved_by' => $manager->id, 'approved_at' => now(),
            ])->save();

            $sim = MfsPersonalSim::whereKey($payment->mfs_personal_sim_id)->lockForUpdate()->first();
            $month = now()->format('Y-m');
            $sim->forceFill(['month_used' => round($this->usedThisMonth($sim, $month) + (float) $payment->amount, 2), 'usage_month' => $month])->save();

            $this->orders->transition($order, 'accepted', ['kot_requested_at' => now()]);
            $this->ledger->postOrderPaid($order, $payment);

            return $payment;
        });
    }

    private function assertEnabled(): void
    {
        if (config('payments.mfs_mode') !== 'trxid') {
            throw new NotFoundHttpException;
        }
    }

    private function usedThisMonth(MfsPersonalSim $sim, string $month): float
    {
        return $sim->usage_month === $month ? (float) $sim->month_used : 0.0;
    }

    private function minor(string|float|int|null $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }
}
