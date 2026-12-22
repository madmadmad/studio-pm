<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Invoice;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

// The Invoiced bar (Bookkeeping's chart, and the Invoices page's own):
// what was sent to clients each month, by the day it was sent (Eastern),
// paid since or not, before sales tax. Drafts aren't counted.
class InvoicedChartTest extends TestCase
{
    use RefreshDatabase;

    private Company $acme;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-03-15 12:00:00', 'America/New_York'));
        $this->acme = Company::create(['name' => 'Acme Studio']);
    }

    private function invoice(string $status, ?string $sentAtEastern, float $amount, array $extra = []): Invoice
    {
        $invoice = $this->acme->invoices()->create([
            'status' => $status,
            'issued_on' => '2026-01-10',
            'due_on' => '2026-02-10',
            ...$extra,
        ]);
        if ($sentAtEastern) {
            $invoice->forceFill(['sent_at' => Carbon::parse($sentAtEastern, 'America/New_York')->utc()])->save();
        }
        $invoice->items()->create(['description' => 'Design', 'amount' => $amount, 'taxable' => true]);

        return $invoice;
    }

    public function test_it_counts_what_was_sent_each_month_paid_or_not(): void
    {
        $this->invoice('sent', '2026-01-05 10:00', 1000);
        $this->invoice('paid', '2026-01-20 10:00', 500); // paid since: still invoiced in January
        $this->invoice('sent', '2026-01-31 22:30', 250); // late on the 31st, Eastern: January, though it's February in UTC
        $this->invoice('paid', '2026-02-03 09:00', 300, ['tax_rate' => 7.25, 'tax_name' => 'Ohio']); // before tax
        $this->invoice('draft', null, 9999); // not sent
        $this->invoice('sent', '2025-12-31 12:00', 777); // last year

        $this->assertSame([1 => 1750.0, 2 => 300.0], Invoice::invoicedByMonth(2026));
    }

    public function test_bookkeepings_year_series_has_it_beside_income(): void
    {
        $this->invoice('sent', '2026-02-03 09:00', 400);

        $months = Transaction::yearSeries(2026);

        $this->assertSame(0.0, $months[0]['invoiced']);
        $this->assertSame(400.0, $months[1]['invoiced']);
        $this->assertNull($months[3]['invoiced'], 'April is still to come');
    }

    public function test_the_invoices_page_has_this_years_chart(): void
    {
        $this->invoice('sent', '2026-03-02 09:00', 600);

        $this->actingAs(User::factory()->create())->get('/invoices')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('invoicedYear.year', 2026)
            ->where('invoicedYear.months.2', ['month' => 3, 'invoiced' => 600])
            ->where('invoicedYear.months.3.invoiced', null));
    }
}
