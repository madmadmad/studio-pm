<?php

namespace App\Jobs;

use App\Models\Payment;
use App\Notifications\PaymentReceipt;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Throwable;

// Emails the client a receipt for one payment -- recorded by hand (when the
// team leaves "Send the client a receipt" on) or paid through Stripe. Goes
// to the invoice's recipients as they stand now, and notes on the payment
// when and to whom, or why it couldn't, for the invoice's Payments list.
class SendPaymentReceiptJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public int $paymentId) {}

    public function handle(): void
    {
        $payment = Payment::with('invoice.company.contacts', 'invoice.contact', 'invoice.items', 'invoice.payments')->find($this->paymentId);

        // Undone before it went, or already sent.
        if (! $payment || ! $payment->invoice || $payment->receipt_sent_at) {
            return;
        }

        $to = $payment->invoice->recipientEmails();

        if ($to === []) {
            $payment->update(['receipt_error' => 'The invoice has no contact with an email address.']);

            return;
        }

        try {
            Notification::route('mail', $to)->notify(new PaymentReceipt($payment));

            $payment->update(['receipt_sent_at' => now(), 'receipt_recipients' => $to, 'receipt_error' => null]);
        } catch (Throwable $e) {
            Log::warning('Failed to send payment receipt', ['payment_id' => $payment->id, 'error' => $e->getMessage()]);

            $payment->update(['receipt_error' => Str::limit($e->getMessage(), 250)]);
        }
    }
}
