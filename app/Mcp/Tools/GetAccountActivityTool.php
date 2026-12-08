<?php

namespace App\Mcp\Tools;

use App\Models\Account;
use App\Models\JournalLine;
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

#[Name('get_account_activity')]
#[Title('Account activity')]
#[Description('The ledger lines on one account between two dates, oldest first, with the balance before and after — each with its journal entry number, memo, debit/credit, what posted it, and whether it\'s cleared on a bank statement. Use it to trace a balance: what\'s still sitting in Payroll Clearing (payroll_clearing), what hit checking (checking) or the card (capital_one_card) around a date. Needs the Bookkeeping permission.')]
#[IsReadOnly]
#[IsIdempotent]
class GetAccountActivityTool extends StudioTool
{
    protected ?string $permission = 'bookkeeping';

    public function handle(Request $request): ResponseFactory
    {
        $data = $request->validate([
            'account' => ['required', 'string', 'max:100'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);
        $this->requirePermission($this->actor($request), 'bookkeeping');

        $account = ctype_digit($data['account']) ? Account::find((int) $data['account']) : Account::where('system_key', $data['account'])->orWhere('name', $data['account'])->first();
        if (! $account) {
            throw ValidationException::withMessages(['account' => 'No account by that ID, system key or name (see list_bookkeeping_setup).']);
        }
        $from = $data['from'] ?? now()->subMonths(2)->toDateString();
        $to = $data['to'] ?? now()->toDateString();
        $sign = $account->isDebitNormal() ? 1 : -1;
        $before = (int) JournalLine::where('account_id', $account->id)->whereHas('entry', fn ($q) => $q->whereDate('entry_date', '<', $from))->selectRaw('coalesce(sum(debit_cents) - sum(credit_cents), 0) as net')->value('net') * $sign;

        $lines = JournalLine::with('entry.source', 'reconciliation')
            ->where('account_id', $account->id)
            ->whereHas('entry', fn ($q) => $q->whereDate('entry_date', '>=', $from)->whereDate('entry_date', '<=', $to))
            ->get()
            ->sortBy(fn (JournalLine $l) => $l->entry->entry_date->toDateString().sprintf('%010d', $l->id))
            ->values();
        $running = $before;

        return Response::structured([
            'account' => $account->only('id', 'code', 'name', 'type', 'system_key'),
            'from' => $from,
            'to' => $to,
            'balance_before' => $this->dollars($before),
            'balance_after' => $this->dollars($before + $sign * $lines->sum(fn ($l) => $l->debit_cents - $l->credit_cents)),
            'count' => $lines->count(),
            'lines' => $lines->take($data['limit'] ?? 300)->map(function (JournalLine $l) use (&$running, $sign) {
                $running += $sign * ($l->debit_cents - $l->credit_cents);

                return [
                    'line_id' => $l->id,
                    'date' => $l->entry->entry_date->toDateString(),
                    'entry_number' => $l->entry->entry_number,
                    'memo' => $l->entry->memo,
                    'description' => $l->description,
                    'debit' => $this->dollars($l->debit_cents) ?: null,
                    'credit' => $this->dollars($l->credit_cents) ?: null,
                    'balance' => $this->dollars($running),
                    'posted_by' => $l->entry->source_type ? class_basename($l->entry->source_type).' #'.$l->entry->source_id : 'journal entry',
                    'cleared_on_statement' => $l->reconciliation?->statement_date?->toDateString(),
                ];
            })->all(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'account' => $schema->string()->description('The account: its system key (checking, capital_one_card, payroll_clearing, stripe_clearing…), its exact name, or its ID from list_bookkeeping_setup.')->required(),
            'from' => $schema->string()->description('From this date (YYYY-MM-DD). Defaults to two months ago.'),
            'to' => $schema->string()->description('Through this date (YYYY-MM-DD). Defaults to today.'),
            'limit' => $schema->integer()->description('List at most this many lines (default 300).'),
        ];
    }
}
