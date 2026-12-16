<?php

namespace Tests\Feature;

use App\Listeners\MarkInvoicePaidFromStripeWebhook;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\StudioProfile;
use App\Models\User;
use App\Notifications\PaymentReceipt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Laravel\Cashier\Events\WebhookReceived;
use Tests\TestCase;

// The client's receipt when a payment comes in (feature request, Dec 10
// 2026): on by default for one recorded by hand, always for Stripe, worded
// from Settings, and noted on the payment.
class PaymentReceiptTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();

        $this->manager = User::factory()->create();
        $company = Company::create(['name' => 'Alder & Finch Design']);
        $company->contacts()->create(['name' => 'Avery Finch', 'email' => 'ap@alderfinch.co', 'is_billing' => true]);
        $this->invoice = $company->invoices()->create([
            'status' => 'sent', 'issued_on' => '2026-12-01', 'due_on' => '2026-12-31',
        ]);
        $this->invoice->items()->create(['description' => 'Design', 'amount' => 1000]);
    }

    private function pay(array $fields = [])
    {
        return $this->actingAs($this->manager)->postJson("/api/invoices/{$this->invoice->id}/mark-paid", ['method' => 'check', ...$fields]);
    }

    public function test_a_payment_recorded_by_hand_sends_a_receipt_by_default(): void
    {
        Notification::fake();

        $this->pay(['amount' => '400', 'paid_on' => '2026-12-09'])->assertOk();

        Notification::assertSentOnDemand(PaymentReceipt::class, function (PaymentReceipt $receipt, array $channels, AnonymousNotifiable $notifiable) {
            $mail = $receipt->toMail($notifiable);

            return $notifiable->routes['mail'] === ['ap@alderfinch.co']
                && $mail->subject === "Payment received for invoice #{$this->invoice->invoice_number}"
                && in_array('Thank you! We received your payment of $400.00 on December 9, 2026 for invoice #'.$this->invoice->invoice_number.'.', $mail->introLines, true)
                && in_array('The remaining balance is $600.00, due Dec 31, 2026.', $mail->outroLines, true)
                && count($mail->rawAttachments) === 1;
        });

        $payment = $this->invoice->payments()->sole();
        $this->assertNotNull($payment->receipt_sent_at);
        $this->assertSame(['ap@alderfinch.co'], $payment->receipt_recipients);
    }

    public function test_the_receipt_is_for_everything_they_paid_late_fee_included(): void
    {
        Notification::fake();

        $this->pay(['late_fee' => '15', 'paid_on' => '2026-12-09'])->assertOk();

        Notification::assertSentOnDemand(PaymentReceipt::class, fn (PaymentReceipt $receipt, array $channels, AnonymousNotifiable $notifiable) => str_contains(
            implode(' ', $receipt->toMail($notifiable)->introLines), 'your payment of $1,015.00 on December 9, 2026'
        ));
    }

    public function test_the_team_can_choose_not_to_send_one(): void
    {
        Notification::fake();

        $this->pay(['send_receipt' => false])->assertOk();

        Notification::assertNothingSent();
        $this->assertNull($this->invoice->payments()->sole()->receipt_sent_at);
    }

    public function test_paid_in_full_says_so_and_uses_the_wording_from_settings(): void
    {
        Notification::fake();
        StudioProfile::current()->update(['email_templates' => ['payment_receipt' => ['subject' => 'Got it — thanks, :first_name']]]);

        $this->pay()->assertOk()->assertJsonPath('status', 'paid');

        Notification::assertSentOnDemand(PaymentReceipt::class, function (PaymentReceipt $receipt, array $channels, AnonymousNotifiable $notifiable) {
            $mail = $receipt->toMail($notifiable);

            return $mail->subject === 'Got it — thanks, Avery'
                && in_array('This invoice is now paid in full.', $mail->outroLines, true);
        });
    }

    public function test_an_invoice_collected_in_bonsai_sends_none_unless_asked(): void
    {
        Notification::fake();
        $this->invoice->update(['collecting_in_bonsai' => true]);

        $this->pay(['amount' => '400'])->assertOk();
        Notification::assertNothingSent();

        $this->pay(['amount' => '100', 'send_receipt' => true])->assertOk();
        Notification::assertSentOnDemandTimes(PaymentReceipt::class, 1);
    }

    public function test_a_stripe_payment_always_sends_one(): void
    {
        Notification::fake();
        $this->invoice->update(['stripe_checkout_session_id' => 'cs_test_receipt']);

        (new MarkInvoicePaidFromStripeWebhook)->handle(new WebhookReceived([
            'type' => 'checkout.session.completed',
            'data' => ['object' => [
                'id' => 'cs_test_receipt', 'payment_status' => 'paid', 'payment_intent' => 'pi_test_receipt',
                'metadata' => ['method' => 'card', 'base_amount' => '1000.00', 'surcharge_amount' => '30.00'],
            ]],
        ]));

        Notification::assertSentOnDemand(PaymentReceipt::class, function (PaymentReceipt $receipt, array $channels, AnonymousNotifiable $notifiable) {
            return in_array('Thank you! We received your payment of $1,030.00 on '.now()->format('F j, Y').' for invoice #'.$this->invoice->invoice_number.'.', $receipt->toMail($notifiable)->introLines, true);
        });
    }

    public function test_with_no_contact_email_the_payment_says_why(): void
    {
        Notification::fake();
        $this->invoice->company->contacts()->update(['email' => null]);

        $this->pay()->assertOk();

        Notification::assertNothingSent();
        $this->assertSame('The invoice has no contact with an email address.', $this->invoice->payments()->sole()->receipt_error);
    }

    public function test_the_real_email_goes_out(): void
    {
        $this->pay()->assertOk();

        $this->assertNotNull($this->invoice->payments()->sole()->receipt_sent_at);
    }
}
