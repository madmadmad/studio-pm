<?php

namespace App\Mcp\Tools;

use App\Models\ExpenseRule;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('save_expense_rule')]
#[Title('Add or change a bank-charge rule')]
#[Description('A rule sorts card charges as they come in from the bank: when a charge\'s name contains the text (any case; the longest matching rule wins), it gets the rule\'s name, category, project, vendor and billable flag — or, with dismiss, is never imported (for something that isn\'t a business expense). Give rule_id to change one. Saving also sorts bank charges already in that are still uncategorized and unbilled; it never changes expenses entered by hand. Billable needs a project. Needs the Expenses permission.')]
class SaveExpenseRuleTool extends StudioTool
{
    protected ?string $permission = 'expenses';

    public function handle(Request $request): ResponseFactory
    {
        $rule = $request->get('rule_id') ? ExpenseRule::find($request->get('rule_id')) : null;
        $data = $request->validate([
            'rule_id' => ['nullable', 'integer', 'exists:expense_rules,id'],
            'when_name_contains' => [$rule ? 'sometimes' : 'required', 'string', 'max:100'],
            'rename_to' => ['sometimes', 'nullable', 'string', 'max:255'],
            'category_id' => ['sometimes', 'nullable', 'integer', 'exists:expense_categories,id'],
            'project_id' => ['sometimes', 'nullable', 'integer', 'exists:projects,id'],
            'vendor_id' => ['sometimes', 'nullable', 'integer', 'exists:vendors,id'],
            'billable' => ['sometimes', 'boolean'],
            'dismiss' => ['sometimes', 'boolean'],
        ]);
        $this->requirePermission($this->actor($request), 'expenses', write: true);

        $columns = ['when_name_contains' => 'match', 'rename_to' => 'name', 'category_id' => 'category_id', 'project_id' => 'project_id', 'vendor_id' => 'vendor_id', 'billable' => 'is_billable', 'dismiss' => 'dismiss'];
        $fields = [];
        foreach ($columns as $input => $column) {
            if (array_key_exists($input, $data)) {
                $fields[$column] = $input === 'when_name_contains' ? trim($data[$input]) : $data[$input];
            }
        }

        $rule ??= new ExpenseRule(['is_billable' => false, 'dismiss' => false]);
        $rule->fill($fields);
        $rule->is_billable = $rule->is_billable && $rule->project_id;
        $rule->save();

        return Response::structured([
            'rule' => ['id' => $rule->id, 'when_name_contains' => $rule->match, 'rename_to' => $rule->name, 'category_id' => $rule->category_id, 'project_id' => $rule->project_id, 'vendor_id' => $rule->vendor_id, 'billable' => $rule->is_billable, 'dismiss' => $rule->dismiss],
            'charges_sorted_now' => $rule->applyToWaiting(),
            'url' => $this->link('/expenses'),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'rule_id' => $schema->integer()->description('The rule to change (from list_bookkeeping_setup). Leave out to add one.'),
            'when_name_contains' => $schema->string()->description('Text in the bank\'s name for the charge, e.g. "Google Ads" or "Cloudflare". Required for a new rule.'),
            'rename_to' => $schema->string()->description('A clearer name to give the expense.'),
            'category_id' => $schema->integer()->description('The category to set.'),
            'project_id' => $schema->integer()->description('The project to put it on.'),
            'vendor_id' => $schema->integer()->description('The vendor to set.'),
            'billable' => $schema->boolean()->description('Bill it to the project (needs project_id).'),
            'dismiss' => $schema->boolean()->description('Never import these charges.'),
        ];
    }
}
