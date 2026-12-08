<?php

namespace App\Http\Controllers;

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

        return ['rule' => $rule, 'applied' => $rule->applyToWaiting()];
    }

    public function update(Request $request, ExpenseRule $expenseRule)
    {
        $expenseRule->update($this->validated($request));

        return ['rule' => $expenseRule, 'applied' => $expenseRule->applyToWaiting()];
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
}
