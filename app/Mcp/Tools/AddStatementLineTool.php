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

#[Name('add_statement_line')]
#[Title('Add a missing statement line to the books')]
#[Description('For a reconciliation in progress: adds one unmatched statement line (its row from get_reconciliation) to the books and ticks it — a charge or payment out as an uncategorized expense paid from that account, a deposit into checking as other income. Same as Add on the reconcile page. ONLY for something genuinely never recorded: if the books already have it (as one or several entries), use link_statement_lines instead, or it\'s counted twice. Never for a Data Service or American Funds payroll debit: those settle Payroll Clearing (draft_journal_entry). Afterwards set the expense\'s category and vendor with update_expense. Needs the Bookkeeping permission.')]
class AddStatementLineTool extends StudioTool
{
    protected ?string $permission = 'bookkeeping';

    public function handle(Request $request): ResponseFactory
    {
        $data = $request->validate([
            'reconciliation_id' => ['required', 'integer', 'exists:bank_reconciliations,id'],
            'row' => ['required', 'integer', 'min:0'],
        ]);
        $this->requirePermission($this->actor($request), 'bookkeeping', write: true);
        $r = BankReconciliation::findOrFail($data['reconciliation_id']);
        $row = $r->statement_rows[$data['row']] ?? null;

        try {
            app(Reconciler::class)->addMissing($r, $data['row']);
        } catch (LedgerException $e) {
            throw ValidationException::withMessages(['row' => $e->getMessage()]);
        }

        $summary = app(Reconciler::class)->summary($r->fresh());

        return Response::structured([
            'added' => $row ? ['date' => $row['date'], 'description' => $row['description'], 'amount' => $this->dollars($row['cents'])] : null,
            'difference_now' => $this->dollars($summary['difference_cents']),
            'next' => 'It came in uncategorized: set its category (and vendor) with update_expense — find it with list_expenses (uncategorized, that date).',
            'url' => $this->link("/bookkeeping/reconcile/{$r->id}"),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'reconciliation_id' => $schema->integer()->description('The reconciliation (from get_reconciliation).')->required(),
            'row' => $schema->integer()->description('The unmatched statement line\'s row number (from get_reconciliation).')->required(),
        ];
    }
}
