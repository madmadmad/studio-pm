<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\StudioProfile;
use App\Services\InvoicePdfRenderer;
use App\Support\BrandPalette;
use App\Support\DocumentViews;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class PublicInvoiceController extends Controller
{
    public function show(string $token): Response
    {
        $invoice = Invoice::with(['company', 'project', 'contact', 'items', 'payments', 'refunds'])
            ->where('public_token', $token)
            ->firstOrFail();
        // A refund's reason is the studio's note, not the client's.
        $invoice->refunds->each->makeHidden(['reason', 'created_by']);

        return Inertia::render('Public/InvoiceShow', [
            // Not whether it's been opened -- that's the studio's to know.
            'invoice' => $invoice->setAttribute('document_title', $invoice->documentTitle())
                ->setAttribute('remaining_balance', $invoice->remainingBalance())
                // The card button: a surcharged invoice, once Stripe takes real payments.
                ->setAttribute('can_pay_by_card', $invoice->allowsCardPayment())
                ->makeHidden(['first_viewed_at', 'last_viewed_at', 'view_count']),
            'studio' => StudioProfile::current(),
            // In the client's own color, whoever opens the link.
            'brand' => BrandPalette::for($invoice->company?->brand_color),
        ]);
    }

    // The page, once loaded, saying the client has it open.
    public function viewed(Request $request, string $token): HttpResponse
    {
        DocumentViews::record($request, Invoice::where('public_token', $token)->firstOrFail());

        return response()->noContent();
    }

    // The download icon on the public page: the same PDF the studio
    // attaches to invoice emails, gated by the same token as the page.
    public function pdf(string $token): HttpResponse
    {
        $invoice = Invoice::with(['company', 'project', 'contact', 'items', 'payments', 'refunds'])
            ->where('public_token', $token)
            ->firstOrFail();

        return InvoicePdfRenderer::render($invoice)->download("invoice-{$invoice->invoice_number}.pdf");
    }
}
