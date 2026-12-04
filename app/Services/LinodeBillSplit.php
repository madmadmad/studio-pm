<?php

namespace App\Services;

use App\Models\Expense;
use App\Models\HostingServer;
use App\Services\Posting\ExpensePoster;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// A Linode charge split across clients by its own invoice: the invoice of
// the same total (dated within a week before the charge, on either
// account), each line to its server's client, a shared server's line
// divided evenly between its sites' clients (each once), our own and
// free ones Not billed. The shares add up to the charge to the cent.
// A line on a server nobody's assigned yet holds the whole bill back
// (the server is added to the list, unassigned, for someone to say).
class LinodeBillSplit
{
    public function __construct(private LinodeClient $linode, private ExpensePoster $poster) {}

    /**
     * @return array{status: 'split'|'no_invoice'|'unassigned', invoice?: array, account?: string,
     *     shares?: array<string, int>, unassigned?: list<string>}
     *     shares: cents by client id ('' for Not billed)
     */
    public function plan(Expense $expense): array
    {
        $cents = (int) round((float) $expense->amount * 100);
        [$account, $invoice] = $this->invoiceFor($expense->date, $cents) ?? [null, null];
        if (! $invoice) {
            return ['status' => 'no_invoice'];
        }

        $servers = HostingServer::with('sites')->where('account', $account)->get()->keyBy('linode_id');
        $exact = [];
        $unassigned = [];
        foreach ($this->linode->items($account, $invoice['id']) as $line) {
            $lineCents = (int) round($line['total'] * 100);
            if ($lineCents === 0) {
                continue;
            }
            [$id, $label] = self::server($line['label']);
            $server = $servers[$id] ??= HostingServer::firstOrCreate(['account' => $account, 'linode_id' => $id], ['label' => $label])->load('sites');
            $server->billedOn($invoice['date']);
            $owners = $server->owners();
            if (! $owners) {
                $unassigned[$server->label] = true;

                continue;
            }
            foreach ($owners as $owner) {
                $exact[(string) $owner] = ($exact[(string) $owner] ?? 0) + $lineCents / count($owners);
            }
        }

        $result = ['invoice' => $invoice, 'account' => $account];
        if ($unassigned) {
            return [...$result, 'status' => 'unassigned', 'unassigned' => array_keys($unassigned)];
        }

        return [...$result, 'status' => 'split', 'shares' => self::whole($exact, $cents)];
    }

    // Saves a planned split: the expense's shares replaced, never billed,
    // and its ledger entry brought up to date.
    public function save(Expense $expense, array $shares): void
    {
        DB::transaction(function () use ($expense, $shares) {
            $expense->splits()->delete();
            foreach ($shares as $company => $cents) {
                if ($cents !== 0) {
                    $expense->splits()->create(['company_id' => $company === '' ? null : (int) $company, 'amount' => $cents / 100]);
                }
            }
            if ($expense->is_billable) {
                $expense->update(['is_billable' => false]);
            }
            $this->poster->sync($expense->fresh());
        });
    }

    // The server a line is for: its Linode id and name, from a label like
    // "Backup Service Linode 2GB - sn-law (22450477)" or "studio-pm (105403297)".
    /** @return array{0: int, 1: string} */
    public static function server(string $label): array
    {
        preg_match('/^(.*?)\s*\((\d+)\)\s*$/', $label, $m);
        $name = str_contains($m[1] ?? $label, ' - ') ? substr($m[1], strrpos($m[1], ' - ') + 3) : ($m[1] ?? $label);

        return [(int) ($m[2] ?? 0), trim($name)];
    }

    // The invoice a charge pays: the same total, dated up to a week
    // before it (Linode bills on the 1st; the card shows it a day or two
    // later). The closest date wins.
    private function invoiceFor(Carbon $date, int $cents): ?array
    {
        $best = null;
        foreach ($this->linode->accounts() as $account) {
            foreach ($this->linode->invoices($account) as $invoice) {
                $on = Carbon::parse($invoice['date'])->startOfDay();
                $days = $on->diffInDays($date->copy()->startOfDay(), false);
                if ((int) round($invoice['total'] * 100) === $cents && $days >= 0 && $days <= 7 && (! $best || $days < $best[2])) {
                    $best = [$account, $invoice, $days];
                }
            }
        }

        return $best ? [$best[0], $best[1]] : null;
    }

    // Fractional cents to whole ones adding up to the total, the leftover
    // cents to the shares that lost most to rounding.
    /** @param array<string, float> $exact @return array<string, int> */
    private static function whole(array $exact, int $total): array
    {
        $cents = array_map(fn ($v) => (int) floor($v + 1e-9), $exact);
        $left = $total - array_sum($cents);
        $rem = array_map(fn ($v) => $v - floor($v + 1e-9), $exact);
        arsort($rem);
        foreach (array_slice(array_keys($rem), 0, max(0, $left)) as $key) {
            $cents[$key]++;
        }

        return $cents;
    }
}
