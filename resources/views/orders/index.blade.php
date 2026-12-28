@extends('layouts.app')
@if ($merchantPreview)
    @section('back', route('admin.merchants.dashboard', ['merchant' => $merchantPreview, 'environment' => $environment], absolute: false))
    @section('title', $merchantPreview->displayName())
    @section('subtitle', 'Merchant orders · Read-only preview')
@else
    @section('title', 'Orders')
    @section('subtitle', $environment === 'sandbox' ? 'Provider Sandbox and simulated TEST payments, isolated from Live transactions.' : 'Every Live payment request created from the API or dashboard.')
    @section('actions')
        <a href="{{ route('orders.create', ['environment' => $environment], absolute: false) }}" class="btn btn-primary"><x-icon name="plus" class="w-4 h-4" /> Payment link</a>
    @endsection
@endif

@section('content')
@php
    $params = array_filter([
        'environment' => $environment,
        'payment_account_id' => $accountId,
        'history' => $history ? 'deleted' : null,
        'status' => $currentStatus,
        'q' => $search,
    ], fn ($value) => $value !== null && $value !== '');
    $queryLink = fn ($changes = []) => '?'.http_build_query(array_filter(array_replace($params, $changes), fn ($value) => $value !== null && $value !== ''));
    $tabs = ['' => ['All', $counts->sum()], 'review' => ['Needs review', $counts['review'] ?? 0], 'paid' => ['Paid', $counts['paid'] ?? 0], 'pending' => ['Pending', $counts['pending'] ?? 0], 'failed' => ['Failed', $counts['failed'] ?? 0], 'expired' => ['Expired', $counts['expired'] ?? 0]];
@endphp
<div data-orders-page>
    <form method="GET" data-order-search class="flex flex-wrap items-center gap-2 mb-4" role="search">
        @foreach ($params as $name => $value)
            @if ($name !== 'q')<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endif
        @endforeach
        <div class="relative flex-1 min-w-0">
            <x-icon name="search" class="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
            <input name="q" value="{{ $search }}" maxlength="120" placeholder="Search order ID, reference, UTR or customer" aria-label="Search orders" class="input pl-9" autocomplete="off">
        </div>
        <button type="submit" class="btn btn-secondary">Search</button>
        <button type="button" data-order-clear-search class="btn btn-ghost" @if ($search === '') hidden @endif>Clear</button>
    </form>
    <div data-order-feedback role="status" aria-live="polite" hidden></div>
    <div data-order-results>
        @if ($accountId)
            <div class="mb-4 flex flex-wrap items-center gap-3 rounded-lg bg-slate-50 p-3 text-sm text-slate-700 ring-1 ring-slate-200">
                Showing orders for payment account ID {{ $accountId }}
                <a data-order-nav class="text-brand-600 underline" href="{{ $queryLink(['payment_account_id' => null]) }}">Show all accounts</a>
            </div>
        @endif
        <div class="flex flex-wrap items-center gap-3 mb-4">
            <div class="inline-flex rounded-lg bg-slate-100 p-1 text-sm font-medium">
                <a data-order-nav href="{{ $queryLink(['environment' => 'live']) }}" class="rounded-md px-4 py-2 {{ $environment === 'live' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500' }}">Live</a>
                <a data-order-nav href="{{ $queryLink(['environment' => 'sandbox']) }}" class="rounded-md px-4 py-2 {{ $environment === 'sandbox' ? 'bg-amber-400 text-amber-950 shadow-sm' : 'text-slate-500' }}">Sandbox · TEST</a>
            </div>
            @unless ($merchantPreview)
                <div class="inline-flex rounded-lg bg-slate-100 p-1 text-sm font-medium">
                    <a data-order-nav href="{{ $queryLink(['history' => null]) }}" class="rounded-md px-4 py-2 {{ ! $history ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500' }}">Current orders</a>
                    <a data-order-nav href="{{ $queryLink(['history' => 'deleted']) }}" class="rounded-md px-4 py-2 {{ $history ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500' }}">Deleted history</a>
                </div>
            @endunless
        </div>
        @if ($environment === 'sandbox')
            <div class="mb-4 rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-800 ring-1 ring-amber-200">Sandbox orders never affect Live balances, limits, or provider accounts.</div>
        @endif
        @if ($history)
            <p class="mb-4 text-sm text-slate-600">Deleted dashboard orders remain available here. Payment records and verification are unchanged; orders that become paid or need review also return to Current orders.</p>
        @endif
        <div class="card overflow-hidden">
            <div class="flex flex-col gap-3 px-5 py-3 border-b border-slate-100">
                <nav class="flex gap-1 overflow-x-auto -mx-1" aria-label="Filter by order status">
                    @foreach ($tabs as $value => [$label, $count])
                        <a data-order-nav href="{{ $queryLink(['status' => $value ?: null]) }}" @class([
                            'inline-flex items-center gap-2 whitespace-nowrap rounded-lg px-3 py-1.5 text-sm font-medium transition',
                            'bg-slate-900 text-white' => $currentStatus === $value,
                            'text-slate-600 hover:bg-slate-50 hover:text-slate-900' => $currentStatus !== $value,
                        ])>
                            {{ $label }}
                            <span @class(['rounded-full px-1.5 text-xs tabular-nums', 'bg-white/20' => $currentStatus === $value, 'bg-slate-100 text-slate-500' => $currentStatus !== $value])>{{ $count }}</span>
                        </a>
                    @endforeach
                </nav>
                @if ($canSelect && $orders->isNotEmpty())
                    <form id="order-archive-form" data-order-archive method="POST" action="{{ route('orders.archive-selected', absolute: false) }}" class="flex flex-wrap items-center gap-2 justify-between">
                        @csrf
                        <input type="hidden" name="environment" value="{{ $environment }}">
                        @if (in_array($currentStatus, \App\Models\Order::DASHBOARD_ARCHIVABLE_STATUSES, true))<input type="hidden" name="status" value="{{ $currentStatus }}">@endif
                        @if ($accountId)<input type="hidden" name="payment_account_id" value="{{ $accountId }}">@endif
                        <div class="flex items-center flex-wrap gap-2">
                            <span data-order-selected-count class="text-sm text-slate-600" aria-live="polite">0 selected</span>
                            @if ($eligibleIds->isNotEmpty())
                                <button type="button" data-order-select-all data-order-eligible-ids="{{ $eligibleIds->implode(',') }}" class="btn btn-ghost btn-sm">Select all {{ number_format($eligibleIds->count()) }} matching</button>
                            @elseif ($eligibleCount > $maxArchiveBatch)
                                <span class="text-xs text-slate-500">Filter to {{ $maxArchiveBatch }} eligible orders or fewer to select all matching.</span>
                            @endif
                            <button type="button" data-order-deselect class="btn btn-ghost btn-sm" disabled>Clear selection</button>
                        </div>
                        <button type="submit" data-order-delete class="btn btn-secondary btn-sm text-red-600" disabled><x-icon name="trash" class="w-4 h-4" /> Delete selected</button>
                    </form>
                    <p class="text-xs text-slate-500">Pending, failed and expired orders can be removed from this list. Paid, review and subscription billing orders are protected. This does not cancel a payment link.</p>
                @endif
            </div>
            @include('orders._table')
            @if ($orders->hasPages())
                <div data-order-pagination class="px-5 py-3 border-t border-slate-100">{{ $orders->links() }}</div>
            @endif
        </div>
    </div>
</div>
@endsection
