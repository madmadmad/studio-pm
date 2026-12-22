<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Invoice;
use App\Services\InvoiceList;
use App\Services\InvoicePdfRenderer;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class InvoicePageController extends Controller
{
    // The list a window of months at a time (InvoiceList): the filters,
    // search and "Show earlier months" are in the address, so reloading,
    // going back, or a link keeps the view.
    public function index(Request $request): Response
    {
        $list = InvoiceList::fromRequest($request);
        $page = $list->page();

        return Inertia::render('Invoices/Index', [
            'invoices' => $page['invoices'],
            'filters' => $list->toArray(),
            'hasEarlier' => $page['hasEarlier'],
            'later' => $page['later'],
            'metrics' => fn () => InvoiceList::metrics(),
            // The chart: what was sent to clients each month this year
            // (Invoice::invoicedByMonth), months still to come empty.
            'invoicedYear' => fn () => $this->invoicedYear(),
            // Whether there are any at all, for "No invoices yet".
            'hasInvoices' => fn () => Invoice::exists(),
            // default_payment_terms has to be selected explicitly -- it
            // backs the effective_payment_terms appended accessor the
            // new-invoice form's client picker relies on.
            'companies' => Company::with('contacts')->orderBy('name')->get(['id', 'name', 'default_payment_terms']),
        ]);
    }

    public function show(Invoice $invoice): Response
    {
        return Inertia::render('Invoices/Show', [
            'invoice' => $invoice->loadForDetail(),
            ...Invoice::detailContext(),
        ]);
    }

    // Authenticated, by invoice ID -- for uploading to accounts receivable
    // systems. Clients download the same PDF by token from /i/{token}/pdf.
    public function pdf(Invoice $invoice): HttpResponse
    {
        $invoice->load(['items', 'company', 'contact', 'project', 'payments']);

        $pdf = InvoicePdfRenderer::render($invoice);

        return $pdf->download("invoice-{$invoice->invoice_number}.pdf");
    }

    private function invoicedYear(): array
    {
        $now = Carbon::now('America/New_York');
        $invoiced = Invoice::invoicedByMonth($now->year);

        return [
            'year' => $now->year,
            'months' => collect(range(1, 12))->map(fn (int $m) => [
                'month' => $m,
                'invoiced' => $m > $now->month ? null : ($invoiced[$m] ?? 0.0),
            ])->all(),
        ];
    }
}
