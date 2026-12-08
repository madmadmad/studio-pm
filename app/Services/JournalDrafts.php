<?php

namespace App\Services;

use App\Exceptions\LedgerException;
use App\Models\JournalEntryDraft;
use App\Models\User;
use App\Services\Reconciliation\Reconciler;
use Illuminate\Support\Facades\DB;

// Posting or discarding a draft journal entry. Posting goes through the
// Ledger (balanced, not in a locked period) as the person approving it,
// noting who drafted it; a statement line it was drafted for is linked
// when its reconciliation is still open.
class JournalDrafts
{
    public function __construct(private Ledger $ledger, private Reconciler $reconciler) {}

    public function post(JournalEntryDraft $draft, User $by): JournalEntryDraft
    {
        $this->assertPending($draft);

        return DB::transaction(function () use ($draft, $by) {
            $memo = $draft->memo.($draft->creator ? " (drafted by {$draft->creator->name})" : '');
            $entry = $this->ledger->post($draft->entry_date, array_map(fn (array $line) => [
                'account' => (int) $line['account_id'],
                'debit_cents' => (int) ($line['debit_cents'] ?? 0),
                'credit_cents' => (int) ($line['credit_cents'] ?? 0),
                'company_id' => $line['company_id'] ?? null,
                'description' => $line['description'] ?? null,
            ], $draft->lines), mb_substr($memo, 0, 255), null, $by);

            $r = $draft->reconciliation;
            if ($r && $draft->statement_row !== null && ! $r->isCompleted()) {
                $row = $r->statement_rows[$draft->statement_row] ?? null;
                $line = $row ? $entry->lines()->where('account_id', $r->account_id)->get()
                    ->first(fn ($l) => $l->debit_cents - $l->credit_cents === $row['cents']) : null;
                if ($line && ! $row['line_id']) {
                    $this->reconciler->linkRows($r, [$draft->statement_row], [$line->id]);
                }
            }

            $draft->forceFill(['status' => 'posted', 'journal_entry_id' => $entry->id, 'decided_by' => $by->id, 'decided_at' => now()])->save();

            return $draft;
        });
    }

    public function discard(JournalEntryDraft $draft, User $by): JournalEntryDraft
    {
        $this->assertPending($draft);
        $draft->forceFill(['status' => 'discarded', 'decided_by' => $by->id, 'decided_at' => now()])->save();

        return $draft;
    }

    private function assertPending(JournalEntryDraft $draft): void
    {
        if (! $draft->isPending()) {
            throw new LedgerException("That draft was already {$draft->status}.");
        }
    }
}
