<?php

namespace App\Mcp\Tools;

use App\Exceptions\LedgerException;
use App\Models\Account;
use App\Models\Expense;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('update_expense')]
#[Title('Update an expense')]
#[Description('Sorts an expense: its name, category, vendor, project, whether it\'s billable to that project, what it was paid from (card or checking), and notes. Only the fields you give change; send null to clear the category, vendor, project or notes. Amounts and dates aren\'t changed here (fix those in the app). A billable expense needs a project; a billed one can\'t be changed. The books follow the change. Needs the Expenses permission.')]
#[IsIdempotent]
class UpdateExpenseTool extends StudioTool
{
    protected ?string $permission = 'expenses';

    private const FIELDS = ['name', 'category_id', 'vendor_id', 'project_id', 'is_billable', 'paid_from', 'notes'];

    public function handle(Request $request): ResponseFactory
    {
        $data = $request->validate([
            'expense_id' => ['required', 'integer', 'exists:expenses,id'],
            'name' => ['sometimes', 'string', 'max:255'],
            'category_id' => ['sometimes', 'nullable', 'integer', 'exists:expense_categories,id'],
            'vendor_id' => ['sometimes', 'nullable', 'integer', 'exists:vendors,id'],
            'project_id' => ['sometimes', 'nullable', 'integer', 'exists:projects,id'],
            'is_billable' => ['sometimes', 'boolean'],
            'paid_from' => ['sometimes', Rule::in(['card', 'checking'])],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);
        $this->requirePermission($this->actor($request), 'expenses', write: true);
        $changes = collect($data)->only(self::FIELDS)->all();
        if ($changes === []) {
            throw ValidationException::withMessages(['expense_id' => 'Give at least one thing to change: '.implode(', ', self::FIELDS).'.']);
        }

        $expense = Expense::findOrFail($data['expense_id']);
        if ($expense->billing_status !== 'unbilled') {
            throw ValidationException::withMessages(['expense_id' => 'It\'s been billed, so it can\'t be changed. Detach it from its invoice in the app first.']);
        }
        if (array_key_exists('paid_from', $changes)) {
            $changes['paid_from_account_id'] = Account::forKey($changes['paid_from'] === 'card' ? 'capital_one_card' : 'checking')->id;
            unset($changes['paid_from']);
        }
        $expense->fill($changes);
        if ($expense->is_billable && (! $expense->project_id || $expense->splits()->exists())) {
            throw ValidationException::withMessages(['is_billable' => 'A billable expense needs a project (and can\'t be split across clients).']);
        }

        try {
            $expense->save();
        } catch (LedgerException $e) {
            throw ValidationException::withMessages(['expense_id' => $e->getMessage()]);
        }

        return Response::structured(['updated' => true, 'expense' => $this->expenseSummary($expense->fresh(['category', 'vendor', 'project', 'paidFrom']))]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'expense_id' => $schema->integer()->description('The expense (an ID from list_expenses).')->required(),
            'name' => $schema->string()->description('A clearer name, e.g. "Google Ads" for "Google ADS2742264783".'),
            'category_id' => $schema->integer()->description('Its category (from list_bookkeeping_setup), or null.'),
            'vendor_id' => $schema->integer()->description('Who was paid (a vendor from list_bookkeeping_setup), or null.'),
            'project_id' => $schema->integer()->description('The project it was for (from list_projects), or null.'),
            'is_billable' => $schema->boolean()->description('Bill it to the project\'s client.'),
            'paid_from' => $schema->string()->enum(['card', 'checking'])->description('The Capital One card, or Waterford checking (a check or ACH).'),
            'notes' => $schema->string()->description('A note on it, or null.'),
        ];
    }
}
