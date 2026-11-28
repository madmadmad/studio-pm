<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Tools\CreateInvoiceDraftTool;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceCategory;
use App\Models\InvoiceSend;
use Illuminate\Support\Carbon;
use Illuminate\Testing\Fluent\AssertableJson;

class CreateInvoiceDraftToolTest extends McpTestCase
{
    public function test_it_saves_a_repeating_hosting_draft_that_makes_no_copies_until_sent(): void
    {
        Carbon::setTestNow('2026-11-28 12:00:00');
        InvoiceCategory::firstOrCreate(['name' => 'Hosting']);

        $this->as($this->admin)->tool(CreateInvoiceDraftTool::class, [
            'company_id' => $this->acme->id,
            'category' => 'Hosting',
            'issued_on' => '2026-12-01',
            'repeat' => 'yearly',
            'items' => [['description' => 'Website hosting (acme.com)', 'amount' => 499.80]],
        ])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('created', true)
                ->where('invoice.status', 'draft')
                ->where('invoice.issued_on', '2026-12-01')
                ->where('invoice.total', 499.8)
                ->where('invoice.repeat', 'yearly')
                ->where('invoice.category', 'Hosting')
                ->where('invoice.url', fn ($url) => str_starts_with($url, url('/invoices/')))
                ->etc());

        $invoice = Invoice::sole();
        $this->assertSame('draft', $invoice->status);
        $this->assertNull($invoice->sent_at);
        $this->assertSame(0, InvoiceSend::count());
        $this->assertSame('2027-12-01', $invoice->next_repeat_on->toDateString());

        // Its first date comes and goes: still no copy, since it was never sent.
        Carbon::setTestNow('2028-01-15 12:00:00');
        $this->artisan('invoices:create-repeats')->assertSuccessful();
        $this->assertSame(1, Invoice::count());
        $this->assertSame(0, InvoiceSend::count());
    }

    public function test_project_work_on_one_of_the_clients_projects_with_the_clients_terms(): void
    {
        $this->as($this->admin)->tool(CreateInvoiceDraftTool::class, [
            'company_id' => $this->acme->id,
            'project_id' => $this->mine->id,
            'issued_on' => '2026-11-30',
            'items' => [
                ['description' => 'Design', 'amount' => 1200],
                ['description' => 'Build', 'amount' => 800, 'details' => 'Two templates'],
            ],
        ])->assertOk();

        $invoice = Invoice::sole();
        $this->assertSame($this->mine->id, $invoice->project_id);
        $this->assertNull($invoice->category_id);
        $this->assertNull($invoice->repeat);
        $this->assertEquals(2000, $invoice->total());
        $this->assertSame($this->acme->effectivePaymentTerms()->dueDateFrom(Carbon::parse('2026-11-30'))->toDateString(), $invoice->due_on->toDateString());
        $this->assertSame('Two templates', $invoice->items[1]->details);
    }

    public function test_it_needs_the_invoices_permission(): void
    {
        $this->as($this->sam)->tool(CreateInvoiceDraftTool::class, [
            'company_id' => $this->acme->id, 'items' => [['description' => 'X', 'amount' => 1]],
        ])->assertHasErrors(['This action is unauthorized.']);

        $this->assertSame(0, Invoice::count());
    }

    public function test_the_project_must_be_the_clients_and_the_category_must_exist(): void
    {
        $other = Company::create(['name' => 'Zeta'])->projects()->create(['name' => 'Theirs']);
        InvoiceCategory::firstOrCreate(['name' => 'Hosting']);

        $this->as($this->admin)->tool(CreateInvoiceDraftTool::class, [
            'company_id' => $this->acme->id, 'project_id' => $other->id, 'items' => [['description' => 'X', 'amount' => 1]],
        ])->assertHasErrors(['project id']);

        $this->as($this->admin)->tool(CreateInvoiceDraftTool::class, [
            'company_id' => $this->acme->id, 'category' => 'Hostng', 'items' => [['description' => 'X', 'amount' => 1]],
        ])->assertHasErrors(['The category must be one of: Hosting']);

        $this->assertSame(0, Invoice::count());
    }
}
