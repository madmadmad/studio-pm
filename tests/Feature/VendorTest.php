<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Expense;
use App\Models\ExpenseRule;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Vendors\Vendors1099Report;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class VendorTest extends TestCase
{
    use RefreshDatabase;

    private function expense(string $name, float $amount, string $date, string $account = 'checking', array $extra = []): Expense
    {
        return Expense::create(['name' => $name, 'amount' => $amount, 'date' => $date, 'billing_status' => 'unbilled', 'is_billable' => false, 'paid_from_account_id' => Account::forKey($account)->id, ...$extra]);
    }

    public function test_a_new_vendor_takes_on_past_expenses_with_its_name(): void
    {
        $a = $this->expense('Madhouse Films', 1200, '2026-12-02');
        $b = $this->expense('madhouse films ', 800, '2026-03-02');
        $other = $this->expense('Madhouse Films LLC', 50, '2026-03-02');

        $this->actingAs(User::factory()->create())->postJson('/api/vendors', ['name' => 'Madhouse Films', 'is_1099' => true])
            ->assertOk()->assertJsonPath('linked', 2)->assertJsonPath('vendor.form_1099', 'nec');

        $id = Vendor::sole()->id;
        $this->assertSame($id, $a->fresh()->vendor_id);
        $this->assertSame($id, $b->fresh()->vendor_id);
        $this->assertNull($other->fresh()->vendor_id);
    }

    public function test_a_new_expense_picks_up_the_vendor_with_its_name_unless_one_is_given(): void
    {
        $films = Vendor::create(['name' => 'Madhouse Films']);
        $landlord = Vendor::create(['name' => 'Jacksonand13 LLC']);

        $this->assertSame($films->id, $this->expense('MADHOUSE FILMS', 100, '2026-12-01')->vendor_id);
        $this->assertSame($landlord->id, $this->expense('Madhouse Films', 100, '2026-12-01', extra: ['vendor_id' => $landlord->id])->vendor_id);
        $this->assertNull($this->expense('Someone else', 100, '2026-12-01')->vendor_id);
    }

    public function test_a_vendor_can_be_taken_off_an_expense(): void
    {
        $films = Vendor::create(['name' => 'Madhouse Films']);
        $expense = $this->expense('Madhouse Films', 100, '2026-12-01');
        $this->assertSame($films->id, $expense->vendor_id);

        $this->actingAs(User::factory()->create())->putJson("/api/expenses/{$expense->id}", ['vendor_id' => null])->assertOk();

        $this->assertNull($expense->fresh()->vendor_id);
    }

    public function test_a_rule_sets_the_vendor(): void
    {
        $linode = Vendor::create(['name' => 'Akamai (Linode)']);
        $rule = ExpenseRule::create(['match' => 'linode', 'vendor_id' => $linode->id]);
        $expense = new Expense(['name' => 'LINODE . AKAMAI']);

        $this->assertSame($linode->id, $rule->applyTo($expense)->vendor_id);
    }

    // Only check/ACH counts, in the year; card payments are on the card
    // company's 1099-K. 2026 payments need $2,000.
    public function test_the_1099_report_totals_check_payments_for_the_year(): void
    {
        $films = Vendor::create(['name' => 'Madhouse Films', 'is_1099' => true, 'form_1099' => 'nec']);
        $designer = Vendor::create(['name' => 'Freelance Designer', 'is_1099' => true, 'form_1099' => 'nec']);
        $landlord = Vendor::create(['name' => 'Jacksonand13 LLC']);
        $this->expense('Madhouse Films', 1500, '2026-02-01');
        $this->expense('Madhouse Films', 1200, '2026-12-02');
        $this->expense('Madhouse Films', 900, '2025-12-30');
        $this->expense('Madhouse Films', 5000, '2026-06-01', 'capital_one_card');
        $this->expense('Freelance Designer', 1999.99, '2026-05-01');
        foreach (range(1, 12) as $month) {
            $this->expense('Jacksonand13 LLC', 3500, sprintf('2026-%02d-03', $month));
        }

        $rows = (new Vendors1099Report(2026))->rows()->keyBy('name');

        $this->assertSame(270000, $rows['Madhouse Films']['checking_cents']);
        $this->assertSame(500000, $rows['Madhouse Films']['card_cents']);
        $this->assertTrue($rows['Madhouse Films']['needs_1099']);
        $this->assertTrue($rows['Madhouse Films']['missing_w9']);
        $this->assertFalse($rows['Freelance Designer']['needs_1099'], 'under $2,000');
        $this->assertTrue($rows['Jacksonand13 LLC']['review'], 'paid $42,000, not marked');
        $this->assertSame(600, Vendor::threshold(2025));

        $csv = (new Vendors1099Report(2026))->csvRows();
        $this->assertCount(3, $csv, 'header and the two 1099 vendors');
        $this->assertSame(['Madhouse Films', 'Madhouse Films', '1099-NEC', '', '', 'No', '2700.00', '5000.00', 'Yes'], $csv[2]);
    }

    public function test_unassigned_checking_payments_are_suggested(): void
    {
        $this->expense('Jacksonand13 LLC', 3500, '2026-12-03');
        $this->expense('Jacksonand13 LLC', 3500, '2026-11-03');
        $this->expense('Adobe', 54.99, '2026-11-03', 'capital_one_card');

        $unassigned = (new Vendors1099Report(2026))->unassigned();

        $this->assertSame([['name' => 'Jacksonand13 LLC', 'count' => 2, 'checking_cents' => 700000]], $unassigned->all());
    }

    public function test_a_w9_is_kept_privately_and_served_to_staff(): void
    {
        Storage::fake(config('filesystems.private_disk'));
        $user = User::factory()->create();
        $vendor = Vendor::create(['name' => 'Madhouse Films', 'is_1099' => true]);

        $this->actingAs($user)->post("/api/vendors/{$vendor->id}/w9", ['w9' => UploadedFile::fake()->create('w9.pdf', 100, 'application/pdf')])
            ->assertOk()->assertJsonPath('has_w9', true)->assertJsonMissingPath('w9_path');
        Storage::disk(config('filesystems.private_disk'))->assertExists($vendor->fresh()->w9_path);
        $this->actingAs($user)->get("/expenses/vendors/{$vendor->id}/w9")->assertOk();

        $this->actingAs($user)->deleteJson("/api/vendors/{$vendor->id}/w9")->assertOk()->assertJsonPath('has_w9', false);
    }

    public function test_the_vendors_page_and_csv(): void
    {
        $user = User::factory()->create();
        Vendor::create(['name' => 'Madhouse Films', 'is_1099' => true, 'form_1099' => 'nec']);
        $this->expense('Madhouse Films', 2500, '2026-03-01');

        $this->actingAs($user)->get('/expenses/vendors?year=2026')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Expenses/Vendors')->where('year', 2026)->where('threshold', 2000)->has('vendors', 1));
        $csv = $this->actingAs($user)->get('/expenses/vendors/1099.csv?year=2026')->assertOk()->streamedContent();
        $this->assertStringContainsString('"Madhouse Films","Madhouse Films",1099-NEC,,,No,2500.00,0.00,Yes', $csv);
    }

    public function test_names_are_unique(): void
    {
        Vendor::create(['name' => 'Madhouse Films']);
        $this->actingAs(User::factory()->create())->postJson('/api/vendors', ['name' => 'Madhouse Films'])->assertUnprocessable();
    }
}
