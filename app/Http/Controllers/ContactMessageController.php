<?php

namespace App\Http\Controllers;

use App\Models\ContactMessage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ContactMessageController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'email', 'max:254'],
            'subject' => ['required', 'string', 'max:160'],
            'message' => ['required', 'string', 'max:4000'],
        ]);

        ContactMessage::create($data);

        return to_route('contact')->with('contact_sent', true);
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', ...($request->filled('from') ? ['after_or_equal:from'] : [])],
            'status' => ['nullable', 'in:pending,done,cancelled'],
        ]);
    }

    private function inbox(array $filters)
    {
        $query = ContactMessage::query();
        if ($filters['from'] ?? null) {
            $query->where('created_at', '>=', $filters['from'].' 00:00:00');
        }
        if ($filters['to'] ?? null) {
            $query->where('created_at', '<', \Carbon\CarbonImmutable::parse($filters['to'])->addDay()->startOfDay());
        }
        if ($filters['status'] ?? null) {
            $query->where('reply_status', $filters['status']);
        }
        return $query;
    }

    public function index(Request $request): View
    {
        $filters = $this->filters($request);
        $query = $this->inbox($filters);
        $latest = (clone $query)->max('id');
        return view('admin.contact-messages', [
            'filters' => $filters,
            'latest' => $latest,
            'messages' => $query->orderByDesc('id')->paginate(20)->appends($filters),
        ]);
    }

    public function bulk(Request $request): RedirectResponse
    {
        $filters = $this->filters($request);
        $data = $request->validate([
            'operation' => ['required', 'in:cancel,delete'],
            'ids' => ['required', 'array', 'min:1', 'max:20'],
            'ids.*' => ['integer', 'distinct', 'min:1'],
            'all_matches' => ['sometimes', 'accepted'],
            'latest' => ['required', 'integer', 'min:1'],
            'total' => ['required', 'integer', 'min:1'],
            'confirmed' => ['required', 'accepted'],
        ]);
        $query = $this->inbox($filters)->where('id', '<=', $data['latest']);
        if (! $request->boolean('all_matches')) {
            $query->whereKey($data['ids']);
        }
        $expected = $request->boolean('all_matches') ? (int) $data['total'] : count($data['ids']);
        return \Illuminate\Support\Facades\DB::transaction(function () use ($query, $expected, $filters, $data) {
            $rows = $query->lockForUpdate()->pluck('id');
            $redirect = to_route('admin.contact-messages', $filters);
            if ($rows->count() !== $expected) {
                return $redirect->withErrors(['selection' => 'The list changed. Review your selection and try again.']);
            }
            $targets = ContactMessage::whereIntegerInRaw('id', $rows->all());
            if ($data['operation'] === 'delete') {
                $count = $targets->delete();
                return $redirect->with('status', "Enquiries deleted: $count.");
            }
            $count = $targets->where('reply_status', 'pending')->update(['reply_status' => 'cancelled']);
            return $redirect->with('status', "Enquiries cancelled: $count. Only pending enquiries were changed.");
        });
    }

    public function reply(Request $request, ContactMessage $contact): RedirectResponse
    {
        $id = $contact->getKey();
        $failure = function (string $message) use ($request, $id) {
            return back()->withErrors(['reply' => $message])->with('reply_id', $id)
                ->withInput($request->only('cc', 'body'));
        };

        if ($request->input('action') === 'cancel') {
            $changed = ContactMessage::whereKey($id)->where('reply_status', 'pending')
                ->update(['reply_status' => 'cancelled']);
            return back()->with('status', $changed ? 'Enquiry cancelled. No email sent.' : 'Enquiry already updated. No email sent.');
        }

        $validator = validator($request->all(), [
            'action' => ['required', 'in:send'],
            'cc' => ['nullable', 'string', 'email', 'max:254'],
            'body' => ['required', 'string', 'max:10000'],
        ], ['body.required' => 'Enter your reply before sending.']);
        if ($validator->fails()) {
            return $failure($validator->errors()->first());
        }
        $data = $validator->validated();
        $cc = $data['cc'] ?? null;
        if ($cc && strcasecmp($cc, $contact->email) === 0) {
            return $failure('CC must be different from the recipient.');
        }

        $mailer = config('mail.default');
        $transport = config("mail.mailers.$mailer.transport");
        // The bundled failover chain includes a log-only fallback.
        if (! $transport || in_array($transport, ['log', 'array', 'failover', 'roundrobin'], true)) {
            return $failure('Select a delivery mailer such as SMTP and check the configured sender before replying.');
        }

        $accepted = false;
        try {
            return \Illuminate\Support\Facades\DB::transaction(function () use ($id, $cc, $data, $failure, &$accepted) {
                $entry = ContactMessage::whereKey($id)->lockForUpdate()->firstOrFail();
                if ($entry->reply_status === 'done') {
                    return back()->with('status', 'Already replied. No duplicate email sent.');
                }
                $subject = 'Re: '.preg_replace('/[\x00-\x1F\x7F]+/', ' ', $entry->subject);
                $sent = \Illuminate\Support\Facades\Mail::raw($data['body'], function ($mail) use ($entry, $cc, $subject) {
                    $mail->to($entry->email)->subject($subject);
                    if ($cc) {
                        $mail->cc($cc);
                    }
                });
                if (! $sent) {
                    return $failure('The mailer did not accept the reply. Check the mail configuration.');
                }
                $accepted = true;
                $entry->reply_status = 'done';
                $entry->replied_at = now();
                if (! $entry->save()) {
                    throw new \RuntimeException('Reply status could not be saved.');
                }
                return back()->with('status', 'Reply sent to '.$entry->email.'.');
            });
        } catch (\Throwable $exception) {
            report($exception);
            return $failure($accepted
                ? 'Mail accepted, but status could not be confirmed. Check sent mail before retrying.'
                : 'Sending could not be confirmed. Check the mail settings and delivery log before retrying.');
        }
    }
}
