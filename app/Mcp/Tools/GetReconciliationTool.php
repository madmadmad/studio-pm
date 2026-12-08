<?php

namespace App\Mcp\Tools;

use App\Models\Account;
use App\Models\BankReconciliation;
use App\Models\JournalLine;
use App\Services\Reconciliation\Reconciler;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_reconciliation')]
#[Title('Bank statement reconciliation')]
#[Description('A bank or card statement being reconciled (or the latest finished one): the starting and ending balances, what\'s cleared and the difference still to explain, every statement line the books don\'t have a match for (by row number), and the entries in the books up to the statement date that no statement line is matched to (ticked or not). Use it to work out why a statement won\'t balance: a line may be missing from the books (add_statement_line), already there but only matching as a group (link_statement_lines — one deposit for several payments, several checks for one payment), or need a correcting entry (draft_journal_entry). Needs the Bookkeeping permission.')]
#[IsReadOnly]
#[IsIdempotent]
class GetReconciliationTool extends StudioTool
{
    protected ?string $permission = 'bookkeeping';

    public function handle(Request $request): ResponseFactory
    {
        $data = $request->validate([
            'reconciliation_id' => ['nullable', 'integer'],
            'account' => ['nullable', 'in:checking,card'],
        ]);
        $this->requirePermission($this->actor($request), 'bookkeeping');

        $r = isset($data['reconciliation_id'])
            ? BankReconciliation::find($data['reconciliation_id'])
            : $this->latest(Account::forKey(($data['account'] ?? 'checking') === 'card' ? 'capital_one_card' : 'checking'));
        if (! $r) {
            throw ValidationException::withMessages(['reconciliation_id' => 'No reconciliation found. Start one in Bookkeeping > Reconcile.']);
        }

        $reconciler = app(Reconciler::class);
        $summary = $reconciler->summary($r);
        $candidates = $reconciler->candidates($r)->load('entry.source');
        // Book lines no statement line is matched to: not ticked, or ticked
        // by hand without a statement line (the amounts only met as a group).
        $taken = collect($r->statement_rows ?? [])->flatMap(fn (array $row) => $row['line_ids'] ?? [$row['line_id']])->filter()->all();
        $unlinked = $candidates->reject(fn (JournalLine $l) => in_array($l->id, $taken, true))->values();

        return Response::structured([
            'id' => $r->id,
            'account' => $r->account->name,
            'statement_date' => $r->statement_date->toDateString(),
            'status' => $r->isCompleted() ? 'finished' : 'in progress',
            'starting_balance' => $this->dollars($summary['starting_cents']),
            'statement_ending_balance' => $this->dollars($summary['ending_cents']),
            'cleared_balance' => $this->dollars($summary['cleared_balance_cents']),
            'difference' => $this->dollars($summary['difference_cents']),
            'first_day_off' => ($off = $reconciler->firstDayOff($r)) ? ['date' => $off['date'], 'bank' => $this->dollars($off['bank_cents']), 'books' => $this->dollars($off['books_cents'])] : null,
            'unmatched_statement_lines' => collect($r->statement_rows ?? [])
                ->map(fn (array $row, int $i) => ['row' => $i, 'date' => $row['date'], 'description' => $row['description'], 'amount' => $this->dollars($row['cents']), 'matched' => (bool) $row['line_id']])
                ->reject(fn (array $row) => $row['matched'])
                ->map(fn (array $row) => collect($row)->except('matched')->all())
                ->values()->all(),
            'unmatched_book_lines' => $unlinked->take(150)->map(fn (JournalLine $l) => [
                'line_id' => $l->id,
                'date' => $l->entry->entry_date->toDateString(),
                'entry_number' => $l->entry->entry_number,
                'memo' => $l->entry->memo,
                'amount' => $this->dollars($l->debit_cents - $l->credit_cents),
                'ticked' => $l->bank_reconciliation_id === $r->id,
            ])->all(),
            'amounts_note' => 'Statement and book amounts share one sign: money into checking (or a credit to the card) is positive.',
            'url' => $this->link("/bookkeeping/reconcile/{$r->id}"),
        ]);
    }

    // The one in progress, or else the latest finished.
    private function latest(Account $account): ?BankReconciliation
    {
        return BankReconciliation::where('account_id', $account->id)->whereNull('completed_at')->latest('statement_date')->first()
            ?? BankReconciliation::where('account_id', $account->id)->latest('statement_date')->first();
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'reconciliation_id' => $schema->integer()->description('A particular reconciliation. Leave out for the account\'s current one.'),
            'account' => $schema->string()->enum(['checking', 'card'])->description('Waterford checking (default) or the Capital One card.'),
        ];
    }
}
