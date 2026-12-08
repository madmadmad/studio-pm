<?php

namespace App\Services;

use App\Exceptions\LedgerException;
use App\Models\Account;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\ExpenseRule;
use App\Models\PlaidDismissal;
use App\Models\PlaidItem;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// Brings a connected bank's charges into the expense list. Each posted
// charge becomes an unbilled, non-billable expense ("Chase ••4521" as its
// source). A refund or credit to a credit card (a vendor giving back sales
// tax, a return) comes in too, as a negative expense in the category of
// that vendor's last charge, so it comes back off the same cost. Other
// money coming in (deposits) and transfers/card payments are left out, as
// are pending charges until they post. Plaid's changes
// and removals are applied to expenses still unbilled; a charge deleted
// from the list is remembered and never imported again.
class PlaidSync
{
    // How far apart a hand-entered expense and the bank's charge can be dated
    // and still be the same thing (a receipt dated the day of purchase, the
    // charge posting a few days later).
    private const MATCH_DAYS = 5;

    // Plaid categories that aren't spending.
    private const SKIPPED_CATEGORIES = ['INCOME', 'TRANSFER_IN', 'TRANSFER_OUT', 'LOAN_PAYMENTS'];

    // A first guess at the expense category, from Plaid's -- matched to
    // ours by name, so it's only set where that category exists.
    private const CATEGORY_GUESSES = [
        'GENERAL_MERCHANDISE_OFFICE_SUPPLIES' => 'Other Office Expenses',
        'GENERAL_MERCHANDISE_ELECTRONICS' => 'Electronics & Furniture',
        'TRAVEL_FLIGHTS' => 'Flights, Taxi & Transportation',
        'TRAVEL_TAXIS_AND_RIDE_SHARES' => 'Flights, Taxi & Transportation',
        'TRAVEL_LODGING' => 'Hotel & Accommodation',
        'TRAVEL' => 'Other Travel Expenses',
        'TRANSPORTATION_GAS' => 'Gas & Fuel',
        'TRANSPORTATION' => 'Flights, Taxi & Transportation',
    ];

    public function __construct(private PlaidClient $plaid) {}

    /**
     * @return array{added: int, updated: int, removed: int, matched: int}
     */
    public function sync(PlaidItem $item): array
    {
        try {
            [$added, $modified, $removed, $accounts, $cursor] = $this->fetch($item);
        } catch (RequestException $e) {
            $item->update(['last_error' => PlaidClient::errorCode($e) ?? 'SYNC_FAILED']);
            throw $e;
        }

        $counts = DB::transaction(function () use ($item, $added, $modified, $removed, $accounts, $cursor) {
            $item->update([
                'accounts' => collect($accounts)->mapWithKeys(fn ($a) => [$a['account_id'] => ['name' => $a['name'], 'mask' => $a['mask'] ?? null, 'type' => $a['type'] ?? null]])->all() ?: $item->accounts,
                'cursor' => $cursor,
                'last_synced_at' => now(),
                'last_error' => null,
            ]);

            $dismissed = PlaidDismissal::whereIn('transaction_id', collect($added)->pluck('transaction_id'))->pluck('transaction_id')->flip();
            $counts = ['added' => 0, 'updated' => 0, 'removed' => 0, 'matched' => 0];

            foreach ($added as $t) {
                if ($dismissed->has($t['transaction_id']) || ! $this->isExpense($t, $item) || $this->beforeStart($t, $item)) {
                    continue;
                }
                $expense = Expense::firstOrNew(['plaid_transaction_id' => $t['transaction_id']]);
                if ($expense->exists) {
                    continue;
                }
                // Already entered by hand: that expense is this charge. It
                // stays the team's (see `plaid_matched` below).
                if ($entered = $this->enteredByHand($t, $item)) {
                    $entered->forceFill(['plaid_transaction_id' => $t['transaction_id'], 'plaid_matched' => true])->saveQuietly();
                    $counts['matched']++;

                    continue;
                }
                // A rule for it (Expenses → Rules): dismissed, or sorted as
                // it comes in. Charges only; a refund follows the vendor's
                // last charge.
                $rule = $t['amount'] > 0 ? ExpenseRule::for($t['name'] ?? '', $t['merchant_name'] ?? '') : null;
                if ($rule?->dismiss) {
                    PlaidDismissal::firstOrCreate(['transaction_id' => $t['transaction_id']]);

                    continue;
                }
                $expense->fill([
                    'name' => $t['merchant_name'] ?: $t['name'],
                    'amount' => $t['amount'],
                    'currency' => $t['iso_currency_code'] ?? 'USD',
                    'date' => $t['date'],
                    'category_id' => $t['amount'] < 0 ? $this->refundCategory($t) : $this->guessCategory($t),
                    'is_billable' => false,
                    'billing_status' => 'unbilled',
                    'source_label' => $item->sourceLabel($t['account_id'] ?? null),
                ]);
                $rule?->applyTo($expense);
                $expense->save();
                $counts['added']++;
            }

            foreach ($modified as $t) {
                $expense = Expense::where('plaid_transaction_id', $t['transaction_id'])->where('billing_status', 'unbilled')->first();
                if (! $expense) {
                    continue;
                }
                // One the team entered: the bank's changes never touch it.
                if ($expense->plaid_matched) {
                    continue;
                }
                if (! $this->isExpense($t, $item)) {
                    $counts['removed'] += (int) $this->unlessLocked($expense, fn () => $expense->delete());

                    continue;
                }
                $counts['updated'] += (int) $this->unlessLocked($expense, fn () => $expense->update(['amount' => $t['amount'], 'date' => $t['date']]));
            }

            // One by one, not a bulk delete, so each is reversed out of the
            // ledger.
            // One the team entered is only unlinked, never deleted.
            Expense::whereIn('plaid_transaction_id', collect($removed)->pluck('transaction_id'))
                ->where('plaid_matched', true)
                ->each(fn (Expense $expense) => $expense->forceFill(['plaid_transaction_id' => null, 'plaid_matched' => false])->saveQuietly());
            Expense::whereIn('plaid_transaction_id', collect($removed)->pluck('transaction_id'))
                ->where('billing_status', 'unbilled')
                ->get()
                ->each(function (Expense $expense) use (&$counts) {
                    $counts['removed'] += (int) $this->unlessLocked($expense, fn () => $expense->delete());
                });

            return $counts;
        });

        return $counts;
    }

    // Every page since the saved cursor. If the bank's data changes mid-way
    // Plaid asks for the whole run again from the start.
    private function fetch(PlaidItem $item): array
    {
        for ($attempt = 0; ; $attempt++) {
            $added = $modified = $removed = $accounts = [];
            $cursor = $item->cursor;
            try {
                do {
                    $page = $this->plaid->syncTransactions($item->access_token, $cursor);
                    array_push($added, ...$page['added']);
                    array_push($modified, ...$page['modified']);
                    array_push($removed, ...$page['removed']);
                    $accounts = $page['accounts'] ?? $accounts;
                    $cursor = $page['next_cursor'];
                } while ($page['has_more']);

                return [$added, $modified, $removed, $accounts, $cursor];
            } catch (RequestException $e) {
                if ($attempt < 2 && PlaidClient::errorCode($e) === 'TRANSACTIONS_SYNC_MUTATION_DURING_PAGINATION') {
                    continue;
                }
                throw $e;
            }
        }
    }

    // Posted, and spending: money out (Plaid's amounts are positive for
    // it), or a refund or credit to a credit card.
    // Before the bank's start date: that history came over from Bonsai.
    private function beforeStart(array $t, PlaidItem $item): bool
    {
        return $item->import_from && $t['date'] < $item->import_from->toDateString();
    }

    // The expense someone already entered for this charge: not from a bank
    // feed, the same amount, dated within MATCH_DAYS of it. An exact name
    // match wins, then the closest date, so two same-amount charges a week
    // apart each find their own.
    // Only an expense on the card (the account bank charges post to), and
    // none dated before the bank's start date: that history came from Bonsai
    // with its own charges, which the feed never brings in, so one of them
    // can't be this charge. (A Dec 4 Google Ads $500 was taken for the
    // Nov 30 one, and went missing.)
    private function enteredByHand(array $t, PlaidItem $item): ?Expense
    {
        $date = Carbon::parse($t['date']);
        $name = strtolower((string) ($t['merchant_name'] ?: $t['name']));
        $from = $date->copy()->subDays(self::MATCH_DAYS);
        if ($item->import_from && $from->lt($item->import_from)) {
            $from = $item->import_from->copy();
        }
        $card = Account::forKey('capital_one_card')?->id;

        return Expense::whereNull('plaid_transaction_id')
            ->where('amount', round((float) $t['amount'], 2))
            ->whereBetween('date', [$from->toDateString(), $date->copy()->addDays(self::MATCH_DAYS)->toDateString()])
            ->where(fn ($q) => $q->whereNull('paid_from_account_id')->orWhere('paid_from_account_id', $card))
            ->get()
            ->sortBy(fn (Expense $e) => [strtolower($e->name) === $name ? 0 : 1, abs($e->date->diffInDays($date))])
            ->first();
    }

    private function isExpense(array $t, PlaidItem $item): bool
    {
        if (! empty($t['pending']) || in_array($t['personal_finance_category']['primary'] ?? null, self::SKIPPED_CATEGORIES, true)) {
            return false;
        }

        return (float) $t['amount'] > 0
            || ((float) $t['amount'] < 0 && ($item->accounts[$t['account_id'] ?? '']['type'] ?? null) === 'credit');
    }

    // A refund goes where that vendor's charges go: the category of their
    // latest charge, if it has one.
    private function refundCategory(array $t): ?int
    {
        return Expense::where('name', $t['merchant_name'] ?: $t['name'])->where('amount', '>', 0)->whereNotNull('category_id')
            ->latest('date')->value('category_id');
    }

    private function guessCategory(array $t): ?int
    {
        $plaid = $t['personal_finance_category'] ?? [];
        $name = self::CATEGORY_GUESSES[$plaid['detailed'] ?? ''] ?? self::CATEGORY_GUESSES[$plaid['primary'] ?? ''] ?? null;

        return $name ? ExpenseCategory::whereRaw('lower(name) = ?', [strtolower($name)])->value('id') : null;
    }

    // Applies a bank's change to an expense, unless the books are locked
    // for its date -- then the expense stays as it was, and it's logged
    // for a person to sort out. True when the change was made.
    private function unlessLocked(Expense $expense, callable $change): bool
    {
        try {
            $change();

            return true;
        } catch (LedgerException $e) {
            Log::warning("Plaid change to expense #{$expense->id} skipped: {$e->getMessage()}");

            return false;
        }
    }
}
