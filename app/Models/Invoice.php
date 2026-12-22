<?php

namespace App\Models;

use App\Casts\UtcDateTime;
use App\Enums\PaymentTerms;
use App\Jobs\SendPaymentReceiptJob;
use App\Services\PushAlerts;
use App\Support\StripeStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Invoice extends Model
{
    use Concerns\HasRecipients;

    protected $fillable = ['company_id', 'project_id', 'category_id', 'contact_id', 'contact_ids', 'status', 'surcharge', 'tax_name', 'tax_rate', 'issued_on', 'due_on', 'payment_terms', 'stripe_checkout_session_id', 'sent_at', 'reminders_enabled', 'collecting_in_bonsai',
        'repeat', 'next_repeat_on', 'repeat_subject', 'repeat_message', 'repeat_cc', 'repeated_from_id'];

    public const REPEATS = ['monthly', 'yearly'];

    // Every list and detail shows what an invoice is for.
    protected $with = ['category:id,name'];

    protected $casts = [
        'surcharge' => 'boolean',
        'tax_rate' => 'decimal:3',
        'issued_on' => 'date',
        'due_on' => 'date',
        'payment_terms' => PaymentTerms::class,
        'sent_at' => UtcDateTime::class,
        // When the client opened its link (App\Support\DocumentViews).
        'first_viewed_at' => UtcDateTime::class,
        'last_viewed_at' => UtcDateTime::class,
        'reminders_enabled' => 'boolean',
        'collecting_in_bonsai' => 'boolean',
        // Imported from Bonsai: never sent automatic reminders. Set only
        // by the import, so not fillable.
        'from_bonsai' => 'boolean',
        'next_repeat_on' => 'date',
        'contact_ids' => 'array',
        'repeat_cc' => 'array',
    ];

    // The app's own invoices number from here up; Bonsai's imported ones
    // (1000-1999) keep their numbers below.
    public const FIRST_NUMBER = 2000;

    // How many times a new invoice tries the next number when another took
    // its number at the same moment.
    private const NUMBER_ATTEMPTS = 5;

    // Whether this invoice's number was picked here (not given).
    private bool $numberedHere = false;

    protected static function booted(): void
    {
        static::creating(function (Invoice $invoice) {
            $invoice->public_token ??= Str::random(40);
            if ($invoice->invoice_number === null) {
                $invoice->invoice_number = static::nextNumber();
                $invoice->numberedHere = true;
            }
        });
    }

    // The next free number: one past the highest, never below FIRST_NUMBER.
    public static function nextNumber(): int
    {
        return max((int) static::max('invoice_number') + 1, self::FIRST_NUMBER);
    }

    // Invoice numbers are unique (the column's index says so too). Two saved
    // at the same moment can pick the same number: the second then takes
    // the next one rather than failing. A number that was given is never
    // changed.
    protected function performInsert(Builder $query)
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return parent::performInsert($query);
            } catch (UniqueConstraintViolationException $e) {
                if (! $this->numberedHere || $attempt >= self::NUMBER_ATTEMPTS || ! str_contains($e->getMessage(), 'invoice_number')) {
                    throw $e;
                }
                $this->invoice_number = max(static::nextNumber(), $this->invoice_number + 1);
            }
        }
    }

    // Everything the invoice detail view shows -- the standalone page
    // (InvoicePageController@show) and the project page's invoice drawer
    // (InvoiceController@show) -- so the two can't drift apart.
    public function loadForDetail(): static
    {
        $this->load([
            'items.service', 'items.timeEntries', 'items.expense', 'company.contacts', 'contact', 'project', 'payments', 'refunds',
            'invoiceSends' => fn ($query) => $query->with('sentBy:id,name')->latest('id'),
            // The series a copy belongs to (its drawer says so).
            'repeatedFrom:id,invoice_number,repeat,next_repeat_on',
        ]);

        return $this->append(['send_blocking_issues', 'contact_email_missing', 'needs_issue_date_update', 'remaining_balance', 'refundable_amount', 'effective_reminders_enabled', 'public_url', 'recipient_list']);
    }

    // The props the detail view takes alongside the invoice itself.
    public static function detailContext(): array
    {
        $studio = StudioProfile::current();

        return [
            'studio' => $studio,
            'invoicingDefaults' => [
                // The message from Settings, else the config default.
                'emailTemplate' => $studio->invoice_email_message ?: config('invoicing.email_template'),
                'emailSubjectTemplate' => config('invoicing.email_subject_template'),
            ],
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    // The one place issued_on/due_on get formatted for display (PDF, invoice
    // emails) so a future format change never has to happen in more than
    // one spot. The public/internal web views use their own JS formatDate()
    // helper instead, which is already the single shared spot on that side.
    public function formattedIssuedOn(): string
    {
        return $this->issued_on->format('M j, Y');
    }

    public function formattedDueOn(): string
    {
        return $this->due_on->format('M j, Y');
    }

    // "Net 30" etc. next to the due date, omitted entirely for Custom since
    // there's no fixed term to name -- the date itself already says
    // everything a Custom term needs to.
    public function paymentTermsLabel(): ?string
    {
        return $this->payment_terms === PaymentTerms::Custom ? null : $this->payment_terms->label();
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    // In the order they're arranged in the editor (dragged); id breaks ties
    // for anything created before positions existed.
    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class)->orderBy('position')->orderBy('id');
    }

    // Money given back to the client (Refund): the invoice stays paid.
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class)->orderBy('refunded_at');
    }

    // What could still be refunded: paid in, less what's gone back.
    public function refundableAmount(): float
    {
        return round((float) $this->payments->sum('amount') - (float) $this->refunds->sum('amount'), 2);
    }

    protected function getRefundableAmountAttribute(): float
    {
        return $this->refundableAmount();
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function invoiceSends(): HasMany
    {
        return $this->hasMany(InvoiceSend::class);
    }

    // What it's for beyond project work (Hosting); null is project work.
    // The client-facing title under "Invoice 1014", as a proposal has its
    // own: the project's name, else its category (Hosting...), else the
    // client's name.
    public function documentTitle(): string
    {
        return $this->project?->name ?: ($this->category?->name ?: $this->company->name);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(InvoiceCategory::class, 'category_id');
    }

    // The repeating invoice this one is a copy of (CreateRepeatInvoices).
    public function repeatedFrom(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'repeated_from_id');
    }

    // The date after `$from` a repeating invoice is due again: a month or a
    // year on, never spilling into the month after (Jan 31 -> Feb 28).
    public static function nextRepeatDate(string $repeat, Carbon $from): Carbon
    {
        return $repeat === 'yearly' ? $from->copy()->addYearNoOverflow() : $from->copy()->addMonthNoOverflow();
    }

    // Makes the next invoice in a repeating series: a copy of this one --
    // client, contact, category, project, terms, tax, card payment and its
    // lines -- issued on `$issuedOn`, due by its terms, as a draft. The
    // series moves on to the date after.
    public function makeRepeat(Carbon $issuedOn): Invoice
    {
        $this->loadMissing('items');
        // Custom terms have no day count: keep this invoice's own gap.
        $gap = $this->issued_on && $this->due_on ? (int) $this->issued_on->diffInDays($this->due_on) : 30;

        $copy = $this->company->invoices()->create([
            'project_id' => $this->project_id,
            'category_id' => $this->category_id,
            'contact_ids' => $this->contact_ids,
            'status' => 'draft',
            'surcharge' => $this->surcharge,
            'tax_name' => $this->tax_name,
            'tax_rate' => $this->tax_rate,
            'issued_on' => $issuedOn,
            'due_on' => $this->payment_terms?->dueDateFrom($issuedOn) ?? $issuedOn->copy()->addDays($gap),
            'payment_terms' => $this->payment_terms,
            'reminders_enabled' => $this->reminders_enabled,
            'repeated_from_id' => $this->id,
        ]);

        foreach ($this->items as $item) {
            $copy->items()->create($item->only(['description', 'details', 'amount', 'taxable', 'service_id', 'position']));
        }

        $this->update(['next_repeat_on' => static::nextRepeatDate($this->repeat, $issuedOn)]);

        return $copy;
    }

    // This series' email, for a copy: the subject and message sent the
    // first time, with that invoice's number, amount and due date swapped
    // for the copy's.
    public function repeatEmailFor(Invoice $copy): array
    {
        $swap = fn (?string $text) => $text === null ? null : strtr($text, array_filter([
            '#'.$this->invoice_number => '#'.$copy->invoice_number,
            '$'.number_format($this->total(), 2) => '$'.number_format($copy->total(), 2),
            $this->due_on?->format('M j, Y') => $copy->due_on?->format('M j, Y'),
        ], fn ($to, $from) => $from !== '', ARRAY_FILTER_USE_BOTH));

        return [
            'subject' => $swap($this->repeat_subject) ?? "Invoice #{$copy->invoice_number}",
            'message' => $swap($this->repeat_message) ?? '',
            'cc' => $this->repeat_cc ?? [],
        ];
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    // What was invoiced each month of `$year`: every invoice by the month
    // it was sent (the firm's, Eastern), paid since or not -- what was
    // billed then, as opposed to income, what came in. Before sales tax, so
    // it compares with income. Drafts aren't sent, so aren't counted.
    // Month number => amount.
    public static function invoicedByMonth(int $year): array
    {
        $zone = 'America/New_York';
        $from = Carbon::create($year, 1, 1, 0, 0, 0, $zone)->utc();
        $to = $from->copy()->setTimezone($zone)->addYear()->utc();

        return static::whereIn('status', ['sent', 'paid'])
            ->whereNotNull('sent_at')
            ->where('sent_at', '>=', $from->format('Y-m-d H:i:s'))
            ->where('sent_at', '<', $to->format('Y-m-d H:i:s'))
            ->with('items')
            ->get(['id', 'sent_at'])
            ->groupBy(fn (Invoice $invoice) => $invoice->sent_at->copy()->setTimezone($zone)->month)
            ->map(fn ($month) => round($month->sum(fn (Invoice $invoice) => $invoice->subtotal()), 2))
            ->all();
    }

    public function subtotal(): float
    {
        return (float) $this->items->sum('amount');
    }

    public function hasTax(): bool
    {
        return $this->tax_rate !== null;
    }

    // The lines tax is charged on, when the invoice charges it.
    public function taxableSubtotal(): float
    {
        return $this->hasTax() ? (float) $this->items->where('taxable', true)->sum('amount') : 0.0;
    }

    // Sales tax on the taxable lines, to the cent (lib/format's invoiceTax).
    public function taxAmount(): float
    {
        return $this->hasTax() ? round($this->taxableSubtotal() * (float) $this->tax_rate / 100, 2) : 0.0;
    }

    // "Ohio sales tax (7.25%)"
    public function taxLabel(): ?string
    {
        return $this->hasTax() ? sprintf('%s (%s%%)', $this->tax_name, rtrim(rtrim(number_format((float) $this->tax_rate, 3), '0'), '.')) : null;
    }

    // A hypothetical 3% card-processing fee -- used only to build the Stripe
    // Checkout line item for a card payment. It is never added to total():
    // the fee is between the client and Stripe, shown only on Stripe's own
    // page, and never affects what this invoice is worth in the app.
    // The 3% card fee on what's left to pay.
    public function cardSurchargeAmount(): float
    {
        return round($this->remainingBalance() * 0.03, 2);
    }

    // What the client owes: the lines plus any sales tax.
    public function total(): float
    {
        return round($this->subtotal() + $this->taxAmount(), 2);
    }

    // Invoice-level override wins over the company's, which wins over the
    // app-wide config default -- same precedence as the send modal's
    // "Automatic reminders" dropdown.
    public function effectiveRemindersEnabled(): bool
    {
        // Bonsai's own reminders are still chasing it -- or did: an invoice
        // from Bonsai never gets the app's, even once it's collected here.
        if ($this->collecting_in_bonsai || $this->from_bonsai) {
            return false;
        }

        return $this->reminders_enabled ?? $this->company->effectiveRemindersEnabled();
    }

    // What the client still owes -- the full total when nothing has been
    // paid yet, otherwise the total minus whatever payments() already
    // recorded. Reminders state this instead of the original total once a
    // partial payment exists.
    public function remainingBalance(): float
    {
        return round($this->total() - (float) $this->payments->sum('amount'), 2);
    }

    // Who it goes to when no one was picked (HasRecipients): every billing
    // contact the client has, else its primary contact.
    protected function defaultRecipients(): EloquentCollection
    {
        $billing = $this->company->contacts->where('is_billing', true)->values();

        return $billing->isNotEmpty() ? $billing : $this->company->contacts->where('is_primary', true)->take(1)->values();
    }

    // The first person it goes to -- whose name the email greets.
    public function billingContact(): ?Contact
    {
        return $this->recipients()->first();
    }

    // Invalidates the old /i/{token} link immediately by swapping in a new
    // one -- used when a link needs to be revoked.
    public function regenerateToken(): void
    {
        // forceFill, not update() -- public_token is deliberately excluded
        // from $fillable (it's only ever set by booted()'s creating hook or
        // here) so it can never be mass-assigned from a request payload.
        $this->forceFill(['public_token' => Str::random(40)])->save();
    }

    // Blocks sending by either method (Send Invoice modal, Step 3): missing
    // contact, no items/zero total, already paid, or missing dates. Contact
    // must be eager-loaded via billingContact()'s relations (company.contacts,
    // contact) and items/payments for this to avoid lazy-loading queries --
    // deliberately not a global $appends entry, only appended explicitly by
    // the invoice Show page.
    public function sendBlockingIssues(): array
    {
        $issues = [];

        if ($this->status === 'paid') {
            $issues[] = 'This invoice is already paid.';
        }

        if ($this->items->isEmpty() || $this->total() <= 0) {
            $issues[] = 'This invoice has no line items or a total of zero.';
        }

        if (! $this->issued_on || ! $this->due_on) {
            $issues[] = 'This invoice is missing an issue date or due date.';
        }

        if (! $this->billingContact()) {
            $issues[] = 'This invoice has no contact assigned.';
        }

        return $issues;
    }

    protected function getSendBlockingIssuesAttribute(): array
    {
        return $this->sendBlockingIssues();
    }

    // Blocks the Email tab specifically (it goes to someone, but no one with
    // an email address) -- the Send via URL tab is still usable then.
    protected function getContactEmailMissingAttribute(): bool
    {
        return $this->recipients()->isNotEmpty() && $this->recipientEmails() === [];
    }

    // Whether the modal should prompt to bump the issue date to today --
    // only relevant the first time a draft goes out; a target date later
    // than today (a scheduled send) is still covered since issued_on being
    // before today necessarily means it's before that later date too.
    protected function getNeedsIssueDateUpdateAttribute(): bool
    {
        return ! $this->sent_at && $this->issued_on && $this->issued_on->lt(today());
    }

    protected function getRemainingBalanceAttribute(): float
    {
        return $this->remainingBalance();
    }

    protected function getEffectiveRemindersEnabledAttribute(): bool
    {
        return $this->effectiveRemindersEnabled();
    }

    protected function getPublicUrlAttribute(): string
    {
        return url('/i/'.$this->public_token);
    }

    // Whether a card payment (with its 3% fee, shown only at Stripe
    // checkout) is offered for this invoice at all. ACH and check are
    // always available regardless of this flag.
    public function allowsCardPayment(): bool
    {
        // Not while Bonsai collects it: its client pays there, and a card
        // payment here too would be paid twice.
        return (bool) $this->surcharge && ! $this->collecting_in_bonsai && StripeStatus::canTakePayments();
    }

    // Shared by the manual "Record payment" action and the Stripe webhook,
    // so both paths write the same payment + bookkeeping entry. $method is
    // 'card' | 'ach' | 'check'; $surchargeAmount is whatever Stripe actually
    // collected on top of the invoice (always 0 for ach/check) -- it's
    // recorded on the Payment only, never folded into the invoice or the
    // income Transaction, so bookkeeping can always tell "amount owed" from
    // "amount Stripe actually processed."
    //
    // $stripeFee is Stripe's processing fee on the charge, when known;
    // $paidAt when the money came in (now, unless a payment is recorded
    // after the fact). All in one transaction, so the payment, the
    // invoice's status and the ledger entry (posted once it commits) go
    // together.
    //
    // A payment can be part of what's owed: the invoice is paid once its
    // payments cover the total, and stays sent (partially paid, still
    // reminded about its balance) until then.
    //
    // Once it's in, the people who handle invoices hear about it on their
    // devices (PushAlerts) -- all but $recordedBy, who marked it paid.
    // $lateFee: what the client paid on top of the balance for paying late
    // (Late Fee Income). It doesn't count toward what the invoice is owed.
    //
    // `sendReceipt`: email the client a receipt for it once it's saved
    // (SendPaymentReceiptJob) -- always for Stripe, the team's choice for
    // one recorded by hand.
    public function recordPayment(string $method, float $baseAmount, float $surchargeAmount = 0.0, ?string $stripePaymentIntentId = null, ?float $stripeFee = null, ?User $recordedBy = null, ?Carbon $paidAt = null, bool $sendReceipt = false, float $lateFee = 0.0): Payment
    {
        $payment = DB::transaction(fn () => $this->writePayment($method, $baseAmount, $surchargeAmount, $stripePaymentIntentId, $stripeFee, $paidAt ?? now(), $lateFee));

        rescue(fn () => PushAlerts::invoicePaid($this, $baseAmount, $recordedBy), report: true);

        if ($sendReceipt) {
            SendPaymentReceiptJob::dispatch($payment->id);
        }

        return $payment;
    }

    private function writePayment(string $method, float $baseAmount, float $surchargeAmount, ?string $stripePaymentIntentId, ?float $stripeFee, Carbon $paidAt, float $lateFee): Payment
    {
        $payment = $this->payments()->create([
            'method' => $method,
            'amount' => $baseAmount,
            'surcharge_amount' => $surchargeAmount,
            'late_fee' => $lateFee,
            'stripe_fee' => $stripeFee,
            'stripe_payment_intent_id' => $stripePaymentIntentId,
            'paid_at' => $paidAt,
        ]);
        $this->unsetRelation('payments');
        $paidInFull = $this->isPaidInFull();
        if ($paidInFull) {
            $this->update(['status' => 'paid']);
        }

        // The amount received includes any sales tax; the tax is noted
        // apart, since it's owed to the state rather than earned. Part of
        // the total carries its share of the tax and the taxable sales. A
        // cost recovery (Shared Costs) isn't income: no income record.
        $total = $this->total();
        $share = $total > 0 ? min(1, $baseAmount / $total) : 1;
        $this->recoversCosts() || Transaction::create([
            'type' => 'income',
            'amount' => $baseAmount,
            'tax_amount' => min(round($this->taxAmount() * $share, 2), $baseAmount),
            'taxable_amount' => round($this->taxableSubtotal() * $share, 2),
            'category' => Transaction::CLIENT_INVOICE,
            'occurred_on' => $paidAt,
            'invoice_id' => $this->id,
            'payment_id' => $payment->id,
            'project_id' => $this->project_id,
        ]);

        if ($paidInFull) {
            $this->expenses()->update(['billing_status' => 'billed_and_paid']);
        }

        return $payment;
    }

    // Whether it bills costs on at cost (its category posts to an expense
    // account, as Shared Costs does): its payments reduce those costs
    // rather than count as income.
    // (Looked up afresh: the category it always loads has only its name.)
    public function recoversCosts(): bool
    {
        return InvoiceCategory::recoversCosts($this->category_id);
    }

    // Its payments cover the total (to the cent).
    public function isPaidInFull(): bool
    {
        return $this->remainingBalance() < 0.005;
    }
}
