<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\PaymentAccount;
use Illuminate\Http\Request;

class AccountApiController extends Controller
{
    /**
     * The merchant's UPI accounts, so API clients know which
     * `payment_account_id` values exist and how much room is left today.
     */
    public function index(Request $request)
    {
        $merchant = $request->user();
        $environment = $request->attributes->get('payment_environment', Order::LIVE);

        $query = $merchant->paymentAccounts();
        if ($environment === Order::SANDBOX) {
            // Match the Sandbox order service's daily limit accounting.
            $query->withSum(['orders as used_today' => fn ($q) => $q->where('environment', Order::SANDBOX)
                ->where(fn ($q) => $q->where(fn ($q) => $q->where('status', Order::PAID)->where('paid_at', '>=', today()))
                    ->orWhere(fn ($q) => $q->where('status', Order::PENDING)->where('expires_at', '>', now())))], 'amount');
        } else {
            $query->withUsageToday();
        }
        $accounts = $query->oldest()->get()
            ->filter(fn (PaymentAccount $a) => $a->paymentEnvironment() === $environment)
            ->values()
            ->map(fn (PaymentAccount $a) => [
                'id' => $a->id,
                'label' => $a->label,
                'upi_id' => $a->upi_id,
                'provider' => $a->provider,
                'environment' => $environment,
                'is_active' => $a->is_active,
                'is_default' => $a->is_default,
                'daily_limit' => $a->daily_limit,
                'used_today' => number_format($a->usedToday(), 2, '.', ''),
                'remaining_today' => $a->remainingToday() === null ? null : number_format($a->remainingToday(), 2, '.', ''),
            ]);

        return response()->json(['success' => true, 'environment' => $environment, 'rotation_mode' => $environment === Order::LIVE ? $merchant->rotation_mode : null, 'data' => $accounts]);
    }
}
