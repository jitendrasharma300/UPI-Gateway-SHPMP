<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\User;
use App\Services\MerchantEntitlements;
use App\Services\OrderService;
use App\Services\WebhookHistoryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class OrderController extends Controller
{
    public function __construct(private OrderService $orders) {}

    private const MAX_ARCHIVE_BATCH = 500;

    public function index(Request $request, ?User $merchant = null)
    {
        abort_if($merchant && $merchant->role !== 'merchant', 404);
        $owner = $merchant ?? $request->user();
        $environment = $request->query('environment') === Order::SANDBOX ? Order::SANDBOX : Order::LIVE;
        $history = $merchant === null && $request->query('history') === 'deleted';
        $base = $owner->orders()->where('environment', $environment);
        if ($history) {
            $base->whereNotNull('dashboard_archived_at');
        } elseif ($merchant === null) {
            $base->dashboardVisible();
        }

        $accountId = $request->query('payment_account_id');
        $accountId = is_string($accountId) && ctype_digit($accountId) ? $accountId : null;
        if ($accountId !== null) {
            $base->where('payment_account_id', $accountId);
        }

        $search = $request->query('q');
        $search = is_string($search) ? mb_substr(trim($search), 0, 120) : '';
        if ($search !== '') {
            // Escape user-entered LIKE wildcards with an explicit portable
            // escape character; all values are passed as query bindings.
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
            $base->where(fn ($q) => $q->whereRaw("order_no LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("client_order_id LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("utr LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("provider_txn_id LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("customer_name LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("customer_mobile LIKE ? ESCAPE '!'", [$pattern]));
        }

        $counts = (clone $base)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $status = $request->query('status');
        $status = in_array($status, [...Order::DASHBOARD_ARCHIVABLE_STATUSES, Order::PAID, Order::REVIEW], true) ? $status : '';
        $query = (clone $base)->when($status !== '', fn ($q) => $q->where('status', $status));
        $canSelect = $merchant === null && ! $history;
        $eligibleIds = collect();
        $eligibleCount = 0;
        if ($canSelect) {
            // A bounded, explicit snapshot of matching IDs (not a wildcard
            // bulk-delete query). Newly created orders cannot be selected.
            $eligible = (clone $query)->dashboardArchivable();
            $eligibleCount = (clone $eligible)->count();
            if ($eligibleCount > 0 && $eligibleCount <= self::MAX_ARCHIVE_BATCH) {
                $eligibleIds = $eligible->orderBy('id')->limit(self::MAX_ARCHIVE_BATCH)->pluck('id');
            }
        }

        return view('orders.index', [
            'merchantPreview' => $merchant,
            'orders' => $query->with('paymentAccount')->latest()->orderByDesc('id')->paginate(20)->withQueryString(),
            'counts' => $counts,
            'environment' => $environment,
            'accountId' => $accountId,
            'search' => $search,
            'currentStatus' => $status,
            'history' => $history,
            'canSelect' => $canSelect,
            'eligibleCount' => $eligibleCount,
            'eligibleIds' => $eligibleIds,
            'maxArchiveBatch' => self::MAX_ARCHIVE_BATCH,
        ]);
    }

    /** Remove from the merchant list only, with locked rechecks per order. */
    public function archiveSelected(Request $request)
    {
        $data = $request->validate([
            'environment' => ['required', Rule::in([Order::LIVE, Order::SANDBOX])],
            'order_ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_ARCHIVE_BATCH],
            'order_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'status' => ['nullable', Rule::in(Order::DASHBOARD_ARCHIVABLE_STATUSES)],
            'payment_account_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $ids = array_map('intval', $data['order_ids']);
        $owner = $request->user();
        $archived = DB::transaction(function () use ($owner, $data, $ids) {
            $orders = $owner->orders()->where('environment', $data['environment'])
                ->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();

            // A foreign or wrong-mode ID rejects the whole request.
            abort_unless($orders->count() === count($ids), 404);

            $eligible = $orders->filter(fn (Order $order) => $order->canArchiveFromDashboard()
                && (empty($data['status']) || $order->status === $data['status'])
                && (empty($data['payment_account_id']) || $order->payment_account_id === (int) $data['payment_account_id']));
            if ($eligible->isEmpty()) {
                return 0;
            }

            // DB-level criteria also protect against status changes. Do not
            // dispatch a payment event, cancel a payment, alter updated_at or
            // interfere with provider reconciliation/verification leases.
            return DB::table('orders')->where('user_id', $owner->id)
                ->where('environment', $data['environment'])
                ->whereIn('id', $eligible->pluck('id'))
                ->whereNull('dashboard_archived_at')->whereNull('subscription_invoice_id')
                ->whereIn('status', Order::DASHBOARD_ARCHIVABLE_STATUSES)
                ->when(! empty($data['status']), fn ($q) => $q->where('status', $data['status']))
                ->update(['dashboard_archived_at' => now()]);
        }, 3);
        $skipped = count($ids) - $archived;
        $message = $archived.' order(s) moved to deleted history.';
        if ($skipped > 0) {
            $message .= ' '.$skipped.' order(s) skipped because they are no longer eligible.';
        }
        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'archived' => $archived, 'skipped' => $skipped]);
        }

        return redirect()->to(route('orders.index', array_filter([
            'environment' => $data['environment'], 'status' => $data['status'] ?? null,
            'payment_account_id' => $data['payment_account_id'] ?? null,
        ]), absolute: false), 303)->with('status', $message);
    }

    public function create(Request $request)
    {
        $environment = $request->query('environment') === Order::SANDBOX ? Order::SANDBOX : Order::LIVE;
        if ($environment === Order::SANDBOX) {
            app(MerchantEntitlements::class)->assertFeature($request->user(), 'sandbox');
        }
        $accounts = $request->user()->paymentAccounts()->where('is_active', true)->get()
            ->filter(fn ($account) => $account->paymentEnvironment() === $environment);

        // Prefer a unique Standard Checkout test account, or an explicitly
        // marked default among multiple Standard Checkout test accounts.
        $selectedSandboxAccountId = self::preferredSandboxAccount($accounts);

        return view('orders.create', ['accounts' => $accounts, 'environment' => $environment,
            'selectedSandboxAccountId' => $selectedSandboxAccountId]);
    }

    public static function preferredSandboxAccount(\Illuminate\Support\Collection $accounts): ?int
    {
        $standard = $accounts->filter(fn ($account) => $account->provider === 'razorpay_pg'
            && $account->is_active && $account->paymentEnvironment() === Order::SANDBOX);
        if ($standard->count() === 1) {
            return (int) $standard->first()->id;
        }
        $defaults = $standard->filter(fn ($account) => $account->is_default);
        return $defaults->count() === 1 ? (int) $defaults->first()->id : null;
    }

    /**
     * Create a payment link by hand from the dashboard (no API needed).
     */
    public function store(Request $request)
    {
        $sandbox = $request->input('environment') === Order::SANDBOX;
        $simulator = $sandbox && $request->input('payment_account_id') === 'simulator';
        if ($simulator) {
            $request->merge(['payment_account_id' => null]);
        }
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:1', 'max:100000', 'decimal:0,2'],
            'environment' => ['nullable', Rule::in([Order::LIVE, Order::SANDBOX])],
            'payment_account_id' => [$sandbox && ! $simulator ? 'required' : 'nullable', 'integer', 'min:1'],
            'customer_name' => ['nullable', 'string', 'max:100'],
            'customer_mobile' => ['nullable', 'string', 'max:20'],
            'note' => ['nullable', 'string', 'max:50'],
            'redirect_url' => ['nullable', 'url:https', 'max:500'],
        ]);

        $environment = $data['environment'] ?? Order::LIVE;
        if (! array_key_exists('redirect_url', $data)) {
            $data['redirect_url'] = $request->user()->defaultReturnUrl($environment);
        }
        $order = $this->orders->create($request->user(), $data, $environment);

        return redirect()->route('orders.show', $order)
            ->with('status', 'Payment link created. Share it with your customer.');
    }

    public function show(Request $request, Order $order)
    {
        // Admin can view any order (read-only); merchants see only their own.
        $this->authorizeView($request, $order);

        $order->load('paymentAccount');
        $days = $request->user()->isAdmin() ? null : app(MerchantEntitlements::class)->value($request->user(), 'webhook_history_days');
        $since = $days === null ? null : now()->subDays((int) $days);
        $order->setRelation('webhookLogs', app(WebhookHistoryService::class)->getAllLogsForOrder($order, $since));

        return view('orders.show', [
            'order' => $order,
            'readOnly' => ($request->user()->isAdmin() && $order->user_id !== $request->user()->id)
                || $order->environment === Order::SANDBOX,
        ]);
    }

    public function recheck(Request $request, Order $order)
    {
        $this->authorizeOwnerOnly($request, $order);
        $order = $this->orders->check($order);

        return back()->with('status', "Status: {$order->status}");
    }

    /**
     * Manual confirmation after the merchant finds the UTR in their bank/UPI app.
     */
    public function markPaid(Request $request, Order $order)
    {
        $this->authorizeOwnerOnly($request, $order);

        return back()->withErrors(['utr' => 'Merchant-side manual payment confirmation is disabled. Use provider verification or administrator review.']);
    }

    public function approveUtr(Request $request, Order $order)
    {
        $this->authorizeOwnerOnly($request, $order);
        if ($request->has('bank_utr')) {
            $request->merge(['bank_utr' => preg_replace('/\s+/', '', (string) $request->input('bank_utr'))]);
        }
        $data = $request->validate([
            'bank_utr' => ['required', 'string', 'regex:/^\d{12}$/'],
            'received_amount' => ['required', 'numeric', 'min:0.01'],
        ], [
            'bank_utr.regex' => 'The bank-verified UTR must be the 12-digit number from your bank statement.',
        ]);

        $this->orders->approveCustomerUtr($order, $data['bank_utr'], (float) $data['received_amount']);

        return back()->with('status', 'Payment verified from bank statement and marked as paid.');
    }

    public function rejectUtr(Request $request, Order $order)
    {
        $this->authorizeOwnerOnly($request, $order);

        $data = $request->validate(['reason' => ['nullable', 'string', 'max:150']]);

        $order = $this->orders->rejectCustomerUtr($order, $data['reason'] ?? null);

        return back()->with('status', $order->status === Order::PENDING
            ? 'UTR rejected. The customer can check and submit again.'
            : 'UTR rejected. No attempts left, so the order is now expired.');
    }

    // ── Authorization helpers ─────────────────────────────────────────────────

    /**
     * View (read-only) access: merchant owner OR any admin.
     */
    private function authorizeView(Request $request, Order $order): void
    {
        abort_unless(
            $order->user_id === $request->user()->id || $request->user()->isAdmin(),
            404
        );
    }

    /**
     * Write access: merchant owner ONLY. Admins cannot mutate orders.
     */
    private function authorizeOwnerOnly(Request $request, Order $order): void
    {
        abort_unless($order->user_id === $request->user()->id, 404);
    }
}
