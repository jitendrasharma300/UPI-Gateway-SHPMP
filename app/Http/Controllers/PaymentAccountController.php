<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\PaymentAccount;
use App\Models\User;
use App\Services\MerchantEntitlements;
use App\Services\Verifiers\RazorpayPgVerifier;
use App\Support\RazorpayWebhookSignature;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PaymentAccountController extends Controller
{
    public function index(Request $request)
    {
        return view('accounts.index', [
            'accounts' => $request->user()->paymentAccounts()->withCount(['orders', 'manualInvoices', 'openOrders', 'openSubscriptionOrders', 'openManualInvoices'])
                ->withCount(['razorpayWebhookEvents as razorpay_events_received', 'razorpayWebhookEvents as razorpay_events_pending' => fn ($query) => $query->where('status', 'pending'), 'razorpayWebhookEvents as razorpay_events_failed' => fn ($query) => $query->where('status', 'failed')])
                ->withUsageToday()->oldest()->get(),
            'archivedAccounts' => PaymentAccount::where('user_id', $request->user()->id)
                ->whereNotNull('archived_at')
                ->withCount(['orders', 'openOrders', 'manualInvoices', 'razorpayWebhookEvents'])
                ->latest('archived_at')->orderByDesc('id')->paginate(12, ['*'], 'archived_page'),
            'rotation' => $request->user()->rotation_mode,
        ]);
    }

    public function create()
    {
        $providers = PaymentAccount::PROVIDERS;
        if (! (bool) config('gateway.enable_paytm_business', true)) {
            unset($providers['paytm_business']);
        }

        return view('accounts.create', ['providers' => $providers]);
    }

    public function store(Request $request)
    {
        $provider = $request->input('provider');
        if ($provider === 'paytm_business' && ! (bool) config('gateway.enable_paytm_business', true)) {
            throw ValidationException::withMessages([
                'provider' => 'Paytm for Business integration is disabled by platform policy.',
            ]);
        }

        $hosted = is_string($provider) && (PaymentAccount::PROVIDERS[$provider]['hosted'] ?? false);

        $data = $request->validate([
            'provider' => ['required', Rule::in([...array_keys(PaymentAccount::PROVIDERS), 'upi_merchant'])],
            'acquirer_name' => ['exclude_unless:provider,upi_merchant','required','string','max:80'],
            'merchant_mcc' => ['exclude_unless:provider,upi_merchant','required','string','regex:/^[0-9]{4}$/D'],
            'label' => ['required', 'string', 'max:60'],
            // PG accounts have no UPI ID of their own; customers pay on the PG's checkout.
            'upi_id' => [Rule::requiredIf(! $hosted), 'nullable', 'string', 'max:100', 'regex:/^[a-zA-Z0-9.\-_]{2,256}@[a-zA-Z]{2,64}$/'],
            'payee_name' => ['required', 'string', 'max:60'],
            'daily_limit' => ['nullable', 'numeric', 'min:1', 'max:10000000'],
            'mid' => ['required_if:provider,paytm_business,paytm_pg', 'nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9]+$/'],
            'merchant_key' => ['required_if:provider,paytm_pg', 'nullable', 'string', 'max:100'],
            'website_name' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9_]+$/'],
            'client_id' => ['required_if:provider,phonepe_pg', 'nullable', 'string', 'max:150'],
            'client_secret' => ['required_if:provider,phonepe_pg', 'nullable', 'string', 'max:200'],
            'client_version' => ['required_if:provider,phonepe_pg', 'nullable', 'string', 'max:10'],
            'key_id' => ['exclude_unless:provider,razorpay_pg,razorpay_upi_pg', 'required', 'string', 'max:100', 'regex:/^rzp_(test|live)_[A-Za-z0-9]+$/D'],
            'key_secret' => ['exclude_unless:provider,razorpay_pg,razorpay_upi_pg', 'required', 'string', 'max:200'],
            'razorpay_webhook_secret' => ['exclude_unless:provider,razorpay_pg,razorpay_upi_pg', 'nullable', 'string', RazorpayWebhookSignature::SECRET_RULE],
            'environment' => [Rule::requiredIf($hosted), 'nullable', Rule::in(['sandbox', 'production'])],
        ], [
            'upi_id.regex' => 'Enter a valid UPI ID, e.g. yourname@paytm.',
            'upi_id.required' => 'UPI ID is required for this account type.',
            'mid.required_if' => 'Paytm MID is required.',
            'merchant_key.required_if' => 'Paytm Merchant Key is required.',
            'client_id.required_if' => 'PhonePe Client ID is required.',
            'client_secret.required_if' => 'PhonePe Client Secret is required.',
            'client_version.required_if' => 'PhonePe Client Version is required.',
        ]);

        if (in_array($data['provider'], PaymentAccount::RAZORPAY_PROVIDERS, true)
            && ! RazorpayPgVerifier::keyMatchesEnvironment($data['key_id'], $data['environment'])) {
            throw ValidationException::withMessages(['key_id' => 'Use rzp_test_ keys in Sandbox and rzp_live_ keys in Production.']);
        }

        if (in_array($data['provider'], PaymentAccount::RAZORPAY_PROVIDERS, true)
            && isset($data['razorpay_webhook_secret'])
            && hash_equals($data['key_secret'], $data['razorpay_webhook_secret'])) {
            throw ValidationException::withMessages(['razorpay_webhook_secret' => 'Use a separate webhook secret, not the Razorpay API Key Secret.']);
        }

        $credentials = match ($data['provider']) {
            'upi_merchant' => [
                'mode' => 'upi_merchant',
                'bank' => $data['acquirer_name'],
                'mcc' => $data['merchant_mcc'],
            ],
            'paytm_business' => ['mid' => $data['mid']],
            'paytm_pg' => [
                'mid' => $data['mid'],
                'merchant_key' => $data['merchant_key'],
                'website_name' => ($data['website_name'] ?? null) ?: ($data['environment'] === 'production' ? 'DEFAULT' : 'WEBSTAGING'),
                'environment' => $data['environment'],
            ],
            'razorpay_pg', 'razorpay_upi_pg' => [
                'key_id' => $data['key_id'],
                'key_secret' => $data['key_secret'],
                'razorpay_webhook_secret' => $data['razorpay_webhook_secret'] ?? null,
                'environment' => $data['environment'],
            ],
            'phonepe_pg' => [
                'client_id' => $data['client_id'],
                'client_secret' => $data['client_secret'],
                'client_version' => $data['client_version'],
                'environment' => $data['environment'],
            ],
            default => null,
        };

        $user = $request->user();
        $created = DB::transaction(function () use ($user, $data, $credentials, $hosted) {
            $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            app(MerchantEntitlements::class)->assertCanAddAccount($user);
            $account = $user->paymentAccounts()->create([
                // Merchant QR uses the existing statement-based UTR review workflow.
                'provider' => $data['provider'] === 'upi_merchant' ? 'manual' : $data['provider'],
                'label' => $data['label'],
                'upi_id' => $hosted ? null : $data['upi_id'],
                'payee_name' => $data['payee_name'],
                'credentials' => $credentials,
                'is_default' => ! $user->paymentAccounts()->exists(),
                'daily_limit' => $data['daily_limit'] ?? null,
            ]);
            app(MerchantEntitlements::class)->record($user, 'payment_accounts', 'account', (string) $account->id);
            return $account;
        });
        if ($created->isMerchantUpi()) {
            return redirect(route('accounts.banking', $created, absolute: false))->with('status', 'UPI account added. Manual UTR review is active.');
        }

        if ($created->isRazorpay()) {
            return redirect()->to(route('accounts.index', absolute: false).'#razorpay-webhook-'.$created->id)
                ->with('status', 'Razorpay account added. Configure its incoming webhook below.');
        }

        return redirect()->route('accounts.index')->with('status', 'Payment account added.');
    }

    public function updateRazorpayWebhook(Request $request, PaymentAccount $account)
    {
        $this->authorizeOwner($request, $account);
        abort_unless($account->isRazorpay() && $account->paymentEnvironment(), 404);

        // Keep validation messages scoped to this particular account card.
        $bag = 'razorpay_webhook_'.$account->id;
        $data = $request->validateWithBag($bag, [
            'operation' => ['nullable', Rule::in(['save', 'generate'])],
            'razorpay_webhook_secret' => ['exclude_if:operation,generate', 'required', 'string', RazorpayWebhookSignature::SECRET_RULE],
            'revoke_previous' => ['nullable', 'boolean'],
        ], [
            'razorpay_webhook_secret.regex' => 'Enter a webhook secret of 16–200 printable characters without spaces.',
        ]);
        $generate = ($data['operation'] ?? 'save') === 'generate';
        $new = $generate ? bin2hex(random_bytes(32)) : $data['razorpay_webhook_secret'];
        $revoke = (bool) ($data['revoke_previous'] ?? false);

        try {
            DB::transaction(function () use ($request, $account, $new, $revoke) {
                $locked = PaymentAccount::whereKey($account->id)->lockForUpdate()->firstOrFail();
                $this->authorizeOwner($request, $locked);
                abort_unless($locked->isRazorpay() && $locked->paymentEnvironment(), 404);
                $credentials = $locked->credentials ?? [];
                if (hash_equals((string) ($credentials['key_secret'] ?? ''), $new)) {
                    throw ValidationException::withMessages(['razorpay_webhook_secret' => 'Use a separate webhook secret, not the Razorpay API Key Secret.']);
                }

                $current = $credentials['razorpay_webhook_secret'] ?? null;
                if ($revoke) {
                    // Immediate revocation for suspected compromise.
                    unset($credentials['razorpay_webhook_previous_secret'], $credentials['razorpay_webhook_previous_until']);
                } elseif ($current && ! hash_equals($current, $new)) {
                    if (($credentials['razorpay_webhook_previous_until'] ?? 0) > now()->timestamp) {
                        throw ValidationException::withMessages(['razorpay_webhook_secret' => 'An old secret is still within its retry window. Wait for it to expire or revoke it immediately if appropriate.']);
                    }
                    $credentials['razorpay_webhook_previous_secret'] = $current;
                    $credentials['razorpay_webhook_previous_until'] = now()->timestamp + RazorpayWebhookSignature::ROTATION_GRACE_SECONDS;
                }
                $credentials['razorpay_webhook_secret'] = $new;

                // The encrypted:array cast protects credentials at rest.
                // Confirm the persisted value before returning a success.
                if (! $locked->update(['credentials' => $credentials])
                    || ! hash_equals($new, (string) $locked->refresh()->credential('razorpay_webhook_secret'))) {
                    throw ValidationException::withMessages(['razorpay_webhook_secret' => 'Could not verify the saved secret. Reload this account and try again.']);
                }
            }, 3);
        } catch (QueryException) {
            throw ValidationException::withMessages(['razorpay_webhook_secret' => 'Could not save the webhook secret. Please check your database and try again.'])->errorBag($bag);
        } catch (ValidationException $exception) {
            throw $exception->errorBag($bag);
        }

        $message = $generate
            ? 'Webhook secret generated and saved successfully! Copy it now to the matching Razorpay Dashboard webhook.'
            : 'Webhook secret saved successfully! Use the matching secret in Razorpay Dashboard.';

        if ($request->expectsJson()) {
            $result = ['account_id' => $account->id, 'configured' => true, 'message' => $message];
            // A generated secret is returned only once to its authenticated
            // owner. A manually entered secret is never echoed back.
            if ($generate) {
                $result['generated_secret'] = $new;
            }
            return response()->json($result)->header('Cache-Control', 'private, no-store');
        }

        $redirect = redirect()->to(route('accounts.index', absolute: false).'#razorpay-webhook-'.$account->id)
            ->with($bag.'_status', $message);
        if ($generate) {
            $redirect->with($bag.'_generated_once', Crypt::encryptString($new));
        }
        return $redirect;
    }

    public function updateLimit(Request $request, PaymentAccount $account)
    {
        $this->authorizeOwner($request, $account);

        $data = $request->validate(['daily_limit' => ['nullable', 'numeric', 'min:1', 'max:10000000']]);
        DB::transaction(function () use ($request, $account, $data) {
            $locked = PaymentAccount::whereKey($account->id)->lockForUpdate()->firstOrFail();
            $this->authorizeOwner($request, $locked);
            $locked->update(['daily_limit' => $data['daily_limit'] ?? null]);
        });
        $account->refresh();

        return back()->with('status', $account->daily_limit === null
            ? "{$account->label}: daily limit removed."
            : "{$account->label}: daily limit set to ₹".number_format((float) $account->daily_limit).'.');
    }

    public function toggle(Request $request, PaymentAccount $account)
    {
        $this->authorizeOwner($request, $account);
        // New forms send the desired state, so accidental repeated submissions
        // cannot flip it back. Older clients can still use the toggle route.
        $data = $request->validate(['is_active' => ['sometimes', 'required', 'boolean']]);
        $active = DB::transaction(function () use ($request, $account, $data) {
            $merchant = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $locked = PaymentAccount::whereKey($account->id)->lockForUpdate()->firstOrFail();
            $this->authorizeOwner($request, $locked);
            $active = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : ! $locked->is_active;
            if ($active && ! $locked->is_active) {
                app(MerchantEntitlements::class)->assertCanAddAccount($merchant);
            }
            if (! $locked->update(['is_active' => $active])) {
                throw ValidationException::withMessages(['account' => 'Could not update the account.']);
            }

            return $active;
        }, 3);

        return $this->accountActionResponse($request, $active ? 'Account enabled.' : 'Account disabled.');
    }

    /** Change the display label only; credentials, payee and order IDs are unchanged. */
    public function updateLabel(Request $request, PaymentAccount $account)
    {
        $this->authorizeOwner($request, $account);
        if (is_string($request->input('label'))) {
            $request->merge(['label' => trim($request->input('label'))]);
        }
        $data = $request->validate([
            'label' => ['required', 'string', 'max:60'],
        ]);

        try {
            DB::transaction(function () use ($request, $account, $data) {
                User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
                $locked = PaymentAccount::whereKey($account->id)->lockForUpdate()->firstOrFail();
                $this->authorizeOwner($request, $locked);
                if (! $locked->update(['label' => $data['label']])) {
                    throw ValidationException::withMessages(['label' => 'Could not update the account label.']);
                }
            }, 3);
        } catch (QueryException) {
            return back()->withErrors(['label' => 'Could not update the account label. Please try again.']);
        }

        return back()->with('status', 'Account label updated successfully!');
    }

    public function clearDefault(Request $request, PaymentAccount $account)
    {
        $this->authorizeOwner($request, $account);
        DB::transaction(function () use ($request, $account) {
            User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $locked = PaymentAccount::whereKey($account->id)->lockForUpdate()->firstOrFail();
            $this->authorizeOwner($request, $locked);
            if ($locked->is_default && ($locked->openManualInvoices()->exists() || $locked->openSubscriptionOrders()->exists())) {
                throw ValidationException::withMessages(['account' => 'Settle this account’s open billing invoices or subscription payments before removing its default designation.']);
            }
            if (! $locked->update(['is_default' => false])) {
                throw ValidationException::withMessages(['account' => 'Could not remove the default designation. Please try again.']);
            }
        }, 3);

        return $this->accountActionResponse($request, 'Account is no longer the default.');
    }

    public function makeDefault(Request $request, PaymentAccount $account)
    {
        $this->authorizeOwner($request, $account);

        DB::transaction(function () use ($request, $account) {
            $merchant = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $locked = PaymentAccount::whereKey($account->id)->lockForUpdate()->firstOrFail();
            $this->authorizeOwner($request, $locked);
            $merchant->paymentAccounts()->where('payment_accounts.id', '!=', $locked->id)->update(['is_default' => false]);
            if (! $locked->update(['is_default' => true])) {
                throw ValidationException::withMessages(['account' => 'Could not set the default account.']);
            }
        }, 3);

        return $this->accountActionResponse($request, 'Default account updated.');
    }

    public function destroy(Request $request, PaymentAccount $account)
    {
        $this->authorizeOwner($request, $account);
        $data = $request->validate([
            'operation' => ['nullable', Rule::in(['retire'])],
            'recreate' => ['nullable', 'boolean'],
        ]);
        $recreate = (bool) ($data['recreate'] ?? false);

        try {
            $result = DB::transaction(function () use ($request, $account, $recreate) {
                // Same lock order as payment-account creation, order creation,
                // default selection and billing checkout. A new payment cannot
                // be assigned while this account is being removed.
                User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
                $locked = PaymentAccount::whereKey($account->id)->lockForUpdate()->firstOrFail();
                $this->authorizeOwner($request, $locked);

                // The UI and server enforce the same two prerequisites.
                // Recheck them inside the same locked transaction as creation.
                abort_if($recreate && ! $locked->isMerchantUpi(), 404);
                if ($locked->is_active || $locked->is_default) {
                    throw ValidationException::withMessages([
                        'account' => 'Disable this account and remove its default designation before deleting.',
                    ]);
                }
                if ($locked->openManualInvoices()->exists() || $locked->openSubscriptionOrders()->exists()) {
                    throw ValidationException::withMessages([
                        'account' => 'This account has unsettled billing invoices or subscription payments. Resolve them before removing the account.',
                    ]);
                }

                // All account types are archived, including unused accounts.
                // Never delete the row: existing orders, verification leases,
                // provider credentials and delayed webhook events retain their
                // original payment-account association. New orders exclude it.
                $openOrders = $locked->openOrders()->exists();
                $locked->is_active = false;
                $locked->is_default = false;
                $locked->archived_at = now();
                if (! $locked->save()) {
                    throw ValidationException::withMessages(['account' => 'Could not remove the account. Please try again.']);
                }
                return $openOrders
                    ? 'Account removed from new payment selection. Existing payment links and reviews remain linked to the original account.'
                    : 'Account deleted successfully from the active list. Account and payment history retained.';
            }, 3);
        } catch (QueryException) {
            return back()->withErrors(['account' => 'Could not remove the account. Please check the database and try again.']);
        }

        $destination = $recreate
            ? route('accounts.create', ['provider' => 'upi_merchant'], absolute: false)
            : route('accounts.index', absolute: false);

        return redirect()->to($destination)->with('status', $result);
    }

    private function accountActionResponse(Request $request, string $message)
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $message]);
        }

        return redirect()->to(route('accounts.index', absolute: false), 303)->with('status', $message);
    }

    private function authorizeOwner(Request $request, PaymentAccount $account): void
    {
        abort_unless($account->user_id === $request->user()->id && ! $account->isArchived(), 404);
    }
}
