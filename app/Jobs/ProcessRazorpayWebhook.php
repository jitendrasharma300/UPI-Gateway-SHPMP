<?php

namespace App\Jobs;

use App\Services\RazorpayWebhookInbox;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class ProcessRazorpayWebhook implements ShouldQueue
{
    use Queueable;

    // The durable inbox owns retries, not duplicate queue job releases.
    // Provider verifier HTTP requests are bounded to 15 seconds each.
    public int $tries = 1;
    public int $timeout = 60;

    public function __construct(public int $inboxId) {}

    public function handle(RazorpayWebhookInbox $inbox): void
    {
        $inbox->process($this->inboxId);
    }
}
