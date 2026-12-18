<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\Payment;
use App\Support\MonthWindow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

// The Invoices page's list, worked out on the server so the browser gets
// only what it shows: filtered by status, category and search, and -- for
// the long views (All, Paid) -- a window of whole months, newest first,
// that "Show earlier months" widens three at a time. The short, actionable
// views (Draft, Outstanding, Overdue) always list everything, and so does
// Repeating: one row per repeating invoice (the one holding the repeat),
// soonest next first -- a draft's next is its own issue date. The figures across the top are over every
// invoice, whatever's listed.
class InvoiceList
{
    public const STATUSES = ['all', 'draft', 'outstanding', 'overdue', 'paid', 'repeating'];

    // The views that list everything rather than a window of months.
    public const UNWINDOWED = ['draft', 'outstanding', 'overdue', 'repeating'];

    public string $status;

    public string $search;

    // 'all', 'project' (no category: project work), or a category id.
    public string $category;

    public int $months;

    // 'all', or 'bonsai' (imported from Bonsai) -- for tracking them while
    // Bonsai still collects some. Temporary, for the launch (Dec 2026).
    public string $source;

    // All only: 'this_month' (the default) lists invoices issued up to the
    // end of this month, so the year of scheduled ones ahead don't push
    // this month off the first screen; 'all' lists those too.
    public string $from;

    public function __construct(array $filters = [])
    {
        $this->status = in_array($filters['status'] ?? null, self::STATUSES, true) ? $filters['status'] : 'all';
        $this->search = trim((string) ($filters['q'] ?? ''));
        $this->category = (string) ($filters['category'] ?? 'all');
        $this->months = MonthWindow::months($filters['months'] ?? MonthWindow::STEP);
        $this->source = ($filters['source'] ?? null) === 'bonsai' ? 'bonsai' : 'all';
        $this->from = ($filters['from'] ?? null) === 'all' ? 'all' : 'this_month';
    }

    public static function fromRequest(Request $request): self
    {
        return new self($request->only(['status', 'q', 'category', 'months', 'source', 'from']));
    }

    public function startsThisMonth(): bool
    {
        return $this->status === 'all' && $this->from === 'this_month';
    }

    // The first day of next month, the firm's (Eastern): This month lists
    // what's issued before it. (A date compared as "before the 1st", not
    // "on or before the 31st", whether it's stored with a time or not.)
    public static function nextMonthStart(): string
    {
        return Carbon::now('America/New_York')->startOfMonth()->addMonthNoOverflow()->toDateString();
    }

    public function windowed(): bool
    {
        return ! in_array($this->status, self::UNWINDOWED, true);
    }

    // Today, the firm's (Eastern) -- an invoice is overdue the day after
    // it's due there, wherever the server is.
    public static function today(): string
    {
        return Carbon::now('America/New_York')->toDateString();
    }

    // The invoices matching the filters, before any window -- only where
    // clauses, so it can be counted, grouped or loaded. `$upToThisMonth`
    // false leaves out the This month cut (to count what it hides).
    public function filtered(bool $upToThisMonth = true): Builder
    {
        $query = Invoice::query();

        if ($upToThisMonth && $this->startsThisMonth()) {
            $query->where(fn (Builder $q) => $q->whereNull('issued_on')->orWhere('issued_on', '<', self::nextMonthStart()));
        }

        match ($this->status) {
            // Drafts include the ones with a send scheduled.
            'draft' => $query->where('status', 'draft'),
            'outstanding' => $query->where('status', 'sent'),
            'overdue' => $query->where('status', 'sent')->whereNotNull('due_on')->where('due_on', '<', self::today()),
            'paid' => $query->where('status', 'paid'),
            // The invoices holding a repeat; their copies are ordinary invoices.
            'repeating' => $query->whereNotNull('repeat'),
            default => null,
        };

        if ($this->category === 'project') {
            $query->whereNull('category_id');
        } elseif ($this->category !== 'all' && ctype_digit($this->category)) {
            $query->where('category_id', (int) $this->category);
        }

        if ($this->source === 'bonsai') {
            $query->where('from_bonsai', true);
        }

        // The invoice number, client or project, as the search box says.
        if ($this->search !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $this->search).'%';
            $query->where(fn (Builder $q) => $q
                ->where('invoice_number', 'like', $like)
                ->orWhereHas('company', fn (Builder $c) => $c->where('name', 'like', $like))
                ->orWhereHas('project', fn (Builder $p) => $p->where('name', 'like', $like)));
        }

        return $query;
    }

    // What the page lists, and whether earlier months are left to show
    // (App\Support\MonthWindow: whole months, so a divider's totals add up).
    public function page(): array
    {
        $query = $this->filtered()
            ->with(['items', 'company', 'project:id,name', 'payments:id,invoice_id,amount,paid_at', 'refunds:id,invoice_id,amount'])
            // A copy's series, for its repeat icon.
            ->with('repeatedFrom:id,invoice_number,repeat,next_repeat_on')
            ->withExists(['invoiceSends as has_pending_scheduled_send' => fn ($q) => $q->where('type', 'email')->where('status', 'scheduled')])
            // Soonest first: a draft goes out first on its issue date.
            ->when($this->status === 'repeating', fn (Builder $q) => $q->orderByRaw("case when status = 'draft' then issued_on else next_repeat_on end"))
            ->orderByDesc('issued_on')
            ->orderByDesc('invoice_number');

        $hasEarlier = $this->windowed()
            && MonthWindow::apply($query, $this->filtered(), 'issued_on', $this->months);

        return [
            'invoices' => $query->get(),
            'hasEarlier' => $hasEarlier,
            // What This month is hiding: invoices issued after it.
            'later' => $this->startsThisMonth()
                ? $this->filtered(upToThisMonth: false)->where('issued_on', '>=', self::nextMonthStart())->count()
                : 0,
        ];
    }

    // The figures across the top, over every invoice: what's owed (sent
    // and unpaid, overdue included), what's overdue, and this month's
    // payments and sends -- each a count and an amount. Months are the
    // firm's (Eastern), as the page always showed them.
    public static function metrics(): array
    {
        $now = Carbon::now('America/New_York');
        $today = $now->toDateString();
        $figure = fn ($list, callable $amount) => ['count' => $list->count(), 'amount' => round($list->sum($amount), 2)];
        $owed = fn (Invoice $invoice) => $invoice->total();

        $unpaid = Invoice::where('status', 'sent')->with('items')->get();
        $overdue = $unpaid->filter(fn (Invoice $i) => $i->due_on && $i->due_on->toDateString() < $today);

        // Payments are stored in the app's time (Eastern); sends in UTC.
        $start = $now->copy()->startOfMonth();
        $end = $now->copy()->endOfMonth();
        $payments = Payment::whereNotNull('invoice_id')->whereBetween('paid_at', [$start, $end])->get();
        $sent = Invoice::with('items')
            ->whereBetween('sent_at', [$start->copy()->utc()->format('Y-m-d H:i:s'), $end->copy()->utc()->format('Y-m-d H:i:s')])
            ->get();

        return [
            'outstanding' => $figure($unpaid, $owed),
            'overdue' => $figure($overdue, $owed),
            'paid' => $figure($payments, fn (Payment $p) => (float) $p->amount),
            'sent' => $figure($sent, $owed),
        ];
    }

    // The filters as the page's address carries them -- defaults left out.
    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'q' => $this->search,
            'category' => $this->category,
            'months' => $this->months,
            'source' => $this->source,
            'from' => $this->from,
        ];
    }
}
