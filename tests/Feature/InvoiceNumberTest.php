<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InvoiceNumberTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_first_invoice_starts_at_2000(): void
    {
        $user = User::factory()->create();
        $company = Company::create(['name' => 'Alder & Finch Design']);

        $response = $this->actingAs($user)->postJson("/api/companies/{$company->id}/invoices", [
            'items' => [['description' => 'Design work', 'amount' => 1000]],
        ]);

        $response->assertCreated();
        $this->assertSame(2000, $response->json('invoice_number'));
    }

    public function test_invoice_numbers_increment_sequentially(): void
    {
        $user = User::factory()->create();
        $company = Company::create(['name' => 'Alder & Finch Design']);

        $first = $this->actingAs($user)->postJson("/api/companies/{$company->id}/invoices", [
            'items' => [['description' => 'Design work', 'amount' => 500]],
        ]);
        $second = $this->actingAs($user)->postJson("/api/companies/{$company->id}/invoices", [
            'items' => [['description' => 'More design work', 'amount' => 500]],
        ]);

        $this->assertSame(2000, $first->json('invoice_number'));
        $this->assertSame(2001, $second->json('invoice_number'));
    }

    public function test_invoice_numbers_are_visible_on_the_public_invoice_page(): void
    {
        $company = Company::create(['name' => 'Alder & Finch Design']);
        $invoice = $company->invoices()->create([
            'status' => 'sent', 'surcharge' => false, 'issued_on' => now(), 'due_on' => now()->addDays(30),
        ]);
        $invoice->items()->create(['description' => 'Design work', 'amount' => 1000]);

        $response = $this->get("/i/{$invoice->public_token}");

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->where('invoice.invoice_number', 2000));
    }

    public function test_imported_bonsai_numbers_stay_below_and_new_ones_start_at_2000(): void
    {
        $company = Company::create(['name' => 'Alder & Finch Design']);
        $bonsai = new Invoice(['company_id' => $company->id, 'status' => 'paid', 'issued_on' => '2026-11-01', 'due_on' => '2026-12-01']);
        $bonsai->forceFill(['invoice_number' => 1745])->save();

        $this->assertSame(2000, $company->invoices()->create(['status' => 'draft'])->invoice_number);
        $this->assertSame(2001, $company->invoices()->create(['status' => 'draft'])->invoice_number);
    }

    public function test_a_number_taken_at_the_same_moment_moves_to_the_next_one(): void
    {
        $company = Company::create(['name' => 'Alder & Finch Design']);
        $company->invoices()->create(['status' => 'draft']); // 2000

        // Another save picked 2000 just before this one wrote it.
        $raced = false;
        Invoice::creating(function (Invoice $invoice) use (&$raced) {
            if (! $raced) {
                $raced = true;
                $invoice->invoice_number = 2000;
            }
        });

        $this->assertSame(2001, $company->invoices()->create(['status' => 'draft'])->invoice_number);
        $this->assertSame(1, Invoice::where('invoice_number', 2000)->count());
    }

    public function test_a_given_number_that_is_taken_is_refused_not_changed(): void
    {
        $company = Company::create(['name' => 'Alder & Finch Design']);
        $company->invoices()->create(['status' => 'draft']); // 2000

        $this->expectException(UniqueConstraintViolationException::class);
        $taken = new Invoice(['company_id' => $company->id, 'status' => 'draft']);
        $taken->forceFill(['invoice_number' => 2000])->save();
    }
}
