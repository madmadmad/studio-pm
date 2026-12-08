<?php

namespace App\Mcp\Tools;

use App\Exceptions\LedgerException;
use App\Models\BankReconciliation;
use App\Services\Reconciliation\Reconciler;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('link_statement_lines')]
#[Title('Match statement lines to entries already in the books')]
#[Description('For a reconciliation in progress: matches unmatched statement lines to entries the books already have, when they only match as a group — one deposit covering several invoice payments, several checks for one payment. The statement lines and the book lines must add up to exactly the same amount; the book lines are ticked as cleared. Nothing new is posted. Take the rows and line IDs from get_reconciliation. Needs the Bookkeeping permission.')]
class LinkStatementLinesTool extends StudioTool
{
    protected ?string $permission = 'bookkeeping';

    public function handle(Request $request): ResponseFactory
    {
        $data = $request->validate([
            'reconciliation_id' => ['required', 'integer', 'exists:bank_reconciliations,id'],
            'rows' => ['required', 'array', 'min:1', 'max:20'],
            'rows.*' => ['integer', 'min:0'],
            'line_ids' => ['required', 'array', 'min:1', 'max:50'],
            'line_ids.*' => ['integer'],
        ]);
        $this->requirePermission($this->actor($request), 'bookkeeping', write: true);
        $r = BankReconciliation::findOrFail($data['reconciliation_id']);

        try {
            app(Reconciler::class)->linkRows($r, $data['rows'], $data['line_ids']);
        } catch (LedgerException $e) {
            throw ValidationException::withMessages(['rows' => $e->getMessage()]);
        }

        return Response::structured([
            'linked' => true,
            'difference_now' => $this->dollars(app(Reconciler::class)->summary($r->fresh())['difference_cents']),
            'url' => $this->link("/bookkeeping/reconcile/{$r->id}"),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'reconciliation_id' => $schema->integer()->description('The reconciliation (from get_reconciliation).')->required(),
            'rows' => $schema->array()->items($schema->integer())->description('The statement lines\' row numbers.')->required(),
            'line_ids' => $schema->array()->items($schema->integer())->description('The book lines (line_id from get_reconciliation\'s unmatched_book_lines) they add up to.')->required(),
        ];
    }
}
