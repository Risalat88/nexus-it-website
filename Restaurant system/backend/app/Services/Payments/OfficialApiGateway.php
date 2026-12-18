<?php

namespace App\Services\Payments;

use App\Contracts\MfsGateway;
use App\Models\Order;
use App\Models\Payment;
use DomainException;
use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Hidden until MFS_MODE=official_api and the commented BKASH_/NAGAD_ keys in .env are filled in. */
class OfficialApiGateway implements MfsGateway
{
    public function checkout(Order $order, string $provider, string $payerPhone): array
    {
        $this->credentials($provider);

        throw new HttpException(501, 'Official API checkout is not implemented yet.');
    }

    public function handleWebhook(Request $request): array
    {
        $this->assertEnabled();

        throw new HttpException(501, 'Official API webhook is not implemented yet.');
    }

    /** Hook for the provider adapter: call after its signature/status check passes. Never trusts the payload amount loosely. */
    public function verifyPaidAmount(Payment $payment, string|float $paidAmount): void
    {
        $this->assertEnabled();
        if ((int) round((float) $paidAmount * 100) !== (int) round((float) $payment->amount * 100)) {
            throw new DomainException('Paid amount does not match the payment exactly.');
        }
    }

    private function credentials(string $provider): array
    {
        $this->assertEnabled();
        $credentials = config("payments.{$provider}") ?? [];
        if (in_array(null, $credentials, true) || $credentials === []) {
            throw new LogicException("Official API credentials for {$provider} are not configured.");
        }

        return $credentials;
    }

    private function assertEnabled(): void
    {
        if (config('payments.mfs_mode') !== 'official_api') {
            throw new LogicException('Official API gateway is disabled (MFS_MODE=trxid).');
        }
    }
}
