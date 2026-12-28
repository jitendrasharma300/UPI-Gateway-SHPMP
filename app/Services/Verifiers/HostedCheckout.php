<?php

namespace App\Services\Verifiers;

use App\Models\Order;

/**
 * Official gateways that create a provider-backed checkout or dynamic QR
 * instead of a manually generated UPI intent.
 */
interface HostedCheckout
{
    /**
     * Create the payment session at the provider.
     *
     * @return array{type: 'redirect'|'form'|'razorpay'|'razorpay_upi_qr', url: string, fields?: array<string, string>, expires_at: int, provider_order_id?: string, provider_qr_id?: string, qr_created_at?: int}
     *
     * @throws \RuntimeException when the provider refuses the request
     */
    public function startCheckout(Order $order, string $returnUrl): array;
}
