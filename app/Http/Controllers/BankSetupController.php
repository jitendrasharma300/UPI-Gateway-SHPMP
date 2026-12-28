<?php

namespace App\Http\Controllers;

use App\Models\PaymentAccount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class BankSetupController extends Controller
{
    public const METHODS = [
        'manual' => 'Manual UTR verification',
        'enquiry' => 'IndusInd UPI Transaction Enquiry API',
        'webhook' => 'Bank payment confirmation webhook',
        'reporting' => 'Bank transaction reporting API',
    ];

    public function edit(Request $request, PaymentAccount $account)
    {
        $this->checkOwner($request, $account);
        $account->loadCount(['orders', 'manualInvoices', 'openOrders', 'openSubscriptionOrders', 'openManualInvoices', 'razorpayWebhookEvents as razorpay_events_received']);
        return response()->view('accounts.banking', [
            'account' => $account,
            'draft' => $account->credentials['bank_setup'] ?? [],
            'methods' => self::METHODS,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function save(Request $request, PaymentAccount $account)
    {
        $this->checkOwner($request, $account);
        $poll = in_array($request->input('method'), ['enquiry','reporting'], true);
        $data = $request->validate([
            'method' => ['required','string',Rule::in(array_keys(self::METHODS))],
            'environment' => ['exclude_if:method,manual','required',Rule::in(['sandbox','production'])],
            'merchant_id' => ['exclude_if:method,manual','required','string','max:80','regex:/^[A-Za-z0-9_.-]+$/D'],
            'endpoint' => [Rule::excludeIf(! $poll),'required','string','max:512','url:https',function ($key,$value,$fail) {
                $parts = parse_url($value);
                if (!is_array($parts) || empty($parts['host']) || array_intersect(['user','pass','query','fragment'],array_keys($parts))) {
                    $fail('Enter an HTTPS endpoint without credentials, query or fragment.');
                }
            }],
            'client_id' => [Rule::excludeIf(! $poll),'nullable','string','max:150'],
            'interval' => [Rule::excludeIf(! $poll),'required','integer','between:10,86400'],
            'key_reference' => ['exclude_if:method,manual','nullable','string','max:80','regex:/^[A-Za-z0-9_.-]+$/D'],
        ]);
        DB::transaction(function () use ($request, $account, $data) {
            $locked = PaymentAccount::whereKey($account->id)->lockForUpdate()->firstOrFail();
            $this->checkOwner($request, $locked);
            $credentials = $locked->credentials;
            if ($data['method'] === 'manual') {
                unset($credentials['bank_setup']);
            } else {
                $credentials['bank_setup'] = $data;
            }
            $locked->update(['credentials' => $credentials]);
        });
        return redirect(route('accounts.banking', $account, absolute: false))
            ->with('status', $data['method'] === 'manual' ? 'Bank draft removed. Manual review is active.' : 'Draft saved. Manual UTR review remains active.');
    }

    private function checkOwner(Request $request, PaymentAccount $account): void
    {
        abort_unless($request->user()->id === $account->user_id && $account->isMerchantUpi() && ! $account->isArchived(), 404);
    }

    public function callback()
    {
        // Reserve the URL without accepting unverified bank notifications.
        return response()->json(['error' => 'bank_connector_not_configured'], 503);
    }
}
