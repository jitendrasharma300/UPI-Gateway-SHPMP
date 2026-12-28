<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class RazorpayWebhookEvent extends Model
{
    protected $fillable = [
        'payment_account_id', 'environment', 'event_id', 'event_id_hash', 'body_hash',
        'event_type', 'provider_order_id', 'provider_qr_id', 'provider_payment_id', 'amount_minor', 'currency',
        'status', 'available_at', 'dispatch_after',
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'attempts' => 'integer',
            'available_at' => 'datetime',
            'dispatch_after' => 'datetime',
            'processing_until' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }

    public function scopeReadyForDispatch(Builder $query): Builder
    {
        return $query->where('status', 'pending')
            ->where('available_at', '<=', now())
            ->where('dispatch_after', '<=', now())
            ->where(fn ($query) => $query->whereNull('processing_until')
                ->orWhere('processing_until', '<=', now()));
    }
}
