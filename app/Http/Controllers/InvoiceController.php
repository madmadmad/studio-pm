<?php

namespace App\Http\Controllers;

use App\Enums\PaymentTerms;
use App\Jobs\SendInvoiceEmailJob;
use App\Mail\InvoiceEmail;
use App\Models\Company;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\InvoiceCategory;
use App\Models\InvoiceItem;
use App\Models\InvoiceSend;
use App\Models\StudioProfile;
use App\Models\TimeEntry;
use App\Services\StripeCheckoutService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class InvoiceController extends Controller
{
    public function index(Company $company)
    {
        return $company->invoices()->with('items')->latest()->get();
    }

    // The invoice detail as JSON, for the project page's invoice drawer --
    // the same data the standalone invoice page renders with.
    public function show(Invoice $invoice)
    {
        return [
            'invoice' => $invoice->loadForDetail(),
            ...Invoice::detailContext(),
        ];
    }

    public function store(Request $request, Company $company)
    {
        $data = $this->validateInvoice($request, [
            'project_id' => ['nullable', Rule::exists('projects', 'id')->where('company_id', $company->id)],
            'category_id' => ['nullable', 'exists:invoice_categories,id'],
            'contact_id' => ['nullable', Rule::exists('contacts', 'id')->where('company_id', $company->id)],
            // Who it goes to, in order (any number of the client's contacts).
            'contact_ids' => ['nullable', 'array'],
            'contact_ids.*' => ['integer', Rule::exists('contacts', 'id')->where('company_id', $company->id)],
            'items' => ['required', 'array', 'min:1'],
            'items.*.description' => ['required', 'string'],
            'items.*.details' => ['nullable', 'string'],
            'items.*.amount' => ['required', 'numeric', 'min:0.01'],
            'items.*.service_id' => ['nullable', 'exists:services,id'],
            'items.*.time_entry_ids' => ['nullable', 'array'],
            'items.*.time_entry_ids.*' => ['integer', 'exists:time_entries,id'],
            'items.*.expense_id' => ['nullable', 'integer', 'exists:expenses,id'],
        ]);

        [$issuedOn, $dueOn, $terms] = $this->resolveDates($data, today(), $company->effectivePaymentTerms());

        $invoice = DB::transaction(function () use ($data, $company, $issuedOn, $dueOn, $terms) {
            $invoice = $company->invoices()->create([
                'project_id' => $data['project_id'] ?? null,
                'category_id' => $data['category_id'] ?? null,
                'contact_ids' => $data['contact_ids'] ?? (isset($data['contact_id']) ? [$data['contact_id']] : null),
                'status' => 'draft',
                // Paying online by card is always offered.
                'surcharge' => true,
                ...$this->taxFields($data),
                'issued_on' => $issuedOn,
                'due_on' => $dueOn,
                'payment_terms' => $terms,
            ]);

            foreach (array_values($data['items']) as $position => $item) {
                $invoiceItem = $invoice->items()->create([
                    'description' => $item['description'],
                    'details' => $item['details'] ?? null,
                    'amount' => $item['amount'],
                    'taxable' => $item['taxable'] ?? false,
                    'service_id' => $item['service_id'] ?? null,
                    'position' => $position,
                ]);

                if (! empty($item['expense_id'])) {
                    $this->billExpense($invoice, $invoiceItem, $item['expense_id']);
                }

                if (! empty($item['time_entry_ids'])) {
                    TimeEntry::whereIn('id', $item['time_entry_ids'])
                        ->where('company_id', $company->id)
                        ->update([
                            'billed' => true,
                            'invoice_item_id' => $invoiceItem->id,
                        ]);
                }
            }

            return $invoice;
        });

        return $invoice->load('items', 'category:id,name');
    }

    public function update(Request $request, Invoice $invoice)
    {
        // Drafts and sent invoices can be edited; paid ones can't -- their
        // payment is already in bookkeeping, and an edit would disagree with
        // it. Nor can one partly paid, for the same reason.
        abort_if($invoice->status === 'paid', 422, 'Paid invoices cannot be edited.');
        abort_if($invoice->payments()->exists(), 422, 'This invoice has a payment recorded, so it can’t be edited.');

        $data = $this->validateInvoice($request, [
            'contact_id' => ['nullable', Rule::exists('contacts', 'id')->where('company_id', $invoice->company_id)],
            'contact_ids' => ['nullable', 'array'],
            'contact_ids.*' => ['integer', Rule::exists('contacts', 'id')->where('company_id', $invoice->company_id)],
            'category_id' => ['nullable', 'exists:invoice_categories,id'],
            'items' => ['required', 'array', 'min:1'],
            // An existing line keeps its id; a new line has none.
            'items.*.id' => ['nullable', 'integer', Rule::exists('invoice_items', 'id')->where('invoice_id', $invoice->id)],
            'items.*.description' => ['required', 'string'],
            'items.*.details' => ['nullable', 'string'],
            'items.*.amount' => ['required', 'numeric', 'min:0.01'],
            'items.*.service_id' => ['nullable', 'exists:services,id'],
            'items.*.expense_id' => ['nullable', 'integer', 'exists:expenses,id'],
        ]);

        [$issuedOn, $dueOn, $terms] = $this->resolveDates($data, $invoice->issued_on, $invoice->payment_terms, $invoice->due_on);

        DB::transaction(function () use ($data, $invoice, $issuedOn, $dueOn, $terms) {
            $invoice->update([
                'contact_ids' => array_key_exists('contact_ids', $data) ? $data['contact_ids'] : (isset($data['contact_id']) ? [$data['contact_id']] : null),
                // Left out, an edit keeps the category it had.
                ...(array_key_exists('category_id', $data) ? ['category_id' => $data['category_id']] : []),
                'surcharge' => true,
                ...$this->taxFields($data, $invoice),
                'issued_on' => $issuedOn,
                'due_on' => $dueOn,
                'payment_terms' => $terms,
            ]);

            // Line items are updated in place, not replaced: time entries
            // and expenses are billed by pointing at a line item, so a line
            // that survives the edit keeps what's billed to it. Only lines
            // the edit removes free theirs up to be invoiced again.
            $keptIds = collect($data['items'])->pluck('id')->filter();
            $removedIds = $invoice->items()->whereNotIn('id', $keptIds)->pluck('id');

            TimeEntry::whereIn('invoice_item_id', $removedIds)->update(['billed' => false, 'invoice_item_id' => null]);
            Expense::whereIn('invoice_item_id', $removedIds)->update([
                'invoice_id' => null, 'invoice_item_id' => null, 'billing_status' => 'unbilled',
            ]);
            $invoice->items()->whereIn('id', $removedIds)->delete();

            // The order they arrive in is the order they're shown in.
            foreach (array_values($data['items']) as $position => $item) {
                $fields = collect($item)->only(['description', 'details', 'amount', 'taxable', 'service_id'])->all();
                $fields['position'] = $position;

                if (! empty($item['id'])) {
                    $invoice->items()->whereKey($item['id'])->update($fields);
                } else {
                    $invoiceItem = $invoice->items()->create($fields);

                    if (! empty($item['expense_id'])) {
                        $this->billExpense($invoice, $invoiceItem, $item['expense_id']);
                    }
                }
            }
        });

        return $invoice->fresh()->load('items');
    }

    // The invoice's sales tax from the form's `tax` switch: on keeps the
    // rate it already has (so an edit never re-rates a sent invoice), or
    // takes the current one from Settings; off clears it. Left out, an edit
    // leaves the tax as it is. Costs billed on at cost (Shared Costs) carry
    // none (CPA, Nov 30 2026): refused there, from the form or a category
    // change on a taxed invoice. (Not a model rule: the Bonsai import still
    // brings in the 2025 Films invoices Bonsai taxed.)
    private function taxFields(array $data, ?Invoice $invoice = null): array
    {
        $categoryId = array_key_exists('category_id', $data) ? $data['category_id'] : $invoice?->category_id;
        $taxed = array_key_exists('tax', $data) ? (bool) $data['tax'] : (bool) $invoice?->hasTax();
        if ($taxed && InvoiceCategory::recoversCosts($categoryId)) {
            throw ValidationException::withMessages(['tax' => 'Costs billed on at cost don\'t carry sales tax. Turn off Charge Tax.']);
        }

        if (! array_key_exists('tax', $data)) {
            return [];
        }
        if (! $data['tax']) {
            return ['tax_name' => null, 'tax_rate' => null];
        }
        if ($invoice?->hasTax()) {
            return [];
        }

        $tax = StudioProfile::current()->salesTax();
        abort_unless($tax, 422, 'Set up a sales tax rate in Settings first.');

        return ['tax_name' => $tax['name'], 'tax_rate' => $tax['rate']];
    }

    // Bills one of the project's expenses on a new line of its invoice. Any
    // unbilled expense on the project can be added, so one that wasn't
    // marked billable becomes billable here -- it's now on an invoice.
    private function billExpense(Invoice $invoice, InvoiceItem $item, int $expenseId): void
    {
        $expense = Expense::lockForUpdate()->findOrFail($expenseId);

        if (! $invoice->project_id || (int) $expense->project_id !== (int) $invoice->project_id) {
            throw ValidationException::withMessages(['items' => "\"{$expense->name}\" isn't an expense on this invoice's project."]);
        }
        if ($expense->billing_status !== 'unbilled') {
            throw ValidationException::withMessages(['items' => "\"{$expense->name}\" is already on an invoice."]);
        }

        $expense->update([
            'is_billable' => true,
            'invoice_id' => $invoice->id,
            'invoice_item_id' => $item->id,
            'billing_status' => 'billed',
        ]);
    }

    // Backs the Send Invoice modal's footer button for both tabs: Send
    // Email (now or scheduled) and Send via URL. Blocking checks (Step 3)
    // always re-run server-side regardless of what the modal already
    // showed, since the invoice may have changed between page load and
    // submit.
    public function send(Request $request, Invoice $invoice)
    {
        $data = $request->validate([
            'method' => ['required', 'in:email,link'],
            'subject' => ['required_if:method,email', 'nullable', 'string', 'max:255'],
            'message' => ['required_if:method,email', 'nullable', 'string'],
            'cc' => ['nullable', 'array'],
            'cc.*' => ['email'],
            'send_copy_to_self' => ['boolean'],
            'schedule' => ['nullable', 'in:now,later'],
            'scheduled_for' => ['required_if:schedule,later', 'nullable', 'date'],
            'reminders_enabled' => ['nullable', 'boolean'],
            'mark_as_sent' => ['boolean'],
            'update_issue_date' => ['boolean'],
            // Send it again every month or year (hosting): by email only.
            'repeat' => ['nullable', Rule::in(Invoice::REPEATS)],
        ]);
        abort_if(! empty($data['repeat']) && $data['method'] !== 'email', 422, 'A repeating invoice is sent by email.');

        $invoice->loadMissing('contact', 'company.contacts', 'items', 'payments');

        $method = $data['method'];
        $scheduledFor = ($data['schedule'] ?? 'now') === 'later' ? Carbon::parse($data['scheduled_for']) : null;

        $issues = $invoice->sendBlockingIssues();
        if ($method === 'email' && $invoice->contact_email_missing) {
            $issues[] = 'The invoice contact has no email address. Update the contact on the invoice to send by email.';
        }
        abort_if($issues !== [], 422, implode(' ', $issues));

        if ($invoice->needs_issue_date_update && ($data['update_issue_date'] ?? false)) {
            $newIssuedOn = $scheduledFor ? $scheduledFor->copy()->timezone('America/New_York')->startOfDay() : today();
            $invoice->update([
                'issued_on' => $newIssuedOn,
                'due_on' => $invoice->payment_terms->dueDateFrom($newIssuedOn) ?? $invoice->due_on,
            ]);
        }

        if (array_key_exists('reminders_enabled', $data)) {
            $invoice->update(['reminders_enabled' => $data['reminders_enabled']]);
        }
        // Sent from the app: the app collects it now, not Bonsai.
        if ($invoice->collecting_in_bonsai) {
            $invoice->update(['collecting_in_bonsai' => false]);
        }

        $response = $method === 'link'
            ? $this->sendViaLink($request, $invoice, $data)
            : $this->sendViaEmail($request, $invoice, $data, $scheduledFor);

        if (array_key_exists('repeat', $data)) {
            $this->setRepeat($request, $invoice->fresh(), $data);
        }

        return $method === 'email' ? $this->freshWithSendAppends($invoice) : $response;
    }

    // Starts (or changes, or ends) a repeating series from a send: how
    // often, the next copy's date -- a month or year after this invoice's
    // issue date -- and the email each copy goes out with.
    private function setRepeat(Request $request, Invoice $invoice, array $data): void
    {
        if (empty($data['repeat'])) {
            $invoice->update(['repeat' => null, 'next_repeat_on' => null]);

            return;
        }

        $cc = collect($data['cc'] ?? [])->filter()->values()->all();
        if ($data['send_copy_to_self'] ?? false) {
            $cc[] = $request->user()->email;
        }

        $invoice->update([
            'repeat' => $data['repeat'],
            'next_repeat_on' => Invoice::nextRepeatDate($data['repeat'], $invoice->issued_on ?? today()),
            'repeat_subject' => $data['subject'] ?? null,
            'repeat_message' => $data['message'] ?? null,
            'repeat_cc' => $cc,
        ]);
    }

    // Ends a repeating series: no more copies (those made stay as they are).
    // A Bonsai invoice's collection moves here: the app's reminders take
    // over from Bonsai's (stop Bonsai's first, so the client isn't chased
    // twice).
    public function collectHere(Invoice $invoice)
    {
        $invoice->update(['collecting_in_bonsai' => false]);

        return $invoice->fresh()->loadForDetail();
    }

    public function stopRepeat(Invoice $invoice)
    {
        $invoice->update(['repeat' => null, 'next_repeat_on' => null]);

        return $invoice->fresh()->loadForDetail();
    }

    private function sendViaLink(Request $request, Invoice $invoice, array $data)
    {
        DB::transaction(function () use ($request, $invoice, $data) {
            $invoice->invoiceSends()->create([
                'type' => InvoiceSend::TYPE_LINK,
                'status' => InvoiceSend::STATUS_SENT,
                'sent_at' => now(),
                'sent_by_user_id' => $request->user()->id,
                'recipients' => [],
            ]);

            if ($data['mark_as_sent'] ?? true) {
                $invoice->update([
                    'status' => $invoice->status === 'draft' ? 'sent' : $invoice->status,
                    'sent_at' => $invoice->sent_at ?? now(),
                ]);
            }
        });

        return $this->freshWithSendAppends($invoice);
    }

    private function sendViaEmail(Request $request, Invoice $invoice, array $data, ?Carbon $scheduledFor)
    {
        $cc = collect($data['cc'] ?? [])->filter()->values()->all();
        if ($data['send_copy_to_self'] ?? false) {
            $cc[] = $request->user()->email;
        }

        $invoiceSend = $invoice->invoiceSends()->create([
            'type' => InvoiceSend::TYPE_EMAIL,
            'status' => $scheduledFor ? InvoiceSend::STATUS_SCHEDULED : InvoiceSend::STATUS_QUEUED,
            'scheduled_for' => $scheduledFor,
            'sent_by_user_id' => $request->user()->id,
            'recipients' => $invoice->recipientEmails(),
            'cc' => $cc,
            'subject' => $data['subject'],
            'message' => $data['message'],
        ]);

        if (! $scheduledFor) {
            SendInvoiceEmailJob::dispatch($invoiceSend->id);
        }

        return $this->freshWithSendAppends($invoice);
    }

    private function freshWithSendAppends(Invoice $invoice): Invoice
    {
        return $invoice->fresh(['items', 'invoiceSends', 'company.contacts', 'contact', 'payments'])
            ->append(['send_blocking_issues', 'contact_email_missing', 'needs_issue_date_update', 'remaining_balance', 'effective_reminders_enabled', 'public_url', 'recipient_list']);
    }

    // Renders the exact HTML a client would receive for the modal's "Show
    // Email Preview" link -- the subject/message come straight from the
    // modal's current (unsaved) form state, not anything stored yet.
    public function emailPreview(Request $request, Invoice $invoice)
    {
        $data = $request->validate([
            'subject' => ['required', 'string', 'max:255'],
            'message' => ['required', 'string'],
        ]);

        $invoice->loadMissing('company', 'contact', 'items', 'payments');

        $mail = new InvoiceEmail($invoice, $data['subject'], $data['message']);

        return ['html' => $mail->render()];
    }

    // The email in a browser tab, with the dialog's default subject and
    // message filled in as it fills them -- for styling the template (local
    // only; see routes/web.php). The latest invoice when none is named.
    public function emailBrowserPreview(?Invoice $invoice = null)
    {
        $invoice ??= Invoice::latest('id')->firstOrFail();
        $invoice->loadMissing('company.contacts', 'contact', 'items', 'payments');
        $defaults = Invoice::detailContext()['invoicingDefaults'];
        $contactName = $invoice->billingContact()?->name;
        $fill = fn (string $template) => strtr($template, [
            ':firm_name' => StudioProfile::current()->name,
            ':invoice_number' => $invoice->invoice_number,
            ':amount_due' => '$'.number_format($invoice->remainingBalance(), 2),
            ':due_date' => $invoice->formattedDueOn(),
            ':contact_first_name' => $contactName ? explode(' ', trim($contactName))[0] : 'there',
        ]);

        return (new InvoiceEmail($invoice, $fill($defaults['emailSubjectTemplate']), $fill($defaults['emailTemplate'])))->render();
    }

    public function regenerateToken(Invoice $invoice)
    {
        $invoice->regenerateToken();

        return $invoice->fresh();
    }

    // Pre-empts one specific upcoming reminder rule for this invoice by
    // creating its (invoice_id, reminder_rule) row already cancelled -- the
    // same unique index that keeps a rule from firing twice then makes the
    // daily reminders command's own create() call collide and skip it when
    // that day arrives, with no separate "skip list" needed.
    public function skipReminder(Request $request, Invoice $invoice)
    {
        $data = $request->validate(['rule' => ['required', 'string']]);

        $invoiceSend = $invoice->invoiceSends()->firstOrCreate(
            ['reminder_rule' => $data['rule'], 'type' => InvoiceSend::TYPE_REMINDER],
            ['status' => InvoiceSend::STATUS_CANCELLED, 'failure_reason' => 'Skipped by a team member.']
        );

        if ($invoiceSend->wasRecentlyCreated === false && $invoiceSend->status !== InvoiceSend::STATUS_CANCELLED) {
            abort(422, 'This reminder has already gone out and can no longer be skipped.');
        }

        return $invoiceSend;
    }

    public function cancelSend(Invoice $invoice, InvoiceSend $invoiceSend)
    {
        abort_unless($invoiceSend->invoice_id === $invoice->id, 404);
        abort_unless($invoiceSend->status === InvoiceSend::STATUS_SCHEDULED, 422, 'Only a pending scheduled send can be cancelled.');

        $invoiceSend->update(['status' => InvoiceSend::STATUS_CANCELLED, 'failure_reason' => 'Cancelled by a team member.']);

        return $invoiceSend;
    }

    public function rescheduleSend(Request $request, Invoice $invoice, InvoiceSend $invoiceSend)
    {
        abort_unless($invoiceSend->invoice_id === $invoice->id, 404);
        abort_unless($invoiceSend->status === InvoiceSend::STATUS_SCHEDULED, 422, 'Only a pending scheduled send can be rescheduled.');

        $data = $request->validate(['scheduled_for' => ['required', 'date']]);

        $invoiceSend->update(['scheduled_for' => Carbon::parse($data['scheduled_for'])]);

        return $invoiceSend;
    }

    public function sendNow(Invoice $invoice, InvoiceSend $invoiceSend)
    {
        abort_unless($invoiceSend->invoice_id === $invoice->id, 404);
        abort_unless($invoiceSend->status === InvoiceSend::STATUS_SCHEDULED, 422, 'Only a pending scheduled send can be sent now.');

        $invoiceSend->update(['status' => InvoiceSend::STATUS_QUEUED, 'scheduled_for' => null]);
        SendInvoiceEmailJob::dispatch($invoiceSend->id);

        return $invoiceSend;
    }

    // Manual, manager-only -- for payments that never touch Stripe (check,
    // cash, or anything else recorded by hand). Never applies a surcharge,
    // regardless of the invoice's own card-surcharge flag: that flag only
    // ever governs whether the client is offered a card option, and a card
    // fee that was never actually collected has no business in the books.
    //
    // The amount is the balance due unless a smaller one is given (a
    // partial payment); more than the balance is refused. A late fee the
    // client paid (Bonsai adds them) goes in its own field, on top. The
    // date is when it came in -- today unless it's being recorded late.
    public function markPaid(Request $request, Invoice $invoice)
    {
        $data = $request->validate([
            // Recorded by hand: ACH comes straight to the bank, not
            // through Stripe.
            'method' => ['required', 'in:check,ach,other'],
            'amount' => ['nullable', 'numeric', 'min:0.01'],
            'late_fee' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'paid_on' => ['nullable', 'date', 'before_or_equal:today'],
            // Email the client a receipt -- on unless the team turns it off,
            // or the client pays it in Bonsai, whose payment is marked
            // there too (no second receipt).
            'send_receipt' => ['sometimes', 'boolean'],
        ], ['paid_on.before_or_equal' => 'The payment date can’t be in the future.']);

        $balance = $invoice->remainingBalance();
        abort_if($balance < 0.005, 422, 'This invoice is already paid in full.');
        $amount = isset($data['amount']) ? round((float) $data['amount'], 2) : $balance;
        abort_if($amount - $balance > 0.005, 422, 'That’s more than the balance due ($'.number_format($balance, 2).'). If the rest is a late fee, enter it under Late fee.');

        $paidOn = $data['paid_on'] ?? null;
        $paidAt = $paidOn && ! Carbon::parse($paidOn)->isToday() ? Carbon::parse($paidOn)->setTime(12, 0) : now();

        $invoice->recordPayment($data['method'], $amount, recordedBy: $request->user(), paidAt: $paidAt, sendReceipt: $data['send_receipt'] ?? ! $invoice->collecting_in_bonsai, lateFee: round((float) ($data['late_fee'] ?? 0), 2));

        return $invoice->load('items', 'payments');
    }

    public function destroy(Invoice $invoice)
    {
        abort_if($invoice->status === 'paid', 422, 'Paid invoices cannot be deleted.');
        abort_if($invoice->payments()->exists(), 422, 'This invoice has payments recorded, so it can’t be deleted.');

        DB::transaction(function () use ($invoice) {
            // Same reasoning as update(): don't leave time entries stuck
            // "billed" with nothing to point at once the invoice is gone.
            $itemIds = $invoice->items()->pluck('id');
            TimeEntry::whereIn('invoice_item_id', $itemIds)->update(['billed' => false, 'invoice_item_id' => null]);
            Expense::whereIn('invoice_item_id', $itemIds)->update([
                'invoice_id' => null, 'invoice_item_id' => null, 'billing_status' => 'unbilled',
            ]);

            $invoice->delete();
        });

        return response()->noContent();
    }

    // Public, unauthenticated -- the "Pay by card" / "Pay by ACH" buttons on
    // the client-facing invoice page. Creates a Stripe Checkout Session and
    // hands back its URL for the browser to redirect to;
    // MarkInvoicePaidFromStripeWebhook is what actually marks the invoice
    // paid once Stripe confirms it.
    public function checkout(Request $request, string $token, StripeCheckoutService $checkout)
    {
        $data = $request->validate([
            'method' => ['required', 'in:card,ach'],
        ]);

        $invoice = Invoice::with('items')->where('public_token', $token)->firstOrFail();

        abort_unless($invoice->status === 'sent', 422, 'This invoice is not ready to be paid.');

        if ($data['method'] === 'card') {
            abort_unless($invoice->allowsCardPayment(), 422, 'Card payment is not available for this invoice.');
            $session = $checkout->createCardSessionFor($invoice);
        } else {
            $session = $checkout->createAchSessionFor($invoice);
        }

        $invoice->update(['stripe_checkout_session_id' => $session->id]);

        return ['url' => $session->url];
    }

    // Shared by store() and update() so the two never disagree on what a
    // date/terms payload means. due_on's relationship to issued_on is
    // checked here regardless of payment_terms, since it should never make
    // sense even for a value that later gets overridden by resolveDates().
    private function validateInvoice(Request $request, array $extraRules): array
    {
        $rules = array_merge([
            'tax' => ['boolean'],
            'items.*.taxable' => ['boolean'],
            'issued_on' => ['nullable', 'date'],
            'payment_terms' => ['nullable', Rule::enum(PaymentTerms::class)],
            'due_on' => ['nullable', 'date'],
        ], $extraRules);

        $validator = Validator::make($request->all(), $rules);

        $validator->after(function ($validator) use ($request) {
            if (! $request->filled('due_on')) {
                return;
            }

            $issuedOn = $request->input('issued_on') ?: today()->toDateString();

            if ($request->input('due_on') < $issuedOn) {
                $validator->errors()->add('due_on', 'The due date must be on or after the issue date.');
            }
        });

        return $validator->validate();
    }

    // The one place a due date gets computed from issued_on + payment_terms
    // -- the server always recomputes it for any non-Custom term (ignoring
    // whatever due_on the client sent), and only trusts a client-submitted
    // due_on when the term is genuinely Custom. $fallbackDueOn is only
    // relevant for that Custom case; on create there's nothing to fall back
    // to yet, so it defaults to the issue date itself.
    private function resolveDates(array $data, Carbon|string $fallbackIssuedOn, PaymentTerms $fallbackTerms, Carbon|string|null $fallbackDueOn = null): array
    {
        $issuedOn = isset($data['issued_on']) ? Carbon::parse($data['issued_on']) : Carbon::parse($fallbackIssuedOn);
        $terms = isset($data['payment_terms']) ? PaymentTerms::from($data['payment_terms']) : $fallbackTerms;

        $dueOn = $terms === PaymentTerms::Custom
            ? (isset($data['due_on']) ? Carbon::parse($data['due_on']) : Carbon::parse($fallbackDueOn ?? $issuedOn))
            : $terms->dueDateFrom($issuedOn);

        return [$issuedOn, $dueOn, $terms];
    }
}
