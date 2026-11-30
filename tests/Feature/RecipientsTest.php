<?php

namespace Tests\Feature;

use App\Mail\InvoiceEmail;
use App\Mail\ProposalEmail;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

// An invoice or proposal goes to any number of the client's contacts
// (HasRecipients): the email is addressed to all of them, and greets the
// first.
class RecipientsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private array $contacts;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::create(['name' => 'Alder & Finch Design']);
        $this->contacts = [
            'rosa' => $this->company->contacts()->create(['name' => 'Rosa Alder', 'email' => 'rosa@alderfinch.co', 'is_primary' => true]),
            'ap' => $this->company->contacts()->create(['name' => 'AP Desk', 'email' => 'ap@alderfinch.co', 'is_billing' => true]),
            'sam' => $this->company->contacts()->create(['name' => 'Sam Finch', 'email' => 'sam@alderfinch.co']),
        ];
    }

    public function test_an_invoice_saves_its_recipients_in_order_and_emails_them_all(): void
    {
        Mail::fake();
        $user = User::factory()->create();

        $invoice = $this->actingAs($user)->postJson("/api/companies/{$this->company->id}/invoices", [
            'contact_ids' => [$this->contacts['sam']->id, $this->contacts['ap']->id],
            'items' => [['description' => 'Design', 'amount' => 500]],
        ])->assertCreated()->json();

        $model = Invoice::find($invoice['id']);
        $this->assertSame([$this->contacts['sam']->id, $this->contacts['ap']->id], $model->contact_ids);
        $this->assertSame($this->contacts['sam']->id, $model->contact_id, 'contact_id stays the first');

        $this->actingAs($user)->postJson("/api/invoices/{$invoice['id']}/send", [
            'method' => 'email', 'subject' => 'Invoice', 'message' => 'Hi', 'schedule' => 'now',
        ])->assertOk()->assertJsonPath('recipient_list.0.name', 'Sam Finch');

        Mail::assertQueued(InvoiceEmail::class, fn ($mail) => $mail->hasTo('sam@alderfinch.co') && $mail->hasTo('ap@alderfinch.co') && ! $mail->hasTo('rosa@alderfinch.co'));
        $this->assertSame(['sam@alderfinch.co', 'ap@alderfinch.co'], $model->invoiceSends()->sole()->recipients);
    }

    public function test_editing_the_recipients_replaces_them_and_the_old_single_contact_still_works(): void
    {
        $user = User::factory()->create();
        $invoice = $this->company->invoices()->create(['status' => 'draft', 'contact_id' => $this->contacts['rosa']->id, 'issued_on' => now(), 'due_on' => now()->addDays(30), 'payment_terms' => 'net_30']);
        $line = $invoice->items()->create(['description' => 'Design', 'amount' => 500]);
        $this->assertSame([$this->contacts['rosa']->id], $invoice->fresh()->contact_ids);

        $this->actingAs($user)->patchJson("/api/invoices/{$invoice->id}", [
            'contact_ids' => [$this->contacts['ap']->id, $this->contacts['rosa']->id],
            'items' => [['id' => $line->id, 'description' => 'Design', 'amount' => 500]],
        ])->assertOk();

        $this->assertSame(['ap@alderfinch.co', 'rosa@alderfinch.co'], $invoice->fresh()->recipientEmails());

        // Another client's contact can't be added.
        $other = Company::create(['name' => 'Zeta'])->contacts()->create(['name' => 'Z', 'email' => 'z@zeta.co']);
        $this->actingAs($user)->patchJson("/api/invoices/{$invoice->id}", [
            'contact_ids' => [$other->id], 'items' => [['id' => $line->id, 'description' => 'Design', 'amount' => 500]],
        ])->assertUnprocessable();
    }

    public function test_a_proposal_goes_to_everyone_picked_and_greets_the_first(): void
    {
        Mail::fake();
        $user = User::factory()->create();
        $proposal = $this->company->proposals()->create(['title' => 'Rebrand', 'body' => '<p>Scope</p>', 'status' => 'draft', 'contact_ids' => [$this->contacts['sam']->id, $this->contacts['rosa']->id]]);

        $this->actingAs($user)->getJson("/api/proposals/{$proposal->id}/send-context")->assertOk()
            ->assertJsonPath('to_name', 'Sam Finch')
            ->assertJsonCount(2, 'recipients');

        $this->actingAs($user)->postJson("/api/proposals/{$proposal->id}/send", ['method' => 'email', 'subject' => 'Proposal', 'message' => 'Hi'])->assertOk();

        Mail::assertQueued(ProposalEmail::class, fn ($mail) => $mail->hasTo('sam@alderfinch.co') && $mail->hasTo('rosa@alderfinch.co'));
    }

    public function test_with_no_one_picked_a_proposal_goes_to_the_primary_contact(): void
    {
        $proposal = $this->company->proposals()->create(['title' => 'Rebrand', 'body' => '<p>Scope</p>', 'status' => 'draft']);

        $this->assertSame(['rosa@alderfinch.co'], $proposal->fresh()->recipientEmails());
    }
}
