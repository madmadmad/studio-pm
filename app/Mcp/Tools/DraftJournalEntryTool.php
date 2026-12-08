<?php

namespace App\Mcp\Tools;

use App\Models\Account;
use App\Models\BankReconciliation;
use App\Models\JournalEntryDraft;
use App\Support\Money;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('draft_journal_entry')]
#[Title('Draft a journal entry')]
#[Description('Saves a correcting journal entry as a DRAFT. Nothing is posted: it waits at the top of Bookkeeping > Journal until a super admin or the accountant — never the person who drafted it — posts or discards it. Use it for what an expense can\'t express: a payroll debit settling Payroll Clearing, moving an amount between accounts, a reclassification. Give the date, a memo, a plain-language reason for the reviewer (what happened and why this entry fixes it), and the lines (account IDs from list_bookkeeping_setup\'s chart_of_accounts, each a debit or a credit in dollars; debits must equal credits). If it settles an unmatched statement line, give reconciliation_id and statement_row: it\'s matched when posted. Needs the Bookkeeping permission.')]
class DraftJournalEntryTool extends StudioTool
{
    protected ?string $permission = 'bookkeeping';

    public function handle(Request $request): ResponseFactory
    {
        $data = $request->validate([
            'entry_date' => ['required', 'date'],
            'memo' => ['required', 'string', 'max:200'],
            'reason' => ['required', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:2', 'max:20'],
            'lines.*.account_id' => ['required', 'integer', 'exists:accounts,id'],
            'lines.*.debit' => ['nullable', 'numeric', 'min:0'],
            'lines.*.credit' => ['nullable', 'numeric', 'min:0'],
            'lines.*.description' => ['nullable', 'string', 'max:255'],
            'lines.*.company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'reconciliation_id' => ['nullable', 'integer', 'exists:bank_reconciliations,id', 'required_with:statement_row'],
            'statement_row' => ['nullable', 'integer', 'min:0', 'required_with:reconciliation_id'],
        ]);
        $user = $this->actor($request);
        $this->requirePermission($user, 'bookkeeping', write: true);

        $lines = array_map(function (array $line) {
            $debit = Money::toCents($line['debit'] ?? null);
            $credit = Money::toCents($line['credit'] ?? null);
            if (($debit > 0) === ($credit > 0)) {
                throw ValidationException::withMessages(['lines' => 'Each line is either a debit or a credit, more than zero.']);
            }

            return ['account_id' => (int) $line['account_id'], 'debit_cents' => $debit, 'credit_cents' => $credit, 'company_id' => $line['company_id'] ?? null, 'description' => $line['description'] ?? null];
        }, $data['lines']);
        $debits = array_sum(array_column($lines, 'debit_cents'));
        $credits = array_sum(array_column($lines, 'credit_cents'));
        if ($debits !== $credits) {
            throw ValidationException::withMessages(['lines' => sprintf('Debits ($%s) and credits ($%s) must be equal.', number_format($debits / 100, 2), number_format($credits / 100, 2))]);
        }

        if (isset($data['reconciliation_id'])) {
            $r = BankReconciliation::findOrFail($data['reconciliation_id']);
            $row = $r->statement_rows[$data['statement_row']] ?? null;
            if (! $row || $row['line_id']) {
                throw ValidationException::withMessages(['statement_row' => 'That statement line isn\'t an unmatched line on this reconciliation.']);
            }
            $matches = collect($lines)->contains(fn (array $l) => $l['account_id'] === $r->account_id && $l['debit_cents'] - $l['credit_cents'] === $row['cents']);
            if (! $matches) {
                throw ValidationException::withMessages(['lines' => sprintf('To settle that statement line, one line must be on %s for %s$%s (a %s).', $r->account->name, $row['cents'] < 0 ? '-' : '', number_format(abs($row['cents']) / 100, 2), $row['cents'] < 0 ? 'credit' : 'debit')]);
            }
        }

        $draft = JournalEntryDraft::create([
            'entry_date' => $data['entry_date'],
            'memo' => $data['memo'],
            'reason' => $data['reason'],
            'lines' => $lines,
            'bank_reconciliation_id' => $data['reconciliation_id'] ?? null,
            'statement_row' => $data['statement_row'] ?? null,
            'created_by' => $user->id,
        ]);

        return Response::structured([
            'draft' => $draft->load('creator', 'reconciliation')->summary(),
            'posted' => false,
            'next' => 'Waiting for Bill or the accountant to post it on Bookkeeping > Journal.',
            'url' => $this->link('/bookkeeping/journal'),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'entry_date' => $schema->string()->description('The entry\'s date (YYYY-MM-DD) — for a bank item, the day it hit the statement.')->required(),
            'memo' => $schema->string()->description('A short memo, e.g. "Payroll: AMERICAN FUNDS (Bonsai pay run of Nov 30)".')->required(),
            'reason' => $schema->string()->description('For the reviewer: what happened and why this entry is the fix.')->required(),
            'lines' => $schema->array()->items($schema->object([
                'account_id' => $schema->integer()->description('The account (chart_of_accounts in list_bookkeeping_setup).')->required(),
                'debit' => $schema->number()->description('Debit in dollars (leave out for a credit).'),
                'credit' => $schema->number()->description('Credit in dollars (leave out for a debit).'),
                'description' => $schema->string()->description('A note on the line.'),
                'company_id' => $schema->integer()->description('A client the line is about (from list_companies).'),
            ]))->description('At least two; debits equal credits.')->required(),
            'reconciliation_id' => $schema->integer()->description('The reconciliation whose unmatched statement line this settles (with statement_row).'),
            'statement_row' => $schema->integer()->description('That statement line\'s row number (from get_reconciliation).'),
        ];
    }
}
