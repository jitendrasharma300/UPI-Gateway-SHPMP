@php
    $openOrders = (int) $account->open_orders_count;
    $openBilling = (int) $account->open_manual_invoices_count + (int) $account->open_subscription_orders_count;
    $directBank = $account->isMerchantUpi();
    $blocked = $account->is_active || $account->is_default || $openBilling > 0;
    $confirm = $openOrders > 0
        ? 'Delete this account from new payment selection? Existing payment links may still be paid until expiry. Pending payments and reviews will remain linked to the original account. No history will be deleted.'
        : 'Delete this account from your gateway? The account and its payment, invoice and webhook history will be retained.';
@endphp
<div class="{{ ($bankPage ?? false) ? 'space-y-3' : 'w-full' }}">
    @if ($openBilling > 0)
        <p class="mb-2 text-xs text-amber-800">Resolve unsettled billing invoices or subscription payments before deleting this account.</p>
    @elseif ($account->is_active || $account->is_default)
        <p class="mb-2 text-xs text-slate-600">
            @if ($account->is_active && $account->is_default)
                Disable the account and remove its default designation to enable Delete.
            @elseif ($account->is_active)
                Disable the account to enable Delete.
            @else
                Remove its default designation to enable Delete.
            @endif
        </p>
        @if ($bankPage ?? false)
            <a class="text-xs text-brand-600 underline" href="{{ route('accounts.index', absolute: false) }}">Manage enabled and default settings</a>
        @endif
    @elseif ($openOrders > 0)
        <p class="mb-2 text-xs text-amber-800">{{ $openOrders }} pending payment(s) or UTR review(s) will stay linked to this account. Existing links may still receive funds until their normal expiry.</p>
        <a class="text-xs text-brand-600 underline" href="{{ route('orders.index', ['payment_account_id' => $account->id, 'environment' => $account->paymentEnvironment() === 'sandbox' ? 'sandbox' : 'live'], absolute: false) }}">View existing orders</a>
    @else
        <p class="mb-2 text-xs text-slate-500">Deleting removes the account from new payments and keeps its history.</p>
    @endif
    <form method="POST" action="{{ route('accounts.destroy', $account, absolute: false) }}" class="flex flex-wrap items-center gap-2 {{ ($bankPage ?? false) ? '' : 'justify-end' }}">
        @csrf @method('DELETE')
        <button type="submit" class="btn btn-secondary btn-sm text-red-600 hover:bg-red-50 hover:text-red-700"
            @if ($blocked) disabled title="Disable the account, remove default and resolve billing payments first" @else data-confirm="{{ $confirm }}" @endif>
            <x-icon name="trash" class="w-4 h-4" /> Delete account
        </button>
        @if ($directBank)
            <button type="submit" name="recreate" value="1" class="btn btn-secondary btn-sm text-red-600 hover:bg-red-50 hover:text-red-700"
                @if ($blocked) disabled title="Disable the account, remove default and resolve billing payments first" @else data-confirm="{{ $confirm }} After removal, open the form to create a replacement account." @endif>
                Delete &amp; recreate
            </button>
        @endif
    </form>
</div>
