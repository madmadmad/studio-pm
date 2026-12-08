<?php

namespace App\Mcp\Tools;

use App\Models\Account;
use App\Models\Expense;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_expenses')]
#[Title('List expenses')]
#[Description('Lists expenses, newest first, with the total: each with its category, vendor, project, billable flag, what it was paid from (card or checking) and where it came from (the card\'s bank feed, a bank statement line, or entered/imported). Filter by dates, a search on the name, category, vendor, paid-from account, uncategorized only, or bank-feed charges only. Use it to check what came in from the bank, find something missing or miscategorized, or compare with a statement. Needs the Expenses permission.')]
#[IsReadOnly]
#[IsIdempotent]
class ListExpensesTool extends StudioTool
{
    protected ?string $permission = 'expenses';

    public function handle(Request $request): ResponseFactory
    {
        $data = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:100'],
            'category_id' => ['nullable', 'integer'],
            'vendor_id' => ['nullable', 'integer'],
            'paid_from' => ['nullable', 'in:card,checking'],
            'uncategorized' => ['nullable', 'boolean'],
            'bank_feed_only' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);
        $this->requirePermission($this->actor($request), 'expenses');

        $query = Expense::query()
            ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('date', '>=', $d))
            ->when($data['to'] ?? null, fn ($q, $d) => $q->whereDate('date', '<=', $d))
            ->when($data['search'] ?? null, fn ($q, $s) => $q->where('name', 'like', '%'.addcslashes($s, '%_').'%'))
            ->when($data['category_id'] ?? null, fn ($q, $id) => $q->where('category_id', $id))
            ->when($data['vendor_id'] ?? null, fn ($q, $id) => $q->where('vendor_id', $id))
            ->when($data['paid_from'] ?? null, fn ($q, $key) => $q->where('paid_from_account_id', Account::forKey($key === 'card' ? 'capital_one_card' : 'checking')->id))
            ->when($data['uncategorized'] ?? false, fn ($q) => $q->whereNull('category_id'))
            ->when($data['bank_feed_only'] ?? false, fn ($q) => $q->whereNotNull('plaid_transaction_id')->where('plaid_matched', false));

        $total = (clone $query)->sum('amount');
        $count = (clone $query)->count();
        $expenses = $query->with(['category:id,name', 'vendor:id,name', 'project:id,name', 'paidFrom:id,name'])
            ->orderByDesc('date')->orderByDesc('id')->limit($data['limit'] ?? 200)->get();

        return Response::structured([
            'count' => $count,
            'total' => round((float) $total, 2),
            'listed' => $expenses->count(),
            'expenses' => $expenses->map(fn (Expense $e) => $this->expenseSummary($e))->all(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'from' => $schema->string()->description('On or after this date (YYYY-MM-DD).'),
            'to' => $schema->string()->description('On or before this date (YYYY-MM-DD).'),
            'search' => $schema->string()->description('Part of the name, e.g. "google".'),
            'category_id' => $schema->integer()->description('Only this category (IDs from list_bookkeeping_setup).'),
            'vendor_id' => $schema->integer()->description('Only this vendor.'),
            'paid_from' => $schema->string()->enum(['card', 'checking'])->description('Only what was paid by the Capital One card, or from Waterford checking.'),
            'uncategorized' => $schema->boolean()->description('Only expenses with no category yet.'),
            'bank_feed_only' => $schema->boolean()->description('Only card charges that came in from the bank feed (not ones entered by hand).'),
            'limit' => $schema->integer()->description('List at most this many (1–500, default 200); count and total cover every match.'),
        ];
    }
}
