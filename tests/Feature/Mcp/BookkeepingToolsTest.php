<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Tools\AddStatementLineTool;
use App\Mcp\Tools\DraftJournalEntryTool;
use App\Mcp\Tools\Get1099ReportTool;
use App\Mcp\Tools\GetAccountActivityTool;
use App\Mcp\Tools\GetReconciliationTool;
use App\Mcp\Tools\LinkStatementLinesTool;
use App\Mcp\Tools\ListBookkeepingSetupTool;
use App\Mcp\Tools\ListExpensesTool;
use App\Mcp\Tools\SaveExpenseRuleTool;
use App\Mcp\Tools\SaveVendorTool;
use App\Mcp\Tools\UpdateExpenseTool;
use App\Models\Account;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\JournalEntryDraft;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Ledger;
use App\Services\Reconciliation\Reconciler;
use Illuminate\Testing\Fluent\AssertableJson;

// The books through the studio connector: Liz sorting expenses and working
// a reconciliation; journal corrections only as drafts that Bill or the
// accountant posts.
class BookkeepingToolsTest extends McpTestCase
{
    private User $liz;

    protected function setUp(): void
    {
        parent::setUp();
        $this->liz = User::factory()->teamMember()->create(['name' => 'Liz', 'permissions' => ['expenses', 'bookkeeping']]);
    }

    private function expense(string $name, float $amount, string $date, string $account = 'capital_one_card', array $extra = []): Expense
    {
        return Expense::create(['name' => $name, 'amount' => $amount, 'date' => $date, 'billing_status' => 'unbilled', 'is_billable' => false, 'paid_from_account_id' => Account::forKey($account)->id, ...$extra]);
    }

    public function test_without_the_permissions_the_books_are_refused(): void
    {
        $this->as($this->sam)->tool(ListExpensesTool::class)->assertHasErrors();
        $this->as($this->sam)->tool(GetReconciliationTool::class)->assertHasErrors();
        $this->as($this->liz)->tool(ListBookkeepingSetupTool::class)->assertOk();
    }

    public function test_listing_and_sorting_an_expense(): void
    {
        $ads = ExpenseCategory::create(['name' => 'Advertising']);
        $charge = $this->expense('Google ADS2742264783', 500, '2026-12-07');
        $charge->forceFill(['plaid_transaction_id' => 't-1'])->saveQuietly();
        $this->expense('Rent', 3500, '2026-12-03', 'checking');

        $this->as($this->liz)->tool(ListExpensesTool::class, ['bank_feed_only' => true, 'uncategorized' => true])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json->where('count', 1)->where('total', 500)->where('expenses.0.source', 'bank feed')->etc());

        $this->as($this->liz)->tool(UpdateExpenseTool::class, [
            'expense_id' => $charge->id, 'name' => 'Google Ads', 'category_id' => $ads->id, 'project_id' => $this->mine->id, 'is_billable' => true,
        ])->assertOk();

        $charge->refresh();
        $this->assertSame(['Google Ads', $ads->id, $this->mine->id, true], [$charge->name, $charge->category_id, $charge->project_id, $charge->is_billable]);

        $this->as($this->liz)->tool(UpdateExpenseTool::class, ['expense_id' => $charge->id, 'project_id' => null])
            ->assertHasErrors(['A billable expense needs a project (and can\'t be split across clients).']);
    }

    public function test_vendors_rules_and_the_1099_report(): void
    {
        $this->expense('Madhouse Films', 2500, '2026-03-01', 'checking');
        $hosting = ExpenseCategory::create(['name' => 'Hosting']);
        $waiting = $this->expense('CLOUDFLARE', 107.96, '2026-12-07');
        $waiting->forceFill(['plaid_transaction_id' => 't-9'])->saveQuietly();

        $this->as($this->liz)->tool(SaveVendorTool::class, ['name' => 'Madhouse Films', 'gets_1099' => true])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json->where('expenses_linked', 1)->where('vendor.form_1099', '1099-NEC')->etc());

        $this->as($this->liz)->tool(SaveExpenseRuleTool::class, ['when_name_contains' => 'cloudflare', 'category_id' => $hosting->id, 'rename_to' => 'Cloudflare'])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json->where('charges_sorted_now', 1)->etc());
        $this->assertSame('Cloudflare', $waiting->fresh()->name);

        $this->as($this->liz)->tool(Get1099ReportTool::class, ['year' => 2026])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('threshold', 2000)
                ->where('vendors.0.name', 'Madhouse Films')
                ->where('vendors.0.needs_1099', true)
                ->where('vendors.0.missing_w9', true)
                ->etc());
    }

    public function test_working_a_reconciliation(): void
    {
        $checking = Account::forKey('checking');
        $ledger = app(Ledger::class);
        // Two invoice payments the bank deposited as one (too far apart for
        // the automatic matching); a charge never entered.
        $a = $ledger->post('2026-11-10', [['account' => 'checking', 'debit_cents' => 10000], ['account' => 'service_revenue', 'credit_cents' => 10000]], 'Payment on invoice #1');
        $b = $ledger->post('2026-11-10', [['account' => 'checking', 'debit_cents' => 5000], ['account' => 'service_revenue', 'credit_cents' => 5000]], 'Payment on invoice #2');
        $r = app(Reconciler::class)->start($checking, '2026-11-30', 15000 - 2500, [
            ['date' => '2026-11-23', 'cents' => 15000, 'description' => 'DEPOSIT'],
            ['date' => '2026-11-25', 'cents' => -2500, 'description' => 'CULLIGAN ACH'],
        ], $this->admin);

        $this->as($this->liz)->tool(GetReconciliationTool::class)
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('id', $r->id)
                ->where('difference', 125)
                ->has('unmatched_statement_lines', 2)
                ->has('unmatched_book_lines', 2)
                ->etc());

        $lineIds = [$a->lines->firstWhere('account_id', $checking->id)->id, $b->lines->firstWhere('account_id', $checking->id)->id];
        $this->as($this->liz)->tool(LinkStatementLinesTool::class, ['reconciliation_id' => $r->id, 'rows' => [1], 'line_ids' => $lineIds])
            ->assertHasErrors();
        $this->as($this->liz)->tool(LinkStatementLinesTool::class, ['reconciliation_id' => $r->id, 'rows' => [0], 'line_ids' => $lineIds])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json->where('difference_now', -25)->etc());

        $this->as($this->liz)->tool(AddStatementLineTool::class, ['reconciliation_id' => $r->id, 'row' => 1])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json->where('difference_now', 0)->etc());
        $this->assertSame(1, Expense::where('name', 'CULLIGAN ACH')->count());
    }

    public function test_a_journal_entry_is_only_drafted_and_bill_or_the_accountant_posts_it(): void
    {
        $checking = Account::forKey('checking');
        $clearing = Account::forKey('payroll_clearing');
        $r = app(Reconciler::class)->start($checking, '2026-12-31', -115188, [
            ['date' => '2026-12-02', 'cents' => -115188, 'description' => 'AMERICAN FUNDS INVESTMENT'],
        ], $this->admin);
        $lines = [['account_id' => $clearing->id, 'debit' => 1151.88], ['account_id' => $checking->id, 'credit' => 1151.88]];

        $this->as($this->liz)->tool(DraftJournalEntryTool::class, ['entry_date' => '2026-12-02', 'memo' => 'x', 'reason' => 'y', 'lines' => [['account_id' => $clearing->id, 'debit' => 10], ['account_id' => $checking->id, 'credit' => 9]]])
            ->assertHasErrors(['Debits ($10.00) and credits ($9.00) must be equal.']);

        $this->as($this->liz)->tool(DraftJournalEntryTool::class, [
            'entry_date' => '2026-12-02', 'memo' => 'Payroll: AMERICAN FUNDS (Bonsai pay run of Nov 30)', 'reason' => 'The retirement draw for the Nov 30 run.',
            'lines' => $lines, 'reconciliation_id' => $r->id, 'statement_row' => 0,
        ])->assertOk()->assertStructuredContent(fn (AssertableJson $json) => $json->where('posted', false)->etc());

        $draft = JournalEntryDraft::sole();
        $this->assertSame(0, $clearing->fresh()->netDebitCents(), 'nothing posted yet');

        // Liz can't post her own draft; the accountant (or Bill) can.
        auth()->shouldUse('web'); // the app's own sign-in from here, not the connector's
        $this->actingAs($this->liz, 'web')->postJson("/api/journal-drafts/{$draft->id}/post")->assertForbidden();
        $accountant = User::factory()->create(['role' => User::ROLE_ACCOUNTANT]);
        $this->app['auth']->forgetGuards(); // a fresh sign-in for the next request
        $this->actingAs($accountant, 'web')->postJson("/api/journal-drafts/{$draft->id}/post")->assertOk()->assertJsonPath('status', 'posted');

        $this->assertSame(115188, $clearing->fresh()->netDebitCents());
        $this->assertNotNull($r->fresh()->statement_rows[0]['line_id'], 'its statement line is matched');
        $this->assertSame(0, app(Reconciler::class)->summary($r->fresh())['difference_cents']);
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->admin, 'web')->postJson("/api/journal-drafts/{$draft->id}/discard")->assertStatus(422);

        $this->as($this->liz)->tool(GetAccountActivityTool::class, ['account' => 'payroll_clearing', 'from' => '2026-12-01', 'to' => '2026-12-31'])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json->where('count', 1)->where('lines.0.memo', 'Payroll: AMERICAN FUNDS (Bonsai pay run of Nov 30) (drafted by Liz)')->etc());
    }

    // A super admin can't approve their own draft: someone else reviews it.
    public function test_whoever_drafted_it_cant_post_it(): void
    {
        $draft = JournalEntryDraft::create(['entry_date' => '2026-12-02', 'memo' => 'Mine', 'lines' => [], 'created_by' => $this->admin->id]);

        $this->actingAs($this->admin, 'web')->postJson("/api/journal-drafts/{$draft->id}/post")->assertForbidden();
        $this->actingAs($this->admin, 'web')->get('/bookkeeping/journal')
            ->assertInertia(fn ($page) => $page->where('drafts.0.can_decide', false));
    }

    public function test_the_journal_page_shows_drafts(): void
    {
        JournalEntryDraft::create(['entry_date' => '2026-12-02', 'memo' => 'Waiting', 'lines' => [], 'created_by' => $this->liz->id]);

        $this->actingAs($this->admin, 'web')->get('/bookkeeping/journal')->assertOk()
            ->assertInertia(fn ($page) => $page->where('drafts.0.memo', 'Waiting')->where('canDecideDrafts', true));
    }
}
