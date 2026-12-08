<?php

namespace App\Services\Vendors;

use App\Models\Account;
use App\Models\Expense;
use App\Models\Vendor;
use Illuminate\Support\Collection;

// A year's payments to each vendor, for the CPA's 1099s. Only what was
// paid from checking (check or ACH) counts: a card payment is reported by
// the card company on its own 1099-K. Payroll isn't an expense to a
// vendor (employees get W-2s), so it never shows here.
class Vendors1099Report
{
    public function __construct(public readonly int $year) {}

    public function threshold(): int
    {
        return Vendor::threshold($this->year);
    }

    // Every vendor paid in the year, or marked for a 1099: what went out
    // by check/ACH and by card, and whether it needs a 1099 (marked and at
    // the threshold), is missing its W-9, or might need one (not marked,
    // but paid that much by check).
    public function rows(): Collection
    {
        $checking = Account::forKey('checking')->id;
        $card = Account::forKey('capital_one_card')->id;
        $paid = $this->expenses()
            ->whereNotNull('vendor_id')
            ->get(['vendor_id', 'amount', 'paid_from_account_id'])
            ->groupBy('vendor_id');
        $cents = fn (?Collection $expenses, int $account) => (int) round(100 * ($expenses ?? collect())->where('paid_from_account_id', $account)->sum('amount'));
        $threshold = $this->threshold() * 100;

        return Vendor::orderBy('name')->get()
            ->map(function (Vendor $vendor) use ($paid, $cents, $checking, $card, $threshold) {
                $expenses = $paid->get($vendor->id);
                $bank = $cents($expenses, $checking);
                $over = $bank >= $threshold;

                return [
                    'id' => $vendor->id,
                    'name' => $vendor->name,
                    'legal_name' => $vendor->legal_name,
                    'email' => $vendor->email,
                    'address' => $vendor->address,
                    'is_1099' => $vendor->is_1099,
                    'form_1099' => $vendor->form_1099,
                    'has_w9' => $vendor->has_w9,
                    'notes' => $vendor->notes,
                    'expense_count' => $expenses?->count() ?? 0,
                    'checking_cents' => $bank,
                    'card_cents' => $cents($expenses, $card),
                    'needs_1099' => $vendor->is_1099 && $over,
                    'missing_w9' => $vendor->is_1099 && $over && ! $vendor->has_w9,
                    'review' => ! $vendor->is_1099 && $over,
                ];
            })
            ->values();
    }

    // Paid from checking in the year with no vendor: names to add to the
    // list, largest first.
    public function unassigned(int $limit = 25): Collection
    {
        return $this->expenses()
            ->whereNull('vendor_id')
            ->where('paid_from_account_id', Account::forKey('checking')->id)
            ->get(['name', 'amount'])
            ->groupBy(fn (Expense $e) => mb_strtolower(trim($e->name)))
            ->map(fn (Collection $group) => [
                'name' => $group->first()->name,
                'count' => $group->count(),
                'checking_cents' => (int) round(100 * $group->sum('amount')),
            ])
            ->filter(fn (array $row) => $row['checking_cents'] > 0)
            ->sortByDesc('checking_cents')
            ->take($limit)
            ->values();
    }

    // For the CPA: the 1099 vendors paid by check or ACH in the year.
    public function csvRows(): array
    {
        $rows = [['Vendor', 'Legal name', 'Form', 'Address', 'Email', 'W-9 on file', 'Paid by check/ACH', 'Paid by card (not on a 1099)', 'At or over $'.number_format($this->threshold())]];
        foreach ($this->rows()->filter(fn (array $r) => $r['is_1099'] && $r['checking_cents'] > 0) as $r) {
            $rows[] = [
                $r['name'], $r['legal_name'] ?: $r['name'], Vendor::FORMS[$r['form_1099']] ?? '', $r['address'] ?? '', $r['email'] ?? '',
                $r['has_w9'] ? 'Yes' : 'No', number_format($r['checking_cents'] / 100, 2, '.', ''), number_format($r['card_cents'] / 100, 2, '.', ''),
                $r['needs_1099'] ? 'Yes' : 'No',
            ];
        }

        return $rows;
    }

    private function expenses()
    {
        return Expense::whereBetween('date', ["{$this->year}-01-01", "{$this->year}-12-31"]);
    }
}
