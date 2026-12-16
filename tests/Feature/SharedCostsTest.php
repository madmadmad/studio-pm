<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceCategory;
use App\Models\Project;
use App\Models\StudioProfile;
use App\Models\Transaction;
use App\Models\User;
use App\Services\BonsaiImport\BonsaiImport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Shared Costs: what the studio pays for Madhouse Films too and bills on at
// cost. Their payments reduce Shared Costs Recovered (an expense account)
// and never count as income.
class SharedCostsTest extends TestCase
{
    use RefreshDatabase;

    private function sharedCosts(): InvoiceCategory
    {
        return InvoiceCategory::where('name', 'Shared Costs')->with('revenueAccount')->sole();
    }

    private function invoice(Company $company, ?int $categoryId, ?int $projectId = null, float $amount = 127): Invoice
    {
        $invoice = $company->invoices()->create([
            'category_id' => $categoryId, 'project_id' => $projectId, 'status' => 'sent',
            'issued_on' => '2026-11-28', 'due_on' => '2026-12-28', 'payment_terms' => 'net_30',
        ]);
        $invoice->items()->create(['description' => 'Google Workspace', 'amount' => $amount, 'position' => 0]);

        return $invoice;
    }

    public function test_the_category_and_its_account_are_there(): void
    {
        $category = $this->sharedCosts();

        $this->assertSame('shared_costs_recovered', $category->revenueAccount->system_key);
        $this->assertSame(Account::EXPENSE, $category->revenueAccount->type);
    }

    public function test_a_payment_reduces_the_costs_and_is_not_income(): void
    {
        $films = Company::create(['name' => 'Madhouse Films']);
        $invoice = $this->invoice($films, $this->sharedCosts()->id);

        $invoice->fresh()->recordPayment('ach', 127);

        $this->assertSame(-12700, Account::forKey('shared_costs_recovered')->netDebitCents());
        $this->assertSame(0, Account::forKey('service_revenue')->netDebitCents());
        $this->assertSame(0, Transaction::where('type', 'income')->count());
        $this->assertSame('paid', $invoice->fresh()->status);
    }

    // Bonsai #1638: $127.00, paid late with $1.91 on top.
    public function test_a_late_fee_is_recorded_on_top_of_the_balance(): void
    {
        $films = Company::create(['name' => 'Madhouse Films']);
        $invoice = $this->invoice($films, $this->sharedCosts()->id);
        $pay = fn (array $fields) => $this->actingAs(User::factory()->create())
            ->postJson("/api/invoices/{$invoice->id}/mark-paid", ['method' => 'other', 'send_receipt' => false, ...$fields]);

        $pay(['amount' => '128.91'])->assertUnprocessable()
            ->assertJsonPath('message', 'That’s more than the balance due ($127.00). If the rest is a late fee, enter it under Late fee.');
        $pay(['amount' => '127.00', 'late_fee' => '-1'])->assertUnprocessable();
        $pay(['amount' => '127.00', 'late_fee' => '1.91'])->assertOk()->assertJsonPath('status', 'paid');

        $payment = $invoice->payments()->sole();
        $this->assertSame(128.91, $payment->received());
        $this->assertSame(12891, Account::forKey('checking')->netDebitCents());
        $this->assertSame(-191, Account::forKey('late_fee_income')->netDebitCents());
        $this->assertSame(-12700, Account::forKey('shared_costs_recovered')->netDebitCents());
        $this->assertEqualsWithDelta(0.0, $invoice->fresh()->remainingBalance(), 0.001);
        $this->assertStringContainsString('(includes $1.91 late fee)', view('pdfs.invoice', ['invoice' => $invoice->fresh(), 'studio' => StudioProfile::current()])->render());
    }

    public function test_shared_costs_carry_no_sales_tax(): void
    {
        config(['invoicing.sales_tax' => ['name' => 'Ohio sales tax', 'rate' => 7.75]]);
        $films = Company::create(['name' => 'Madhouse Films']);
        $manager = User::factory()->create();
        $shared = $this->sharedCosts()->id;
        $items = [['description' => 'Harvest', 'amount' => 16, 'taxable' => true]];

        $this->actingAs($manager)->postJson("/api/companies/{$films->id}/invoices", ['category_id' => $shared, 'tax' => true, 'items' => $items])
            ->assertUnprocessable()->assertJsonValidationErrors('tax');
        $this->actingAs($manager)->postJson("/api/companies/{$films->id}/invoices", ['category_id' => $shared, 'tax' => false, 'items' => $items])
            ->assertCreated();

        // A taxed invoice can't be moved into Shared Costs with its tax.
        $taxed = $this->actingAs($manager)->postJson("/api/companies/{$films->id}/invoices", ['tax' => true, 'items' => $items])->assertCreated()->json('id');
        $this->actingAs($manager)->putJson("/api/invoices/{$taxed}", ['category_id' => $shared, 'items' => $items])
            ->assertUnprocessable()->assertJsonValidationErrors('tax');
        $this->assertNull(Invoice::find($taxed)->category_id);

        $this->actingAs($manager)->get('/invoices')->assertInertia(fn ($page) => $page
            ->where('invoiceCategories', fn ($categories) => collect($categories)->firstWhere('id', $shared)['recovers_costs'] === true));
    }

    public function test_project_work_still_counts_as_income(): void
    {
        $invoice = $this->invoice(Company::create(['name' => 'Acme']), null);

        $invoice->fresh()->recordPayment('ach', 127);

        $this->assertSame(-12700, Account::forKey('service_revenue')->netDebitCents());
        $this->assertSame(1, Transaction::where('type', 'income')->count());
    }

    public function test_the_old_ones_move_over_with_their_payments(): void
    {
        $films = Company::create(['name' => 'Madhouse Films']);
        $shared = $films->projects()->create(['name' => 'Madhouse Shared Costs']);
        $work = $films->projects()->create(['name' => 'Films Website']);
        $old = $this->invoice($films, null, $shared->id);
        $old->items()->create(['description' => 'Late fee', 'amount' => 1.5, 'position' => 1, 'revenue_account_id' => Account::forKey('late_fee_income')->id]);
        $old->fresh()->recordPayment('ach', 128.5);
        $website = $this->invoice($films, null, $work->id, 4000);
        $website->fresh()->recordPayment('ach', 4000);

        $args = ['category' => 'Shared Costs', '--company' => 'Madhouse Films', '--project' => ['Madhouse Shared Costs']];
        $this->artisan('invoices:recategorize', $args)->assertSuccessful();
        $this->assertNull($old->fresh()->category_id, 'a dry run changes nothing');

        $this->artisan('invoices:recategorize', [...$args, '--force' => true])->assertSuccessful();

        $this->assertSame($this->sharedCosts()->id, $old->fresh()->category_id);
        $this->assertNull($website->fresh()->category_id);
        $this->assertSame(-12700, Account::forKey('shared_costs_recovered')->netDebitCents());
        $this->assertSame(-150, Account::forKey('late_fee_income')->netDebitCents());
        $this->assertSame(-400000, Account::forKey('service_revenue')->netDebitCents());
        $this->assertSame(0, Transaction::where('invoice_id', $old->id)->count());
        $this->assertSame(1, Transaction::where('invoice_id', $website->id)->count());
    }

    public function test_the_bonsai_import_puts_a_shared_costs_project_there(): void
    {
        $dir = base_path('tests/Fixtures/bonsai');
        $csv = tempnam(sys_get_temp_dir(), 'invoices-');
        // The open Website Maintenance invoice, as a paid shared-costs one.
        file_put_contents($csv, str_replace(
            'outstanding,50.0,50.0,0.0,0.0,0.0,0.0,1.5,true,"",USD,2026-09-30,2026-10-30,"",1002,Website Maintenance',
            'paid,50.0,0,0.0,0.0,50.0,50.0,0.0,true,marked_as_paid,USD,2026-09-30,2026-10-30,2026-10-05 15:00:00 UTC,1002,Madhouse Shared Costs',
            file_get_contents("{$dir}/invoices.csv"),
        ));
        try {
            $report = app(BonsaiImport::class)->run("{$dir}/expenses.csv", $csv, "{$dir}/items.jsonl", '2025-01-01', true);
        } finally {
            @unlink($csv);
        }

        $invoice = Invoice::whereDate('issued_on', '2026-09-30')->sole();
        $this->assertSame($this->sharedCosts()->id, $invoice->category_id);
        $this->assertSame(1, $report->counts['Invoices, shared costs (a cost recovery, not income)']);
        $this->assertNull($invoice->project_id);
        $this->assertFalse(Project::where('name', 'Madhouse Shared Costs')->exists());
        $this->assertSame(0, Transaction::where('invoice_id', $invoice->id)->count());
        $this->assertSame(-5000, Account::forKey('shared_costs_recovered')->netDebitCents());
    }
}
