<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

// Linode's API, read-only, for the hosting bills: each account's invoices
// and an invoice's lines. One token per account (config services.linode).
class LinodeClient
{
    /** @var array<string, list<array>> */
    private array $invoices = [];

    /** @return list<string> the accounts with a token */
    public function accounts(): array
    {
        return array_keys(config('services.linode.tokens', []));
    }

    // The account's invoices, oldest first: id, date, total.
    /** @return list<array{id: int, date: string, total: float}> */
    public function invoices(string $account): array
    {
        return $this->invoices[$account] ??= $this->all($account, '/account/invoices');
    }

    // An invoice's lines: label ("Linode 2GB - sn-law (22450477)"), from,
    // to, total.
    /** @return list<array> */
    public function items(string $account, int $invoiceId): array
    {
        return $this->all($account, "/account/invoices/{$invoiceId}/items");
    }

    private function all(string $account, string $path): array
    {
        $token = config("services.linode.tokens.{$account}") ?: throw new RuntimeException("No Linode token for the {$account} account.");
        $rows = [];
        $page = 1;
        do {
            $body = Http::withToken($token)->acceptJson()->timeout(30)
                ->get("https://api.linode.com/v4{$path}", ['page' => $page, 'page_size' => 500])
                ->throw()->json();
            array_push($rows, ...$body['data']);
        } while ($page++ < ($body['pages'] ?? 1));

        return $rows;
    }
}
