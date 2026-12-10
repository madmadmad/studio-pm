<?php

namespace App\Notifications;

use App\Models\Payment;
use App\Models\StudioProfile;
use App\Services\EmailTemplates;
use App\Services\InvoicePdfRenderer;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

// The client's receipt for a payment on their invoice (SendPaymentReceiptJob
// sends it), worded from Settings' "Payment receipt" email, with the invoice
// PDF -- which now shows the payment -- attached.
class PaymentReceipt extends Notification
{
    use Queueable;

    public function __construct(public Payment $payment) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $invoice = $this->payment->invoice;
        $balance = $invoice->remainingBalance();

        $mail = EmailTemplates::mail('payment_receipt', [
            'first_name' => EmailTemplates::firstName($invoice->billingContact()?->name),
            'amount' => '$'.number_format((float) $this->payment->amount + (float) $this->payment->surcharge_amount, 2),
            'paid_on' => $this->payment->paid_at->format('F j, Y'),
            'method' => self::methodName($this->payment->method),
            'invoice_number' => $invoice->invoice_number,
            'balance' => $balance < 0.005
                ? 'This invoice is now paid in full.'
                : 'The remaining balance is $'.number_format($balance, 2).', due '.$invoice->formattedDueOn().'.',
        ], url('/i/'.$invoice->public_token));

        $replyTo = config('invoicing.billing_reply_to') ?: StudioProfile::current()->email;
        if ($replyTo) {
            $mail->replyTo($replyTo);
        }

        $firmSlug = Str::studly(preg_replace('/[^A-Za-z0-9 ]/', '', StudioProfile::current()->name ?? '') ?: '') ?: 'Invoice';
        $pdf = InvoicePdfRenderer::render($invoice);

        return $mail->attachData($pdf->output(), "Invoice-{$invoice->invoice_number}-{$firmSlug}.pdf", ['mime' => 'application/pdf']);
    }

    // For :method -- "check", "card", "ACH", or "payment" when it's other.
    public static function methodName(?string $method): string
    {
        return match ($method) {
            'check' => 'check',
            'card' => 'card',
            'ach' => 'ACH',
            default => 'payment',
        };
    }
}
