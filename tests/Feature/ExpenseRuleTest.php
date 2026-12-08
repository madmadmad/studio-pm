<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\ExpenseRule;
use App\Models\PlaidItem;
use App\Models\Project;
use App\Models\User;
use App\Services\PlaidSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ExpenseRuleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.plaid' => ['client_id' => 'client', 'secret' => 'secret', 'env' => 'sandbox']]);
    }

    private function charge(string $id, string $name, float $amount = 500, string $merchant = ''): array
    {
        return [
            'transaction_id' => $id, 'account_id' => 'acc-1', 'amount' => $amount, 'iso_currency_code' => 'USD',
            'date' => '2026-12-04', 'name' => $name, 'merchant_name' => $merchant, 'pending' => false,
            'personal_finance_category' => ['primary' => 'GENERAL_SERVICES'],
        ];
    }

    private function sync(array $added): array
    {
        Http::fake(['*/transactions/sync' => Http::response([
            'added' => $added, 'modified' => [], 'removed' => [],
            'accounts' => [['account_id' => 'acc-1', 'name' => 'Spark Cash', 'mask' => '7035', 'type' => 'credit']],
            'next_cursor' => 'c-1', 'has_more' => false,
        ])]);

        return app(PlaidSync::class)->sync(PlaidItem::create(['item_id' => 'item-1', 'access_token' => 'access-1', 'institution_name' => 'Capital One', 'import_from' => '2026-12-01']));
    }

    private function project(): Project
    {
        return Project::create(['company_id' => Company::create(['name' => 'Mercy College'])->id, 'name' => 'Digital Advertising']);
    }

    public function test_a_charge_comes_in_sorted_by_its_rule(): void
    {
        $ads = ExpenseCategory::create(['name' => 'Advertising']);
        $project = $this->project();
        ExpenseRule::create(['match' => 'google ads', 'name' => 'Google Ads', 'category_id' => $ads->id, 'project_id' => $project->id, 'is_billable' => true]);

        $this->sync([$this->charge('t-1', 'Google ADS2742264783')]);

        $expense = Expense::sole();
        $this->assertSame('Google Ads', $expense->name);
        $this->assertSame($ads->id, $expense->category_id);
        $this->assertSame($project->id, $expense->project_id);
        $this->assertTrue($expense->is_billable);
    }

    public function test_the_longest_match_wins_and_merchant_names_count(): void
    {
        $software = ExpenseCategory::create(['name' => 'Software']);
        $ads = ExpenseCategory::create(['name' => 'Advertising']);
        ExpenseRule::create(['match' => 'Google', 'category_id' => $ads->id]);
        ExpenseRule::create(['match' => 'Google Workspace', 'category_id' => $software->id]);

        $this->sync([$this->charge('t-1', 'GOOGLE *WS_MADMA', 234.73, 'Google Workspace')]);

        $this->assertSame($software->id, Expense::sole()->category_id);
    }

    public function test_a_dismiss_rule_keeps_the_charge_out_for_good(): void
    {
        ExpenseRule::create(['match' => 'CAPITAL ONE AUTOPAY', 'dismiss' => true]);

        $result = $this->sync([$this->charge('t-1', 'Capital One Autopay Pymt', 95)]);

        $this->assertSame(0, $result['added']);
        $this->assertSame(0, Expense::count());
        $this->assertDatabaseHas('plaid_dismissals', ['transaction_id' => 't-1']);
    }

    public function test_one_entered_by_hand_is_matched_not_ruled(): void
    {
        $ads = ExpenseCategory::create(['name' => 'Advertising']);
        ExpenseRule::create(['match' => 'google', 'category_id' => $ads->id, 'name' => 'Renamed']);
        $entered = Expense::create(['name' => 'Google ads by hand', 'amount' => 500, 'date' => '2026-12-04', 'billing_status' => 'unbilled', 'is_billable' => false]);

        $this->sync([$this->charge('t-1', 'Google ADS')]);

        $this->assertSame('Google ads by hand', $entered->fresh()->name);
        $this->assertNull($entered->fresh()->category_id);
    }

    public function test_saving_a_rule_sorts_waiting_bank_charges_only(): void
    {
        $ads = ExpenseCategory::create(['name' => 'Advertising']);
        $project = $this->project();
        $waiting = Expense::create(['name' => 'Facebook Ads', 'amount' => 700, 'date' => '2026-12-04', 'billing_status' => 'unbilled', 'is_billable' => false]);
        $waiting->forceFill(['plaid_transaction_id' => 't-1'])->saveQuietly();
        $sorted = Expense::create(['name' => 'Facebook Ads', 'amount' => 43.71, 'date' => '2026-12-05', 'billing_status' => 'unbilled', 'is_billable' => false, 'category_id' => ExpenseCategory::create(['name' => 'Other'])->id]);
        $sorted->forceFill(['plaid_transaction_id' => 't-2'])->saveQuietly();
        $byHand = Expense::create(['name' => 'Facebook Ads', 'amount' => 10, 'date' => '2026-12-05', 'billing_status' => 'unbilled', 'is_billable' => false]);

        $response = $this->actingAs(User::factory()->create())->postJson('/api/expense-rules', [
            'match' => 'facebook', 'category_id' => $ads->id, 'project_id' => $project->id, 'is_billable' => true,
        ])->assertOk()->assertJsonPath('applied', 1);

        $this->assertSame($ads->id, $waiting->fresh()->category_id);
        $this->assertTrue($waiting->fresh()->is_billable);
        $this->assertNotSame($ads->id, $sorted->fresh()->category_id, 'already sorted by someone');
        $this->assertNull($byHand->fresh()->category_id, 'not from the bank');

        $id = $response->json('rule.id');
        $this->actingAs(User::factory()->create())->getJson('/api/expense-rules')->assertOk()->assertJsonPath('0.match', 'facebook');
        $this->actingAs(User::factory()->create())->deleteJson("/api/expense-rules/{$id}")->assertNoContent();
        $this->assertSame(0, ExpenseRule::count());
    }

    public function test_billable_needs_a_project(): void
    {
        $this->actingAs(User::factory()->create())->postJson('/api/expense-rules', ['match' => 'adobe', 'is_billable' => true])
            ->assertOk()->assertJsonPath('rule.is_billable', false);
    }
}
