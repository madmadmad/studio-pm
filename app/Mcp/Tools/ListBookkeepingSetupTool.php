<?php

namespace App\Mcp\Tools;

use App\Models\Account;
use App\Models\ExpenseCategory;
use App\Models\ExpenseRule;
use App\Models\Vendor;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_bookkeeping_setup')]
#[Title('List expense categories, vendors, rules and accounts')]
#[Description('The IDs the bookkeeping tools take: expense categories, vendors (and which get a 1099), the bank-charge rules, the accounts an expense can be paid from, and — with the Bookkeeping permission — the chart of accounts (each with its system key, e.g. checking, capital_one_card, payroll_clearing). Look here before changing an expense, adding a rule or drafting a journal entry. Needs the Expenses permission.')]
#[IsReadOnly]
#[IsIdempotent]
class ListBookkeepingSetupTool extends StudioTool
{
    protected ?string $permission = 'expenses';

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->actor($request);
        $this->requirePermission($user, 'expenses');

        return Response::structured([
            'expense_categories' => ExpenseCategory::orderBy('name')->get(['id', 'name'])->all(),
            'vendors' => Vendor::orderBy('name')->get()->map(fn (Vendor $v) => [
                'id' => $v->id, 'name' => $v->name, 'legal_name' => $v->legal_name, 'gets_1099' => $v->is_1099,
                'form_1099' => Vendor::FORMS[$v->form_1099] ?? null, 'w9_on_file' => $v->has_w9,
            ])->all(),
            'rules' => ExpenseRule::with('category:id,name', 'project:id,name')->orderBy('match')->get()->map(fn (ExpenseRule $r) => [
                'id' => $r->id, 'when_name_contains' => $r->match, 'dismiss' => $r->dismiss, 'rename_to' => $r->name,
                'category' => $r->category?->only('id', 'name'), 'project' => $r->project?->only('id', 'name'),
                'vendor_id' => $r->vendor_id, 'billable' => $r->is_billable,
            ])->all(),
            'paid_from_accounts' => Account::active()->whereIn('system_key', ['checking', 'capital_one_card'])->get(['id', 'name', 'system_key'])->all(),
            'chart_of_accounts' => $user->hasPermission('bookkeeping')
                ? Account::orderBy('code')->get(['id', 'code', 'name', 'type', 'system_key', 'is_active'])->all()
                : null,
            'urls' => ['expenses' => $this->link('/expenses'), 'vendors' => $this->link('/expenses/vendors'), 'journal' => $this->link('/bookkeeping/journal')],
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
