<?php

namespace App\Models;

use App\Services\Verifiers\ManualVerifier;
use App\Services\Verifiers\PaytmBusinessVerifier;
use App\Services\Verifiers\PaytmPgVerifier;
use App\Services\Verifiers\PhonePePgVerifier;
use App\Services\Verifiers\RazorpayPgVerifier;
use App\Services\Verifiers\RazorpayUpiPgVerifier;
use App\Services\Verifiers\Verifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class PaymentAccount extends Model
{
    // These providers have server-to-server order status verifiers. Manual
    // UTR accounts and the internal Sandbox simulator are deliberately absent.
    public const STATUS_VERIFIABLE_PROVIDERS = ['paytm_business', 'paytm_pg', 'phonepe_pg', 'razorpay_pg', 'razorpay_upi_pg'];

    public const RAZORPAY_PROVIDERS = ['razorpay_pg', 'razorpay_upi_pg'];

    public function isRazorpay(): bool
    {
        return in_array($this->provider, self::RAZORPAY_PROVIDERS, true);
    }

    public function supportsStatusVerification(): bool
    {
        return in_array($this->provider, self::STATUS_VERIFIABLE_PROVIDERS, true);
    }

    /**
     * Supported providers and the verifier that confirms payments for each.
     * To add a new provider, write a Verifier and register it here.
     */
    public const PROVIDERS = [
        'paytm_business' => ['label' => 'Paytm for Business (auto verify)', 'verifier' => PaytmBusinessVerifier::class, 'hosted' => false],
        'phonepe_pg' => ['label' => 'PhonePe PG (official)', 'verifier' => PhonePePgVerifier::class, 'hosted' => true],
        'paytm_pg' => ['label' => 'Paytm PG (official)', 'verifier' => PaytmPgVerifier::class, 'hosted' => true],
        'razorpay_pg' => ['label' => 'Razorpay Standard Checkout (official)', 'verifier' => RazorpayPgVerifier::class, 'hosted' => true],
        'razorpay_upi_pg' => ['label' => 'RazorPay QR', 'verifier' => RazorpayUpiPgVerifier::class, 'hosted' => true],
        'manual' => ['label' => 'Any UPI ID (manual verify)', 'verifier' => ManualVerifier::class, 'hosted' => false],
    ];

    protected $fillable = [
        'provider',
        'label',
        'upi_id',
        'payee_name',
        'credentials',
        'is_active',
        'is_default',
        'daily_limit',
    ];

    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return [
            'credentials' => 'encrypted:array',
            'is_active' => 'boolean',
            'is_default' => 'boolean',
            'archived_at' => 'datetime',
            'daily_limit' => 'decimal:2',
        ];
    }

    /**
     * Adds `used_today`: amount paid today plus open pending and in-review orders, i.e.
     * what counts against the daily limit.
     */
    public function scopeWithUsageToday(Builder $query): void
    {
        $query->withSum(['orders as used_today' => fn ($q) => $q->where(fn ($q) => $q
            ->where(fn ($q) => $q->where('status', Order::PAID)->where('paid_at', '>=', today()))
            ->orWhere(fn ($q) => $q->where('status', Order::PENDING)->where('expires_at', '>', now()))
            ->orWhere('status', Order::REVIEW))], 'amount');
        // Open manual invoices reserve the collection amount until settled or cancelled.
        $query->withSum(['manualInvoices as reserved_invoice_paise' => fn ($invoices) => $invoices
            ->where(fn ($query) => $query->where(fn ($open) => $open->whereIn('status', ['unpaid', 'overdue', 'pending_verification'])
                ->whereNot(fn ($expired) => $expired->dueForManualExpiry()))
                ->orWhere('paid_at', '>=', today()->utc()->toDateTimeString()))], 'total_minor');
    }

    public function usedToday(): float
    {
        return (float) ($this->used_today ?? 0) + ($this->reserved_invoice_paise ?? 0) / 100;
    }

    public function remainingToday(): ?float
    {
        return $this->daily_limit === null ? null : max(0, (float) $this->daily_limit - $this->usedToday());
    }

    public function canAccept(float $amount): bool
    {
        return $this->daily_limit === null || $this->usedToday() + $amount <= (float) $this->daily_limit;
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function razorpayWebhookEvents(): HasMany
    {
        return $this->hasMany(RazorpayWebhookEvent::class);
    }

    public function manualInvoices(): HasMany
    {
        return $this->hasMany(Invoice::class, 'manual_upi_account_id');
    }

    public function openOrders(): HasMany
    {
        return $this->orders()->whereIn('status', [Order::PENDING, Order::REVIEW]);
    }

    public function openSubscriptionOrders(): HasMany
    {
        return $this->openOrders()->whereNotNull('subscription_invoice_id');
    }

    public function openManualInvoices(): HasMany
    {
        return $this->manualInvoices()->where(fn ($query) => $query
            ->whereIn('status', ['unpaid', 'overdue', 'pending_verification'])
            ->orWhereHas('payments', fn ($payments) => $payments->where('status', 'requires_review')));
    }

    public function isMerchantUpi(): bool
    {
        return $this->provider === 'manual' && $this->credential('mode') === 'upi_merchant';
    }

    public function providerLabel(): string
    {
        if ($this->isMerchantUpi()) {
            return 'UPI merchant (manual UTR review)';
        }
        return self::PROVIDERS[$this->provider]['label'] ?? $this->provider;
    }

    /**
     * Official PGs: payment is created and verified by the provider, not a manual UPI QR.
     */
    public function isHosted(): bool
    {
        return self::PROVIDERS[$this->provider]['hosted'] ?? false;
    }

    public function environment(): ?string
    {
        return $this->isHosted() ? ($this->credential('environment') === 'production' ? 'production' : 'sandbox') : null;
    }

    /** Application environment; unknown hosted configurations fail closed. */
    public function paymentEnvironment(): ?string
    {
        return match ($this->provider) {
            'razorpay_pg', 'razorpay_upi_pg' => RazorpayPgVerifier::keyMatchesEnvironment($this->credential('key_id'), $this->credential('environment'))
                && filled($this->credential('key_secret'))
                ? ($this->credential('environment') === 'production' ? Order::LIVE : Order::SANDBOX)
                : null,
            'paytm_pg', 'phonepe_pg' => match ($this->credential('environment')) {
                'production' => Order::LIVE,
                'sandbox' => Order::SANDBOX,
                default => null,
            },
            'paytm_business', 'manual' => Order::LIVE,
            default => null,
        };
    }

    public function assertCompatibleWithOrder(Order $order): void
    {
        if ($order->payment_account_id !== $this->id || $order->user_id !== $this->user_id
            || ! in_array($order->environment, [Order::LIVE, Order::SANDBOX], true)
            || $this->paymentEnvironment() !== $order->environment) {
            throw ValidationException::withMessages([
                'payment_account_id' => 'The payment account does not match this order and its environment.',
            ]);
        }
    }

    // Historical method name retained for existing verifier callers. Hosted
    // Sandbox orders are permitted only with an explicitly matching account.
    public function assertLiveProviderOrder(Order $order, string $provider): void
    {
        $this->assertCompatibleWithOrder($order);

        if ($this->provider !== $provider
            || ($order->environment === Order::SANDBOX && ! $this->isHosted())
            || ($order->environment === Order::LIVE && $this->paymentEnvironment() !== Order::LIVE)) {
            throw ValidationException::withMessages([
                'payment_account_id' => 'Provider verification requires a matching account and environment.',
            ]);
        }
    }

    public function verifier(): Verifier
    {
        return app(self::PROVIDERS[$this->provider]['verifier']);
    }

    public function credential(string $key): ?string
    {
        return $this->credentials[$key] ?? null;
    }
}
