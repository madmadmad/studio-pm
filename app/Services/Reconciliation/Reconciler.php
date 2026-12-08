<?php

namespace App\Services\Reconciliation;

use App\Exceptions\LedgerException;
use App\Models\Account;
use App\Models\BankReconciliation;
use App\Models\Expense;
use App\Models\JournalLine;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Ledger;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

// Monthly bank and card reconciliation (CPA review, Oct 2026). A
// statement's PDF is uploaded (Statements\BankStatement reads its date,
// balances and transactions), or its end date and ending balance are
// entered and, optionally, its CSV export uploaded; the account's ledger
// lines up to that date
// that no finished statement covers are ticked off as cleared -- the
// export's rows ticking their matches -- until what's cleared, added to
// where the last statement ended, comes to the statement's ending balance.
// Then it's finished, and its lines are fixed (Ledger refuses to reverse
// them) until it's undone.
//
// Balances and amounts are as the statement shows them: positive is money
// in checking, or owed on the card. A ledger line's change to the account
// (debit positive) is turned to that by sign().
class Reconciler
{
    // The accounts reconciled each month.
    public const ACCOUNTS = ['checking', 'capital_one_card'];

    // How far apart a statement row and its ledger line can be dated.
    public const MATCH_DAYS = 10;

    public function __construct(private Ledger $ledger) {}

    // +1 for checking (a debit adds to it), -1 for the card (a credit is
    // more owed).
    public static function sign(Account $account): int
    {
        return $account->isDebitNormal() ? 1 : -1;
    }

    // What the finished statements say the account holds: where the next
    // one starts.
    public function clearedBalance(Account $account): int
    {
        $net = (int) JournalLine::where('account_id', $account->id)
            ->whereHas('bankReconciliation', fn ($q) => $q->whereNotNull('completed_at'))
            ->selectRaw('coalesce(sum(debit_cents), 0) - coalesce(sum(credit_cents), 0) as net')
            ->value('net');

        return self::sign($account) * $net;
    }

    public function latestCompleted(Account $account): ?BankReconciliation
    {
        return BankReconciliation::where('account_id', $account->id)->whereNotNull('completed_at')->latest('statement_date')->latest('id')->first();
    }

    public function open(Account $account): ?BankReconciliation
    {
        return BankReconciliation::where('account_id', $account->id)->whereNull('completed_at')->first();
    }

    /**
     * @param  list<array{date: string, cents: int, description: string}>|null  $statementRows  the statement's transactions (StatementMatch::rows, or a BankStatement's)
     * @param  array<string, mixed>  $extra  from a PDF: the file, the bank's beginning balance and daily balances
     */
    public function start(Account $account, string $statementDate, int $endingCents, ?array $statementRows, User $by, array $extra = []): BankReconciliation
    {
        if ($this->open($account)) {
            throw new LedgerException("A reconciliation for {$account->name} is already in progress. Finish or cancel it first.");
        }
        $last = $this->latestCompleted($account);
        if ($last && $statementDate <= $last->statement_date->toDateString()) {
            throw new LedgerException("{$account->name} is reconciled through {$last->statement_date->format('M j, Y')}. Pick a later statement date.");
        }

        $rows = null;
        if ($statementRows !== null) {
            $from = $last?->statement_date->copy()->addDay()->toDateString();
            // An export can run past the statement either way; a statement's
            // own rows are all on it (a card charge made just before the
            // cycle began, posted in it, included).
            $whole = (bool) ($extra['whole_statement'] ?? false);
            $rows = collect($statementRows)
                // Not yet posted ("… (Pending)") isn't on a statement.
                ->filter(fn (array $r) => $r['cents'] !== 0 && ($whole || ($r['date'] <= $statementDate && (! $from || $r['date'] >= $from))) && ! str_contains($r['description'], '(Pending)'))
                ->map(fn (array $r) => ['date' => $r['date'], 'cents' => $r['cents'], 'description' => $r['description'], 'line_id' => null])
                ->values()->all();
        }

        $reconciliation = BankReconciliation::create([
            'account_id' => $account->id,
            'statement_date' => $statementDate,
            'starting_balance_cents' => $this->clearedBalance($account),
            'statement_ending_balance_cents' => $endingCents,
            'statement_rows' => $rows,
            'created_by' => $by->id,
        ] + collect($extra)->only(['statement_file_path', 'statement_file_name', 'statement_beginning_cents', 'statement_balances'])->all());
        $this->autoMatch($reconciliation);

        return $reconciliation->fresh();
    }

    // The account's lines a statement can clear: up to its date, not on a
    // finished statement. Oldest first.
    public function candidates(BankReconciliation $r): Collection
    {
        return JournalLine::query()
            ->with('entry')
            ->where('account_id', $r->account_id)
            ->where(fn ($q) => $q->whereNull('bank_reconciliation_id')->orWhere('bank_reconciliation_id', $r->id))
            ->whereHas('entry', fn ($q) => $q->whereDate('entry_date', '<=', $r->statement_date))
            ->get()
            ->sortBy(fn (JournalLine $line) => $line->entry->entry_date->toDateString().sprintf('%010d', $line->id))
            ->values();
    }

    // The most lines one statement row (a deposit of several checks, a
    // Bonsai payout of several invoices) is matched to as a group.
    public const MAX_GROUP = 6;

    // First, an entry that was undone and its reversal are ticked together:
    // they net to nothing and the bank never saw either (a payment reposted
    // when its invoice moved to Shared Costs, say). Then each export row
    // ticks the line for the same amount, the closest date first, within
    // MATCH_DAYS; and a row nothing matches on its own ticks the lines that
    // add up to it (all one way, within MATCH_DAYS) -- only when exactly one
    // such group does, else it's left to tick by hand.
    public function autoMatch(BankReconciliation $r): void
    {
        $rows = $r->statement_rows;
        $candidates = $this->candidates($r);

        DB::transaction(function () use ($r, &$rows, $candidates) {
            $paired = $this->tickReversedPairs($r, $candidates->whereNull('bank_reconciliation_id'));
            if (! $rows) {
                return;
            }

            $taken = collect($rows)->flatMap(fn (array $row) => $row['line_ids'] ?? [$row['line_id']])->filter()->all();
            $free = $candidates->filter(fn (JournalLine $line) => ! in_array($line->id, $taken, true) && ! in_array($line->id, $paired, true))->all();

            foreach ($rows as $i => $row) {
                if ($row['line_id']) {
                    continue;
                }
                $best = null;
                foreach ($free as $key => $line) {
                    $days = $this->daysApart($row, $line);
                    if ($line->debit_cents - $line->credit_cents === $row['cents'] && $days <= self::MATCH_DAYS && ($best === null || $days < $best[1])) {
                        $best = [$key, $days];
                    }
                }
                if ($best !== null) {
                    $line = $free[$best[0]];
                    unset($free[$best[0]]);
                    $rows[$i]['line_id'] = $line->id;
                    $line->update(['bank_reconciliation_id' => $r->id]);
                }
            }

            foreach ($rows as $i => $row) {
                if ($row['line_id']) {
                    continue;
                }
                $keys = $this->onlyGroupFor($row, $free);
                if ($keys === null) {
                    continue;
                }
                $ids = [];
                foreach ($keys as $key) {
                    $free[$key]->update(['bank_reconciliation_id' => $r->id]);
                    $ids[] = $free[$key]->id;
                    unset($free[$key]);
                }
                $rows[$i]['line_id'] = $ids[0];
                $rows[$i]['line_ids'] = $ids;
            }
            $r->update(['statement_rows' => $rows]);
        });
    }

    // Ticks each candidate whose entry was reversed by another candidate's
    // entry, and that one. Then a record reposted after an earlier
    // statement was finished (its category changed, say): the undo of the
    // line that statement cleared, and the record's new line for the same
    // amount, tick together -- they cancel, and the bank saw neither.
    // Returns their line ids.
    private function tickReversedPairs(BankReconciliation $r, Collection $lines): array
    {
        $byEntry = $lines->keyBy('journal_entry_id');
        $ids = [];
        $tick = function (JournalLine ...$pair) use ($r, &$ids) {
            foreach ($pair as $line) {
                $line->update(['bank_reconciliation_id' => $r->id]);
                $ids[] = $line->id;
            }
        };
        foreach ($lines as $line) {
            $original = $line->entry->reverses_entry_id ? $byEntry->get($line->entry->reverses_entry_id) : null;
            if ($original && $original->debit_cents - $original->credit_cents === $line->credit_cents - $line->debit_cents) {
                $tick($original, $line);
            }
        }

        foreach ($lines as $undo) {
            $entry = $undo->entry;
            if (! $entry->reverses_entry_id || ! $entry->source_type || in_array($undo->id, $ids, true)) {
                continue;
            }
            $cents = $undo->credit_cents - $undo->debit_cents; // what the undone line was
            $cleared = JournalLine::where('journal_entry_id', $entry->reverses_entry_id)->where('account_id', $undo->account_id)
                ->whereRaw('cast(debit_cents as signed) - cast(credit_cents as signed) = ?', [$cents])
                ->whereHas('bankReconciliation', fn ($q) => $q->whereNotNull('completed_at'))->exists();
            $repost = $cleared ? $lines->first(fn (JournalLine $l) => ! in_array($l->id, $ids, true)
                && $l->id !== $undo->id
                && ! $l->entry->reverses_entry_id
                && $l->entry->source_type === $entry->source_type && $l->entry->source_id === $entry->source_id
                && $l->entry->id > $entry->reverses_entry_id
                && $l->debit_cents - $l->credit_cents === $cents) : null;
            if ($repost) {
                $tick($undo, $repost);
            }
        }

        return $ids;
    }

    private function daysApart(array $row, JournalLine $line): int
    {
        return (int) abs(Carbon::parse($row['date'])->diffInDays($line->entry->entry_date));
    }

    // The keys of the only group of 2..MAX_GROUP free lines, all the row's
    // way and within MATCH_DAYS of it, that add up to it -- or null when
    // there's none, or more than one.
    private function onlyGroupFor(array $row, array $free): ?array
    {
        $target = $row['cents'];
        $pool = [];
        foreach ($free as $key => $line) {
            $cents = $line->debit_cents - $line->credit_cents;
            if ($cents !== 0 && ($cents > 0) === ($target > 0) && abs($cents) < abs($target) && $this->daysApart($row, $line) <= self::MATCH_DAYS) {
                $pool[] = [$key, abs($cents)];
            }
        }
        usort($pool, fn ($a, $b) => $b[1] <=> $a[1]);
        // What the lines from each position on add up to, to stop early.
        $rest = [count($pool) => 0];
        for ($i = count($pool) - 1; $i >= 0; $i--) {
            $rest[$i] = $rest[$i + 1] + $pool[$i][1];
        }

        $found = [];
        // A busy month can't stall it: past this many tries, it's left to
        // tick by hand.
        $budget = 100000;
        $search = function (int $from, int $left, array $picked) use (&$search, &$found, &$budget, $pool, $rest) {
            if (count($found) > 1 || $rest[$from] < $left || --$budget < 0) {
                return;
            }
            if ($left === 0) {
                if (count($picked) >= 2) {
                    $found[] = $picked;
                }

                return;
            }
            if (count($picked) === self::MAX_GROUP) {
                return;
            }
            for ($i = $from; $i < count($pool); $i++) {
                if ($pool[$i][1] <= $left) {
                    $search($i + 1, $left - $pool[$i][1], [...$picked, $pool[$i][0]]);
                }
            }
        };
        $search(0, abs($target), []);

        return count($found) === 1 && $budget >= 0 ? $found[0] : null;
    }

    public function toggle(BankReconciliation $r, JournalLine $line, bool $cleared): void
    {
        $this->assertOpen($r);
        if ($line->account_id !== $r->account_id || ! $this->candidates($r)->contains('id', $line->id)) {
            throw new LedgerException('That entry isn’t on this statement’s account and dates.');
        }
        $line->update(['bank_reconciliation_id' => $cleared ? $r->id : null]);
        // Ticked, it's on the statement after all.
        if ($cleared) {
            $this->markChecked($r, $line, false);
        }
    }

    // An entry looked at and found not on this statement (a payment the
    // bank hasn't deposited yet), marked so it isn't looked up again; or
    // that mark taken off. Only for this statement: next month it's looked
    // at afresh.
    public function check(BankReconciliation $r, JournalLine $line, bool $checked): void
    {
        $this->assertOpen($r);
        if (! $this->candidates($r)->contains('id', $line->id)) {
            throw new LedgerException('That entry isn’t on this statement’s account and dates.');
        }
        if ($checked && $line->bank_reconciliation_id === $r->id) {
            throw new LedgerException('That entry is ticked as on the statement. Untick it first.');
        }
        $this->markChecked($r, $line, $checked);
    }

    private function markChecked(BankReconciliation $r, JournalLine $line, bool $checked): void
    {
        $ids = collect($r->checked_line_ids ?? [])->reject(fn ($id) => $id === $line->id);
        if ($checked) {
            $ids->push($line->id);
        }
        $r->update(['checked_line_ids' => $ids->values()->all() ?: null]);
    }

    // [starting, cleared in, cleared out, cleared balance, ending, difference]
    // as the statement shows them.
    public function summary(BankReconciliation $r): array
    {
        $sign = self::sign($r->account);
        $cleared = JournalLine::where('bank_reconciliation_id', $r->id)->get()->map(fn (JournalLine $l) => $sign * ($l->debit_cents - $l->credit_cents));
        $balance = $r->starting_balance_cents + $cleared->sum();

        return [
            'starting_cents' => $r->starting_balance_cents,
            'increases_cents' => (int) $cleared->filter(fn ($c) => $c > 0)->sum(),
            'decreases_cents' => (int) -$cleared->filter(fn ($c) => $c < 0)->sum(),
            'cleared_balance_cents' => $balance,
            'ending_cents' => $r->statement_ending_balance_cents,
            'difference_cents' => $r->statement_ending_balance_cents - $balance,
        ];
    }

    // The first day the bank's balance (the statement's daily balances)
    // and the books' cleared balance part ways, or null when they never
    // do -- or there are no daily balances. Each cleared line counts on the
    // day the bank shows it (its matched row's date), else its own date.
    // Counted from what the bank says the month began with, so a start
    // that's already off (shown on its own) doesn't hide where this
    // month's trouble is.
    public function firstDayOff(BankReconciliation $r): ?array
    {
        $balances = $r->statement_balances;
        if (! $balances) {
            return null;
        }
        $sign = self::sign($r->account);
        $bankDates = [];
        foreach ($r->statement_rows ?? [] as $row) {
            foreach ($row['line_ids'] ?? array_filter([$row['line_id']]) as $id) {
                $bankDates[$id] = $row['date'];
            }
        }
        $cleared = JournalLine::with('entry')->where('bank_reconciliation_id', $r->id)->get()
            ->map(fn (JournalLine $l) => [
                'date' => $bankDates[$l->id] ?? $l->entry->entry_date->toDateString(),
                'cents' => $sign * ($l->debit_cents - $l->credit_cents),
            ]);

        ksort($balances);
        foreach ($balances as $date => $bank) {
            $books = ($r->statement_beginning_cents ?? $r->starting_balance_cents) + $cleared->where('date', '<=', $date)->sum('cents');
            if ($books !== $bank) {
                return ['date' => $date, 'bank_cents' => $bank, 'books_cents' => (int) $books];
            }
        }

        return null;
    }

    // A statement row the books don't have, added: a charge or a payment
    // out of checking as an expense, a credit to the card as money back, a
    // deposit into checking as other income. Uncategorized, to be sorted
    // on Expenses; its line is ticked.
    public function addMissing(BankReconciliation $r, int $rowIndex): void
    {
        $this->assertOpen($r);
        $rows = $r->statement_rows ?? [];
        $row = $rows[$rowIndex] ?? throw new LedgerException('That statement line isn’t on this reconciliation.');
        if ($row['line_id']) {
            throw new LedgerException('That statement line is already matched.');
        }

        $account = $r->account;
        $record = $account->system_key === 'checking' && $row['cents'] > 0
            ? Transaction::create([
                'type' => 'income', 'amount' => Money::fromCents($row['cents']), 'category' => 'Other income',
                'description' => $row['description'], 'occurred_on' => $row['date'], 'deposit_account_id' => $account->id,
            ])
            : Expense::create([
                'name' => $row['description'], 'amount' => Money::fromCents(-$row['cents']), 'date' => $row['date'],
                'is_billable' => false, 'billing_status' => 'unbilled', 'paid_from_account_id' => $account->id,
                'source_label' => 'Statement', 'notes' => "Added from the {$account->name} statement of {$r->statement_date->format('M j, Y')}.",
            ]);

        $line = $this->ledger->liveEntryFor($record)?->lines->firstWhere('account_id', $account->id)
            ?? throw new LedgerException('It was added, but didn’t post to the books. Check it on Expenses.');
        $line->update(['bank_reconciliation_id' => $r->id]);
        $rows[$rowIndex]['line_id'] = $line->id;
        $r->update(['statement_rows' => $rows]);
    }

    // Statement rows matched by hand to entries already in the books, when
    // the amounts only meet as a group: one deposit for several payments,
    // several checks for one payment. The rows and the lines must add up to
    // the same amount; the lines are ticked.
    public function linkRows(BankReconciliation $r, array $rowIndexes, array $lineIds): void
    {
        $this->assertOpen($r);
        $rows = $r->statement_rows ?? [];
        $rowIndexes = array_values(array_unique(array_map('intval', $rowIndexes)));
        $lineIds = array_values(array_unique(array_map('intval', $lineIds)));
        if ($rowIndexes === [] || $lineIds === []) {
            throw new LedgerException('Give at least one statement line and one entry line.');
        }
        foreach ($rowIndexes as $i) {
            if (! isset($rows[$i])) {
                throw new LedgerException('That statement line isn’t on this reconciliation.');
            }
            if ($rows[$i]['line_id']) {
                throw new LedgerException("The statement line “{$rows[$i]['description']}” is already matched.");
            }
        }
        $taken = collect($rows)->flatMap(fn (array $row) => $row['line_ids'] ?? [$row['line_id']])->filter()->all();
        $candidates = $this->candidates($r)->keyBy('id');
        $lines = collect($lineIds)->map(fn (int $id) => $candidates->get($id) ?? throw new LedgerException("Line #{$id} isn’t on this statement’s account and dates, or is on another statement."));
        if ($lines->contains(fn (JournalLine $line) => in_array($line->id, $taken, true))) {
            throw new LedgerException('One of those lines is already matched to another statement line.');
        }
        $rowCents = collect($rowIndexes)->sum(fn (int $i) => $rows[$i]['cents']);
        $lineCents = $lines->sum(fn (JournalLine $line) => $line->debit_cents - $line->credit_cents);
        if ($rowCents !== $lineCents) {
            throw new LedgerException(sprintf('The statement lines come to $%s but the entries come to $%s.', number_format($rowCents / 100, 2), number_format($lineCents / 100, 2)));
        }

        DB::transaction(function () use ($r, $rows, $rowIndexes, $lines, $lineIds) {
            foreach ($lines as $line) {
                $line->update(['bank_reconciliation_id' => $r->id]);
                $this->markChecked($r, $line, false);
            }
            foreach ($rowIndexes as $i) {
                $rows[$i]['line_id'] = $lineIds[0];
                if (count($lineIds) > 1) {
                    $rows[$i]['line_ids'] = $lineIds;
                }
            }
            $r->update(['statement_rows' => $rows]);
        });
    }

    public function finish(BankReconciliation $r, User $by): void
    {
        $this->assertOpen($r);
        $difference = $this->summary($r)['difference_cents'];
        if ($difference !== 0) {
            throw new LedgerException('It’s off by $'.number_format(abs($difference) / 100, 2).'. What’s cleared has to come to the statement’s ending balance.');
        }
        $r->update(['completed_at' => now(), 'completed_by' => $by->id]);
    }

    // The latest finished statement opened again, to fix; or one in
    // progress dropped, its ticks undone.
    public function reopen(BankReconciliation $r): void
    {
        if (! $r->isCompleted() || $this->latestCompleted($r->account)?->id !== $r->id || $this->open($r->account)) {
            throw new LedgerException('Only the latest finished statement can be reopened, and only while no other is in progress.');
        }
        $r->update(['completed_at' => null, 'completed_by' => null]);
    }

    public function cancel(BankReconciliation $r): void
    {
        $this->assertOpen($r);
        DB::transaction(function () use ($r) {
            JournalLine::where('bank_reconciliation_id', $r->id)->get()->each->update(['bank_reconciliation_id' => null]);
            $r->delete();
        });
        if ($r->statement_file_path) {
            Storage::disk(config('filesystems.private_disk'))->delete($r->statement_file_path);
        }
    }

    // Everything on the account through $date, as one finished statement --
    // for the history before monthly reconciling starts (the Bonsai import
    // already matched it to the statements). Refused unless the books come
    // to the statement's balance.
    public function reconcileThrough(Account $account, string $date, int $endingCents, ?User $by = null): BankReconciliation
    {
        return DB::transaction(function () use ($account, $date, $endingCents, $by) {
            $r = BankReconciliation::create([
                'account_id' => $account->id, 'statement_date' => $date,
                'starting_balance_cents' => $this->clearedBalance($account), 'statement_ending_balance_cents' => $endingCents,
                'created_by' => $by?->id,
            ]);
            $this->candidates($r)->each->update(['bank_reconciliation_id' => $r->id]);
            $difference = $this->summary($r)['difference_cents'];
            if ($difference !== 0) {
                throw new LedgerException("The books come to $".number_format(($endingCents - $difference) / 100, 2)." for {$account->name} on {$date}, not $".number_format($endingCents / 100, 2).'.');
            }
            $r->update(['completed_at' => now(), 'completed_by' => $by?->id]);

            return $r;
        });
    }

    private function assertOpen(BankReconciliation $r): void
    {
        if ($r->isCompleted()) {
            throw new LedgerException('This statement is finished. Reopen it to change it.');
        }
    }
}
