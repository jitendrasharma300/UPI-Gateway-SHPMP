<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Support\CheckoutReturnUrl;
use App\Services\Billing\SubscriptionCheckout;
use App\Services\OrderService;
use App\Services\Verifiers\RazorpayPgVerifier;
use App\Services\Verifiers\RazorpayUpiPgVerifier;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

class CheckoutController extends Controller
{
    public function __construct(private OrderService $orders) {}

    public function show(Order $order)
    {
        $this->assertCheckoutOrder($order);
        if (($order->isPending() && ($order->expires_at === null || $order->isPastExpiry()))
            || $order->canRecoverLatePayment()) {
            $order = $this->orders->check($order);
        }

        if ($order->isPending() && $order->subscription_invoice_id && ! app(SubscriptionCheckout::class)->canCollect($order)) {
            return redirect()->route('billing.show', $order->subscription_invoice_id);
        }

        if ($order->isPending() && ! $order->isPastExpiry()
            && $order->paymentAccount->provider === RazorpayUpiPgVerifier::PROVIDER
            && $order->paymentAccount->verifier()->matchesCheckout($order)
            && $order->provider_checkout['expires_at'] > now()->timestamp) {
            request()->attributes->set('razorpay_upi_qr', true);
            return response()->view('pay-razorpay-upi', [
                'order' => $order, 'checkout' => $order->provider_checkout,
            ])->header('Cache-Control', 'private, no-store');
        }

        return response()->view('pay', [
            'order' => $order->load('paymentAccount', 'user'),
            'paidReturn' => $order->status === Order::PAID ? $this->redirectUrl($order) : null,
        ])->header('Cache-Control', 'private, no-store');
    }

    /**
     * Polled by the checkout page every few seconds.
     */
    public function status(Order $order)
    {
        $this->assertCheckoutOrder($order);
        if ($order->isPending() || $order->canRecoverLatePayment()) {
            $order = $this->orders->check($order);
        }

        return response()->json([
            'status' => $order->status,
            'redirect' => in_array($order->status, [Order::PAID, Order::EXPIRED])
                ? $this->redirectUrl($order)
                : null,
        ])->header('Cache-Control', 'private, no-store');
    }

    /**
     * Customer submits the UTR after paying to a manual-verification UPI ID.
     */
    public function submitUtr(Request $request, Order $order)
    {
        abort_unless($order->environment === Order::LIVE, 404);
        $this->assertCheckoutOrder($order);
        $data = $request->validate([
            'utr' => ['required', 'string', 'regex:/^\s*\d{12}\s*$/'],
        ], ['utr.regex' => 'UTR must be the 12-digit number shown in your UPI app after payment.']);

        $this->orders->submitCustomerUtr($order->load('paymentAccount'), $data['utr']);

        return redirect()->route('pay.show', $order);
    }

    /**
     * Send the customer to the PG's hosted checkout (PhonePe PG / Paytm PG).
     */
    public function start(Request $request, Order $order)
    {
        $this->assertCheckoutOrder($order);
        $order->load('paymentAccount');
        abort_unless($order->paymentAccount->isHosted(), 404);

        if ($order->isPending() && $order->expires_at === null) {
            $order = $this->orders->check($order);
        }

        if (! $order->isPending() || $order->isPastExpiry()) {
            return redirect()->route('pay.show', $order);
        }

        try {
            $checkout = DB::transaction(function () use ($order) {
                $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
                $account = $locked->paymentAccount()->lockForUpdate()->firstOrFail();
                $account->assertCompatibleWithOrder($locked);
                abort_unless($locked->environment === Order::LIVE
                    || ($locked->environment === Order::SANDBOX && $account->isHosted()), 404);
                $locked->setRelation('paymentAccount', $account);

                if (! $locked->isPending() || $locked->expires_at === null || $locked->isPastExpiry()) {
                    return null;
                }

                if ($locked->subscription_invoice_id && ! app(SubscriptionCheckout::class)->canCollect($locked)) {
                    return null;
                }
                $checkout = $locked->provider_checkout;
                // Razorpay Orders do not need session rotation. Reuse the same
                // order for all retries, even if the local expiry is near.
                if ($account->isRazorpay() && $checkout !== null) {
                    $verifier = $account->verifier();
                    if (! $verifier->matchesCheckout($locked)
                        || ! RazorpayPgVerifier::keyMatchesEnvironment($account->credential('key_id'), $account->credential('environment'))) {
                        throw new RuntimeException('Invalid Razorpay checkout binding.');
                    }
                    return isset($checkout['verified_callback'])
                        || ($account->provider === RazorpayUpiPgVerifier::PROVIDER && $checkout['expires_at'] <= now()->timestamp)
                        ? null : $checkout;
                }
                if (! $checkout || ($checkout['expires_at'] ?? 0) <= now()->timestamp + 30
                    || ($checkout['payment_account_id'] ?? null) !== $account->id
                    || ($checkout['payment_environment'] ?? null) !== $locked->environment
                    || ($checkout['provider'] ?? null) !== $account->provider) {
                    $verifier = $locked->paymentAccount->verifier();
                    $checkout = $verifier->startCheckout($locked, route('pay.return', $locked));
                    $this->validateCheckout($checkout);
                    $checkout['payment_account_id'] = $account->id;
                    $checkout['payment_environment'] = $locked->environment;
                    $checkout['provider'] = $account->provider;
                    $locked->forceFill(['provider_checkout' => $checkout])->save();
                }

                return $checkout;
            });
        } catch (RuntimeException $e) {
            return redirect()->route('pay.show', $order)
                ->withErrors(['checkout' => $order->paymentAccount->provider === RazorpayUpiPgVerifier::PROVIDER
                    ? 'RazorPay QR is unavailable. Check QR API activation, credentials and remaining order time. If debited, do not pay again.'
                    : 'Checkout is temporarily unavailable. Please retry later.']);
        }

        if ($checkout === null) {
            return redirect()->route('pay.show', $order);
        }

        $this->validateCheckout($checkout);

        if ($checkout['type'] === RazorpayUpiPgVerifier::TYPE) {
            return redirect()->to(route('pay.show', $order, absolute: false), 303);
        }

        if ($checkout['type'] === 'razorpay') {
            // Grant the third-party Checkout script permissions on this page only.
            $request->attributes->set('razorpay_checkout', true);
            return response()->view('pay-razorpay', [
                'order' => $order,
                'checkout' => $checkout,
                'keyId' => $order->paymentAccount->credential('key_id'),
            ])->header('Cache-Control', 'private, no-store');
        }

        return $checkout['type'] === 'redirect'
            ? redirect()->away($checkout['url'])
            : view('pay-redirect', ['order' => $order, 'checkout' => $checkout]);
    }

    private function validateCheckout(array $checkout): void
    {
        if (($checkout['type'] ?? null) === RazorpayUpiPgVerifier::TYPE) {
            if (! RazorpayUpiPgVerifier::validQrId($checkout['provider_qr_id'] ?? null)
                || RazorpayUpiPgVerifier::imageUrl($checkout['url'] ?? null) !== ($checkout['url'] ?? false)
                || ! is_int($checkout['expires_at'] ?? null) || ! is_int($checkout['qr_created_at'] ?? null)
                || $checkout['qr_created_at'] >= $checkout['expires_at']) {
                throw new RuntimeException('Invalid RazorPay QR checkout response.');
            }
            return;
        }
        if (($checkout['type'] ?? null) === 'razorpay') {
            if (($checkout['url'] ?? null) !== RazorpayPgVerifier::CHECKOUT
                || ! RazorpayPgVerifier::validOrderId($checkout['provider_order_id'] ?? null)) {
                throw new RuntimeException('Invalid Razorpay checkout response.');
            }
            return;
        }

        if (! in_array($checkout['type'] ?? null, ['redirect', 'form'], true)
            || ! isset($checkout['url'])
            || ! filter_var($checkout['url'], FILTER_VALIDATE_URL)
            || strtolower((string) parse_url($checkout['url'], PHP_URL_SCHEME)) !== 'https') {
            throw new RuntimeException('The payment provider returned an invalid checkout URL. Please try again.');
        }

        if (($checkout['type'] ?? null) === 'form' && ! is_array($checkout['fields'] ?? null)) {
            throw new RuntimeException('The payment provider returned an invalid checkout response. Please try again.');
        }
    }

    /** Verify Standard Checkout's signed handler response before checking payment status. */
    public function verifyRazorpay(Request $request, Order $order)
    {
        $this->assertCheckoutOrder($order);
        abort_unless($order->paymentAccount->provider === 'razorpay_pg', 404);

        $validator = Validator::make($request->all(), [
            'razorpay_payment_id' => ['required', 'string', 'regex:/^pay_[A-Za-z0-9]{1,80}$/D'],
            'razorpay_order_id' => ['required', 'string', 'regex:/^order_[A-Za-z0-9]{1,80}$/D'],
            'razorpay_signature' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
        ]);
        if ($validator->fails()) {
            return redirect()->to(route('pay.show', $order, absolute: false), 303)
                ->withErrors(['checkout' => 'Payment response could not be verified. If debited, do not pay again.']);
        }
        $data = $validator->validated();

        try {
            $valid = DB::transaction(function () use ($order, $data) {
                $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
                $account = $locked->paymentAccount()->lockForUpdate()->firstOrFail();
                $locked->setRelation('paymentAccount', $account);
                if ($account->provider !== 'razorpay_pg'
                    || ! $account->verifier()->verifySignature($locked, $data['razorpay_order_id'], $data['razorpay_payment_id'], $data['razorpay_signature'])) {
                    return false;
                }
                // Store the authenticated callback, but do not mark paid here.
                // Only the server's captured-payment API evidence can do that.
                if ($locked->isPending() || $locked->status === Order::EXPIRED) {
                    $checkout = $locked->provider_checkout;
                    $checkout['verified_callback'] = $data;
                    $locked->forceFill(['provider_checkout' => $checkout])->save();
                }
                return true;
            });
        } catch (RuntimeException) {
            $valid = false;
        }

        if (! $valid) {
            return redirect()->to(route('pay.show', $order, absolute: false), 303)
                ->withErrors(['checkout' => 'Payment signature could not be verified. If debited, do not pay again.']);
        }

        if ($order->isPending() || $order->canRecoverLatePayment()) {
            $this->orders->check($order, force: true);
        }
        return redirect()->to(route('pay.show', $order, absolute: false), 303);
    }

    /**
     * The PG sends the customer back here. We ignore whatever the PG posted
     * and ask its Status API instead.
     */
    public function return(Order $order)
    {
        $this->assertCheckoutOrder($order);
        if ($order->isPending() || $order->canRecoverLatePayment()) {
            $this->orders->check($order, force: true);
        }

        return redirect()->to(route('pay.show', $order, absolute: false), 303);
    }

    public function qr(Order $order)
    {
        abort_unless($order->environment === Order::LIVE, 404);
        $this->assertCheckoutOrder($order);
        abort_unless($order->isPending() && ! $order->paymentAccount->isHosted(), 404);

        if ($order->subscription_invoice_id) {
            abort_unless(! $order->isPastExpiry() && app(SubscriptionCheckout::class)->canCollect($order), 409);
        }
        $writer = new Writer(
            new ImageRenderer(new RendererStyle(320, 1), new SvgImageBackEnd)
        );

        return response($writer->writeString($order->upiIntentUrl()), 200, [
            'Content-Type' => 'image/svg+xml',
            'Cache-Control' => $order->subscription_invoice_id ? 'private, no-store' : 'private, max-age=600',
        ]);
    }

    /**
     * Build the redirect URL — re-validates the host allowlist at redirect time
     * so that a domain that was removed after order creation is no longer honoured.
     */
    private function redirectUrl(Order $order): ?string
    {
        if ($order->subscription_invoice_id) {
            return route('billing.show', $order->subscription_invoice_id, absolute: false);
        }
        return CheckoutReturnUrl::forOrder($order);
    }

    private function assertCheckoutOrder(Order $order): void
    {
        abort_unless($order->environment === Order::LIVE
            || ($order->environment === Order::SANDBOX && $order->payment_account_id !== null), 404);
        $order->load('paymentAccount');
        abort_unless($order->paymentAccount, 422, 'A matching payment account is required.');
        $order->paymentAccount->assertCompatibleWithOrder($order);
        abort_unless($order->environment === Order::LIVE || $order->paymentAccount->isHosted(), 404);
    }
}
