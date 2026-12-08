<?php

namespace App\Http\Controllers;

use App\Exceptions\LedgerException;
use App\Models\Expense;
use App\Models\ExpenseRule;
use Illuminate\Http\Request;

// The bank feed's rules (Expenses → Rules). Saving one also applies it to
// the bank charges already in that are still uncategorized and unbilled.
class ExpenseRuleController extends Controller
{
    public function index()
    {
        return ExpenseRule::orderBy('match')->get();
    }

    public function store(Request $request)
    {
        $rule = ExpenseRule::create($this->validated($request));

        return ['rule' => $rule, 'applied' => $this->applyToWaiting($rule)];
    }

    public function update(Request $request, ExpenseRule $expenseRule)
    {
        $expenseRule->update($this->validated($request));

        return ['rule' => $expenseRule, 'applied' => $this->applyToWaiting($expenseRule)];
    }

    public function destroy(ExpenseRule $expenseRule)
    {
        $expenseRule->delete();

        return response()->noContent();
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'match' => ['required', 'string', 'max:100'],
            'name' => ['nullable', 'string', 'max:255'],
            'category_id' => ['nullable', 'exists:expense_categories,id'],
            'project_id' => ['nullable', 'exists:projects,id'],
            'vendor_id' => ['nullable', 'exists:vendors,id'],
            'is_billable' => ['boolean'],
            'dismiss' => ['boolean'],
        ]);
        $data['match'] = trim($data['match']);
        $data['is_billable'] = ($data['is_billable'] ?? false) && ! empty($data['project_id']);

        return $data;
    }

    // Bank charges it covers that nobody has sorted yet: from the feed (not
    // matched to one entered by hand), unbilled, uncategorized, and this
    // rule is the one that wins for them. A dismiss rule only acts on
    // charges still to come.
    private function applyToWaiting(ExpenseRule $rule): int
    {
        if ($rule->dismiss) {
            return 0;
        }

        return Expense::whereNotNull('plaid_transaction_id')
            ->where('plaid_matched', false)
            ->where('billing_status', 'unbilled')
            ->whereNull('category_id')
            ->get()
            ->filter(fn (Expense $expense) => ExpenseRule::for($expense->name)?->is($rule))
            ->reduce(function (int $count, Expense $expense) use ($rule) {
                try {
                    $rule->applyTo($expense)->save();

                    return $count + 1;
                } catch (LedgerException) {
                    return $count;
                }
            }, 0);
    }
}
