@extends('layouts.app')
@section('title', 'Contact messages')
@section('subtitle', 'Enquiries from the Contact Us form, newest first.')
@push('head')
<style>
.card.enquiries {overflow:auto;max-height:72vh;color:#18243b;font-size:14px}
.enquiries table {width:100%;min-width:895px;border-collapse:separate;border-spacing:0;table-layout:fixed}
.enquiries th,.enquiries td {text-align:left;vertical-align:top;padding:16px 12px;overflow-wrap:anywhere;white-space:normal;border-bottom:1px solid #e3e9f2}
.enquiries th {position:sticky;top:0;z-index:2;background:#edf2fa;color:#384966;font-size:13px}
.enquiries tr>:last-child {text-align:right;padding-right:18px}
.enquiries tr>:first-child {padding-left:18px}
.enquiries .msg summary {color:#354bb8;cursor:pointer;text-decoration:underline;margin-top:6px}
.enquiries .msg p {white-space:pre-wrap;margin-top:10px;line-height:1.55}
.enquiries .state {display:inline-block;padding:4px 9px;border-radius:18px;font-size:12px;font-weight:600;background:#fff2cc;color:#854600}
.enquiries .done {color:#14643b;background:#dcfce7}
.enquiries .cancelled {color:#952b34;background:#ffe6e7}
.enquiries .replybox {background:#f7f9fd;padding:20px}
.replybox form {max-width:740px;margin:auto}
.replybox label {display:block;font-weight:600;margin:10px 0 5px}
.replybox textarea {min-height:140px;resize:vertical}
.replybox .buttons {display:flex;gap:10px;justify-content:flex-end;margin-top:14px}
.enquiries [hidden] {display:none!important}
.inbox-tools {display:flex;flex-wrap:wrap;align-items:end;gap:12px;padding:16px;margin-bottom:14px}
.inbox-tools label {font-size:13px;font-weight:600}
.inbox-tools .input {display:block;margin-top:5px;min-width:148px}
.inbox-tools input[type=checkbox],.enquiries input[type=checkbox] {width:16px;height:16px;accent-color:#384bc4;vertical-align:middle;cursor:pointer}
.inbox-tools button:disabled {opacity:.45;cursor:not-allowed}
#bulk-actions {align-items:center}
#bulk-count {margin-right:auto;font-size:14px}
</style>
@endpush
@section('content')
<form class="card inbox-tools" method="GET" action="{{ route('admin.contact-messages', absolute: false) }}">
    <label>From date<input type="date" class="input" name="from" value="{{ $filters['from'] ?? '' }}"></label>
    <label>To date<input type="date" class="input" name="to" value="{{ $filters['to'] ?? '' }}"></label>
    <label>Status<select class="input" name="status">
        <option value="">All statuses</option>
        @foreach (['pending','done','cancelled'] as $status)
            <option value="{{ $status }}" @selected(($filters['status'] ?? '') === $status)>{{ ucfirst($status) }}</option>
        @endforeach
    </select></label>
    <button class="btn btn-primary">Apply filters</button>
    <a class="btn btn-secondary" href="{{ route('admin.contact-messages', absolute: false) }}">Reset</a>
</form>
@if ($messages->count())
<form id="bulk-actions" class="card inbox-tools" method="POST" action="{{ route('admin.contact-messages.bulk', absolute: false) }}">
    @csrf
    @foreach ($filters as $key => $value)
        <input type="hidden" name="{{ $key }}" value="{{ $value }}">
    @endforeach
    <input type="hidden" name="total" value="{{ $messages->total() }}">
    <input type="hidden" name="latest" value="{{ $latest }}">
    <input type="hidden" name="confirmed" value="0">
    <strong id="bulk-count" aria-live="polite">0 selected of {{ $messages->total() }}</strong>
    @if ($messages->hasPages())
        <label><input id="all-matches" type="checkbox" name="all_matches" value="1"> Select all {{ $messages->total() }} matching enquiries</label>
    @endif
    <button class="btn btn-secondary" type="submit" name="operation" value="cancel" disabled>Cancel selected</button>
    <button class="btn btn-secondary" type="submit" name="operation" value="delete" style="color:#b91c1c" disabled>Delete selected</button>
</form>
@endif
<div class="card enquiries">
@if ($messages->count())
<table aria-label="Contact enquiries">
    <thead><tr>
        <th scope="col" style="width:5%"><input id="select-page" type="checkbox" aria-label="Select all enquiries on this page" title="Select this page"></th>
        <th scope="col" style="width:15%">Name</th>
        <th scope="col" style="width:21%">Email</th>
        <th scope="col" style="width:19%">Enquiry</th>
        <th scope="col" style="width:17%">Date</th>
        <th scope="col" style="width:12%">Status</th>
        <th scope="col" style="width:11%">Action</th>
    </tr></thead>
    @foreach ($messages as $entry)
        @php
            $id = $entry->id;
            $open = (int) session('reply_id') === $id;
            $done = $entry->reply_status === 'done';
        @endphp
        <tbody>
        <tr>
            <td><input type="checkbox" form="bulk-actions" name="ids[]" value="{{ $id }}" data-enquiry aria-label="Select enquiry {{ $id }} from {{ $entry->name }}"></td>
            <td><strong>{{ $entry->name }}</strong></td>
            <td>{{ $entry->email }}</td>
            <td>
                <strong>{{ $entry->subject }}</strong>
                <details class="msg"><summary>Message</summary><p>{{ $entry->message }}</p></details>
            </td>
            <td><time datetime="{{ $entry->created_at->toIso8601String() }}">{{ $entry->created_at->format('d M Y') }}<br>{{ $entry->created_at->format('H:i T') }}</time></td>
            <td><span class="state {{ $entry->reply_status }}">{{ ucfirst($entry->reply_status) }}</span></td>
            <td><button type="button" class="btn btn-secondary" data-reply aria-controls="reply-{{ $id }}" aria-expanded="{{ $open ? 'true' : 'false' }}" @disabled($done)>Reply</button></td>
        </tr>
        @unless ($done)
        <tr id="reply-{{ $id }}" @if (! $open) hidden @endif>
            <td colspan="7" class="replybox" style="text-align:left">
                <form method="POST" action="{{ route('admin.contact-messages.reply', ['contact' => $id], false) }}">
                    @csrf
                    <div class="flex justify-between items-center">
                        <strong>Re: {{ $entry->subject }}</strong>
                        <button type="button" class="btn btn-secondary" data-close>Close</button>
                    </div>
                    <label for="to-{{ $id }}">To</label>
                    <input class="input" id="to-{{ $id }}" value="{{ $entry->email }}" readonly>
                    <label for="cc-{{ $id }}">CC (optional)</label>
                    <input class="input" type="email" id="cc-{{ $id }}" name="cc" maxlength="254" value="{{ $open && is_string(old('cc')) ? old('cc') : '' }}" placeholder="name@example.com">
                    <label for="body-{{ $id }}">Reply message</label>
                    <textarea class="input" rows="6" id="body-{{ $id }}" name="body" required maxlength="10000" placeholder="Write your reply…">{{ $open && is_string(old('body')) ? old('body') : '' }}</textarea>
                    @if ($open)<p role="alert" class="text-red-600">{{ $errors->first('reply') }}</p>@endif
                    <div class="buttons">
                        <button class="btn btn-primary" type="submit" name="action" value="send">Send</button>
                        <button class="btn btn-secondary" type="submit" name="action" value="cancel" formnovalidate data-confirm="Mark this enquiry Cancelled and discard the reply? No email will be sent.">Cancel</button>
                    </div>
                </form>
            </td>
        </tr>
        @endunless
        </tbody>
    @endforeach
</table>
@else
    <x-empty icon="envelope" title="No enquiries found" text="Try changing the dates or resetting the filters." />
@endif
</div>
@if ($messages->hasPages())
    <div class="px-5 py-3">{{ $messages->links() }}</div>
@endif
@endsection
@push('scripts')
<script nonce="{{ $csp_nonce ?? '' }}">
const bulk = document.getElementById('bulk-actions');
if (bulk) {
    const page = document.getElementById('select-page');
    const all = document.getElementById('all-matches');
    const boxes = Array.from(document.querySelectorAll('[data-enquiry]'));
    const total = Number(bulk.elements.namedItem('total').value);
    function updateSelection() {
        const checked = boxes.filter(box => box.checked).length;
        page.checked = checked === boxes.length;
        page.indeterminate = checked > 0 && !page.checked;
        if (all && !page.checked) all.checked = false;
        const count = all?.checked ? total : checked;
        document.getElementById('bulk-count').textContent = count + ' selected of ' + total;
        bulk.querySelectorAll('button').forEach(b => b.disabled = !count);
        return count;
    }
    function select(checked) {
        boxes.forEach(box => box.checked = checked);
        updateSelection();
    }
    page.addEventListener('change', () => select(page.checked));
    all?.addEventListener('change', () => select(all.checked));
    boxes.forEach(box => box.addEventListener('change', updateSelection));
    bulk.addEventListener('submit', event => {
        const count = updateSelection();
        const prompt = event.submitter?.value === 'delete'
            ? 'Permanently delete ' + count + ' selected enquiries? This cannot be undone.'
            : 'Cancel pending enquiries among the ' + count + ' selected? No email will be sent.';
        if (!count || !event.submitter || !window.confirm(prompt)) {
            event.preventDefault();
            return;
        }
        bulk.elements.namedItem('confirmed').value = '1';
    });
    updateSelection();
}
document.querySelectorAll('.enquiries [data-reply]:not(:disabled)').forEach(button => {
    const row = document.getElementById(button.getAttribute('aria-controls'));
    const toggle = () => {
        row.hidden = !row.hidden;
        button.setAttribute('aria-expanded', String(!row.hidden));
        if (row.hidden) button.focus();
        else row.querySelector('textarea').focus();
    };
    button.addEventListener('click', toggle);
    row.querySelector('[data-close]').addEventListener('click', toggle);
});
</script>
@endpush
