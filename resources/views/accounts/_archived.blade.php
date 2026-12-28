@if ($archivedAccounts->total() > 0)
    <section class="card mt-6 overflow-hidden" id="account-history">
        <div class="p-5 border-b border-slate-100">
            <h2 class="font-semibold text-slate-900">Deleted accounts · History</h2>
            <p class="mt-1 text-sm text-slate-500">These accounts cannot be selected for new orders. Their payment and verification records remain available.</p>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-100 text-sm">
                <thead class="bg-slate-50 text-left">
                    <tr>
                        <th class="th">Account</th>
                        <th class="th">Deleted on</th>
                        <th class="th text-right">Orders</th>
                        <th class="th text-right">Invoices</th>
                        <th class="th text-right">Incoming events</th>
                        <th class="th">History</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($archivedAccounts as $archived)
                        <tr>
                            <td class="td">
                                <div class="font-medium text-slate-900">{{ $archived->label }} <span class="text-xs text-slate-500 font-mono">#{{ $archived->id }}</span></div>
                                <div class="mt-1 text-xs text-slate-500">{{ $archived->providerLabel() }} @if ($archived->isHosted()) · {{ $archived->environment() === 'production' ? 'Live' : 'Sandbox' }}@endif</div>
                            </td>
                            <td class="td text-slate-600 whitespace-nowrap">{{ $archived->archived_at?->format('d M Y, h:i A') }}</td>
                            <td class="td text-right tabular-nums">
                                {{ number_format($archived->orders_count) }}
                                @if ($archived->open_orders_count)<div class="text-xs text-amber-800">{{ $archived->open_orders_count }} open</div>@endif
                            </td>
                            <td class="td text-right tabular-nums">{{ number_format($archived->manual_invoices_count) }}</td>
                            <td class="td text-right tabular-nums">{{ number_format($archived->razorpay_webhook_events_count) }}</td>
                            <td class="td"><a class="btn btn-secondary btn-sm whitespace-nowrap" href="{{ route('orders.index', ['payment_account_id' => $archived->id, 'environment' => $archived->environment() === 'sandbox' ? 'sandbox' : 'live'], absolute: false) }}">View orders</a><a class="block mt-1 text-xs text-brand-600 underline" href="{{ route('orders.index', ['payment_account_id' => $archived->id, 'environment' => $archived->environment() === 'sandbox' ? 'sandbox' : 'live', 'history' => 'deleted'], absolute: false) }}">Deleted orders</a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if ($archivedAccounts->hasPages())
            <div class="p-4 border-t border-slate-100">{{ $archivedAccounts->links() }}</div>
        @endif
    </section>
@endif
