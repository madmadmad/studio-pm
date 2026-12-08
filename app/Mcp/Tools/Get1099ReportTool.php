<?php

namespace App\Mcp\Tools;

use App\Services\Vendors\Vendors1099Report;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_1099_report')]
#[Title('1099 report')]
#[Description('A year\'s payments to each vendor for the CPA\'s 1099s: what each was paid by check or ACH (only that counts; card payments are on the card company\'s 1099-K) and by card, whether they\'re marked for a 1099, whether they\'re at the threshold ($2,000 for 2026 payments, $600 before), whether their W-9 is on file, plus checking payments with no vendor yet. Payroll never appears (employees get W-2s). Needs the Expenses permission.')]
#[IsReadOnly]
#[IsIdempotent]
class Get1099ReportTool extends StudioTool
{
    protected ?string $permission = 'expenses';

    public function handle(Request $request): ResponseFactory
    {
        $data = $request->validate(['year' => ['nullable', 'integer', 'min:2000', 'max:2100']]);
        $this->requirePermission($this->actor($request), 'expenses');
        $report = new Vendors1099Report($data['year'] ?? (now()->month <= 3 ? now()->year - 1 : now()->year));

        return Response::structured([
            'year' => $report->year,
            'threshold' => $report->threshold(),
            'vendors' => $report->rows()->map(fn (array $r) => [
                'id' => $r['id'], 'name' => $r['name'], 'legal_name' => $r['legal_name'], 'gets_1099' => $r['is_1099'], 'form' => $r['form_1099'],
                'w9_on_file' => $r['has_w9'], 'paid_check_or_ach' => $this->dollars($r['checking_cents']), 'paid_by_card' => $this->dollars($r['card_cents']),
                'needs_1099' => $r['needs_1099'], 'missing_w9' => $r['missing_w9'], 'over_threshold_but_not_marked' => $r['review'],
            ])->filter(fn (array $r) => $r['gets_1099'] || $r['paid_check_or_ach'] || $r['paid_by_card'])->values()->all(),
            'checking_payments_with_no_vendor' => $report->unassigned()->map(fn (array $r) => ['name' => $r['name'], 'count' => $r['count'], 'paid' => $this->dollars($r['checking_cents'])])->all(),
            'url' => $this->link("/expenses/vendors?year={$report->year}"),
            'csv_url' => $this->link("/expenses/vendors/1099.csv?year={$report->year}"),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['year' => $schema->integer()->description('The tax year. Defaults to last year through March, then this year.')];
    }
}
