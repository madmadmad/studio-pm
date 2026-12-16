<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    protected $fillable = ['invoice_id', 'method', 'amount', 'surcharge_amount', 'late_fee', 'stripe_fee', 'stripe_payment_intent_id', 'paid_at', 'receipt_sent_at', 'receipt_recipients', 'receipt_error'];

    protected $casts = [
        'paid_at' => 'datetime',
        'receipt_sent_at' => 'datetime',
        'receipt_recipients' => 'array',
    ];

    // Payments Stripe took (they carry its payment intent) land in Stripe
    // Clearing until a payout. Everything else went straight to the bank:
    // ACH and checks recorded by hand, and card payments imported from
    // Bonsai, whose payouts we don't have.
    public function viaStripe(): bool
    {
        return $this->stripe_payment_intent_id !== null;
    }

    // Everything the client paid: what went toward the invoice, any card
    // surcharge, and any late fee on top.
    public function received(): float
    {
        return round((float) $this->amount + (float) $this->surcharge_amount + (float) $this->late_fee, 2);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
