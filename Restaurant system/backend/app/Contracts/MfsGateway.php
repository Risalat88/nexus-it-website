<?php

namespace App\Contracts;

use App\Models\Order;
use Illuminate\Http\Request;

/** Bound to TrxIdGateway or OfficialApiGateway by MFS_MODE; never both. */
interface MfsGateway
{
    /** Starts an MFS payment for the order and returns what the customer needs to pay. */
    public function checkout(Order $order, string $provider, string $payerPhone): array;

    /** Verifies an inbound webhook. Never approves a payment on its own. */
    public function handleWebhook(Request $request): array;
}
