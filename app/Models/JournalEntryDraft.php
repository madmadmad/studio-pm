<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// A journal entry waiting to be posted (see the migration). `lines` are
// {account_id, debit_cents, credit_cents, company_id, description}.
class JournalEntryDraft extends Model
{
    protected $fillable = ['entry_date', 'memo', 'reason', 'lines', 'bank_reconciliation_id', 'statement_row', 'created_by'];

    protected $casts = [
        'entry_date' => 'date',
        'lines' => 'array',
        'decided_at' => 'datetime',
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function reconciliation(): BelongsTo
    {
        return $this->belongsTo(BankReconciliation::class, 'bank_reconciliation_id');
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    // Who may post or discard drafts: a super admin, or the accountant --
    // and, for a particular draft, never the person who drafted it, so
    // every correction gets a second pair of eyes.
    public static function canDecide(User $user, ?self $draft = null): bool
    {
        return ($user->isSuperAdmin() || $user->isAccountant())
            && ($draft === null || $draft->created_by !== $user->id);
    }

    public function summary(): array
    {
        $accounts = Account::whereIn('id', collect($this->lines)->pluck('account_id'))->get()->keyBy('id');
        $row = $this->reconciliation?->statement_rows[$this->statement_row] ?? null;

        return [
            'id' => $this->id,
            'entry_date' => $this->entry_date->toDateString(),
            'memo' => $this->memo,
            'reason' => $this->reason,
            'status' => $this->status,
            'created_by' => $this->creator?->name,
            'created_by_id' => $this->created_by,
            'created_at' => $this->created_at?->toIso8601String(),
            'decided_by' => $this->decider?->name,
            'decided_at' => $this->decided_at?->toIso8601String(),
            'entry_id' => $this->journal_entry_id,
            'entry_number' => $this->entry?->entry_number,
            'statement_line' => $row ? ['date' => $row['date'], 'description' => $row['description'], 'cents' => $row['cents'], 'statement_date' => $this->reconciliation->statement_date->toDateString()] : null,
            'lines' => collect($this->lines)->map(fn (array $line) => [
                'account' => $accounts->get($line['account_id'])?->only('id', 'code', 'name'),
                'debit_cents' => $line['debit_cents'] ?? 0,
                'credit_cents' => $line['credit_cents'] ?? 0,
                'description' => $line['description'] ?? null,
            ])->all(),
        ];
    }
}
