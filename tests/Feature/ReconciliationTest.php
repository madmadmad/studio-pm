<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BankReconciliation;
use App\Models\Expense;
use App\Models\JournalLine;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\ReconciliationDue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

// Monthly bank and card reconciliation (CPA review, Oct 2026).
class ReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Account $card;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create();
        $this->card = Account::forKey('capital_one_card');
        foreach ([['Adobe', 100, '2026-09-03'], ['Netlify', 50, '2026-09-10'], ['Figma', 20, '2026-09-28']] as [$name, $amount, $date]) {
            $this->actingAs($this->admin)->postJson('/api/expenses', ['name' => $name, 'amount' => $amount, 'date' => $date])->assertCreated();
        }
    }

    // September's card statement: two of the charges, and a credit the
    // books don't have. $145 owed at the end.
    private function startSeptember(?string $csv = null)
    {
        $csv ??= implode("\n", [
            'Transaction Date,Posted Date,Card No.,Description,Category,Debit,Credit',
            '2026-09-03,2026-09-04,7790,ADOBE,Software,100.00,',
            '2026-09-10,2026-09-11,7790,NETLIFY,Internet,50.00,',
            '2026-09-12,2026-09-13,7790,MOO PRINT,Other Services,,5.00',
        ]);

        return $this->actingAs($this->admin)->post('/api/reconciliations', [
            'account_id' => $this->card->id, 'statement_date' => '2026-09-30', 'ending_balance' => '145.00',
            'statement' => UploadedFile::fake()->createWithContent('card.csv', $csv),
        ], ['Accept' => 'application/json']);
    }

    private function page(int $id)
    {
        return $this->actingAs($this->admin)->get("/bookkeeping/reconcile/{$id}");
    }

    public function test_a_statement_is_matched_from_its_export_completed_and_then_fixed(): void
    {
        $id = $this->startSeptember()->assertOk()->json('id');

        // The export ticked its two charges; the credit is missing; Figma
        // (not on this statement) stays open.
        $this->page($id)->assertInertia(fn ($p) => $p
            ->where('summary.cleared_balance_cents', 15000)
            ->where('summary.difference_cents', -500)
            ->has('missing', 1)
            ->where('missing.0.description', 'MOO PRINT')
            ->where('lines', fn ($lines) => collect($lines)->where('cleared', true)->count() === 2 && collect($lines)->count() === 3));

        $this->actingAs($this->admin)->postJson("/api/reconciliations/{$id}/finish")
            ->assertUnprocessable()->assertJsonPath('message', 'It’s off by $5.00. What’s cleared has to come to the statement’s ending balance.');

        // Added from the statement: money back, ticked.
        $this->actingAs($this->admin)->postJson("/api/reconciliations/{$id}/rows/2/add")->assertNoContent();
        $this->assertSame('-5.00', Expense::where('name', 'MOO PRINT')->sole()->amount);
        $this->actingAs($this->admin)->postJson("/api/reconciliations/{$id}/finish")->assertNoContent();
        $this->assertNotNull(BankReconciliation::find($id)->completed_at);

        // Its entries are fixed now; one not on it isn't.
        $adobe = Expense::firstWhere('name', 'Adobe');
        $this->actingAs($this->admin)->putJson("/api/expenses/{$adobe->id}", ['amount' => 110])
            ->assertUnprocessable()->assertJsonPath('message', 'This is on the reconciled Capital One Card, Sep 30, 2026 statement, so it can\'t be changed. Reopen that reconciliation first.');
        $figma = Expense::firstWhere('name', 'Figma');
        $this->actingAs($this->admin)->putJson("/api/expenses/{$figma->id}", ['amount' => 25])->assertOk();

        // Reopened, it can be fixed.
        $this->actingAs($this->admin)->postJson("/api/reconciliations/{$id}/reopen")->assertNoContent();
        $this->actingAs($this->admin)->putJson("/api/expenses/{$adobe->id}", ['amount' => 110])->assertOk();
    }

    public function test_lines_are_ticked_by_hand_and_a_statement_in_progress_can_be_dropped(): void
    {
        $id = $this->actingAs($this->admin)->postJson('/api/reconciliations', [
            'account_id' => $this->card->id, 'statement_date' => '2026-09-30', 'ending_balance' => '150.00',
        ])->assertOk()->json('id');
        $lines = JournalLine::where('account_id', $this->card->id)->with('entry')->get()->keyBy(fn ($l) => $l->entry->memo);

        $this->actingAs($this->admin)->postJson("/api/reconciliations/{$id}/lines/{$lines['Adobe']->id}", ['cleared' => true])->assertJsonPath('difference_cents', 5000);
        $this->actingAs($this->admin)->postJson("/api/reconciliations/{$id}/lines/{$lines['Netlify']->id}", ['cleared' => true])->assertJsonPath('difference_cents', 0);

        $this->actingAs($this->admin)->deleteJson("/api/reconciliations/{$id}")->assertNoContent();
        $this->assertSame(0, JournalLine::whereNotNull('bank_reconciliation_id')->count());
    }

    public function test_an_entry_looked_at_and_not_on_the_statement_is_marked_for_this_statement_only(): void
    {
        $id = $this->startSeptember()->json('id');
        $figma = JournalLine::where('account_id', $this->card->id)->whereHas('entry', fn ($q) => $q->where('memo', 'Figma'))->sole();
        $adobe = JournalLine::where('account_id', $this->card->id)->whereHas('entry', fn ($q) => $q->where('memo', 'Adobe'))->sole();

        $this->actingAs($this->admin)->postJson("/api/reconciliations/{$id}/lines/{$figma->id}/checked", ['checked' => true])->assertNoContent();
        $this->page($id)->assertInertia(fn ($p) => $p->where('lines', fn ($lines) => collect($lines)->firstWhere('id', $figma->id)['checked'] === true));

        // A ticked one is on the statement, so it can't be marked as not.
        $this->actingAs($this->admin)->postJson("/api/reconciliations/{$id}/lines/{$adobe->id}/checked", ['checked' => true])
            ->assertUnprocessable()->assertJsonPath('message', 'That entry is ticked as on the statement. Untick it first.');

        // Ticking it after all takes the mark off.
        $this->actingAs($this->admin)->postJson("/api/reconciliations/{$id}/lines/{$figma->id}", ['cleared' => true])->assertOk();
        $this->assertNull(BankReconciliation::find($id)->checked_line_ids);

        // The accountant can't mark anything.
        $accountant = User::factory()->create(['role' => User::ROLE_ACCOUNTANT]);
        $this->actingAs($accountant)->postJson("/api/reconciliations/{$id}/lines/{$figma->id}/checked", ['checked' => false])->assertForbidden();
    }

    // A category picked for a ticked expense reposts it: the undo and the
    // new line come along onto the statement in progress.
    public function test_a_ticked_expense_reposted_mid_statement_keeps_the_statement_tidy(): void
    {
        $id = $this->startSeptember()->json('id');
        $adobe = Expense::firstWhere('name', 'Adobe');
        $category = \App\Models\ExpenseCategory::create(['name' => 'Subs', 'color' => '#595F64', 'account_id' => Account::where('name', 'Subcontractors')->value('id')]);

        $this->actingAs($this->admin)->putJson("/api/expenses/{$adobe->id}", ['category_id' => $category->id])->assertOk();

        $adobeLines = JournalLine::where('account_id', $this->card->id)->whereHas('entry', fn ($q) => $q->where('source_type', $adobe->getMorphClass())->where('source_id', $adobe->id))->get();
        $this->assertCount(3, $adobeLines);
        $this->assertTrue($adobeLines->every(fn ($l) => $l->bank_reconciliation_id === $id));
        $this->page($id)->assertInertia(fn ($p) => $p->where('summary.difference_cents', -500));
    }

    // One reposted after its statement was ticked and then finished (before
    // the above): next month ticks the undo and the new line together.
    public function test_an_undo_and_its_repost_left_from_a_finished_statement_tick_together_next_month(): void
    {
        $id = $this->startSeptember()->json('id');
        $adobe = Expense::firstWhere('name', 'Adobe');
        $category = \App\Models\ExpenseCategory::create(['name' => 'Subs', 'color' => '#595F64', 'account_id' => Account::where('name', 'Subcontractors')->value('id')]);
        $this->actingAs($this->admin)->putJson("/api/expenses/{$adobe->id}", ['category_id' => $category->id])->assertOk();
        // As it was before: only the original line ticked.
        $entries = \App\Models\JournalEntry::where('source_type', $adobe->getMorphClass())->where('source_id', $adobe->id)->orderBy('id')->get();
        JournalLine::whereIn('journal_entry_id', $entries->slice(1)->pluck('id'))->where('account_id', $this->card->id)->get()->each->update(['bank_reconciliation_id' => null]);
        $this->actingAs($this->admin)->postJson("/api/reconciliations/{$id}/rows/2/add")->assertNoContent();
        $this->actingAs($this->admin)->postJson("/api/reconciliations/{$id}/finish")->assertNoContent();

        $next = $this->actingAs($this->admin)->postJson('/api/reconciliations', ['account_id' => $this->card->id, 'statement_date' => '2026-10-15', 'ending_balance' => '145.00'])->json('id');

        // Figma waits; the undo and the repost are ticked.
        $this->page($next)->assertInertia(fn ($p) => $p
            ->where('lines', fn ($lines) => collect($lines)->where('cleared', true)->count() === 2 && collect($lines)->count() === 3)
            ->where('summary.difference_cents', 0));
    }

    public function test_the_next_statement_starts_where_the_last_ended(): void
    {
        $id = $this->startSeptember()->json('id');
        $this->actingAs($this->admin)->postJson("/api/reconciliations/{$id}/rows/2/add");
        $this->actingAs($this->admin)->postJson("/api/reconciliations/{$id}/finish")->assertNoContent();

        $this->actingAs($this->admin)->postJson('/api/reconciliations', ['account_id' => $this->card->id, 'statement_date' => '2026-09-15', 'ending_balance' => '0'])
            ->assertUnprocessable()->assertJsonPath('message', 'Capital One Card is reconciled through Sep 30, 2026. Pick a later statement date.');
        $next = $this->actingAs($this->admin)->postJson('/api/reconciliations', ['account_id' => $this->card->id, 'statement_date' => '2026-10-15', 'ending_balance' => '165.00'])->json('id');

        // Figma is still waiting; $145 carried over.
        $this->page($next)->assertInertia(fn ($p) => $p->where('summary.starting_cents', 14500)->has('lines', 1));
    }

    public function test_history_is_reconciled_in_one_step_at_cutover(): void
    {
        $this->artisan('reconcile:through', ['account' => 'capital_one_card', 'date' => '2026-09-30', 'balance' => '100'])
            ->expectsOutputToContain('The books come to $170.00')->assertFailed();
        $this->assertSame(0, BankReconciliation::count());

        $this->artisan('reconcile:through', ['account' => 'capital_one_card', 'date' => '2026-09-30', 'balance' => '170'])
            ->expectsOutputToContain('3 lines')->assertSuccessful();
    }

    public function test_a_deposit_missing_from_checking_is_added_as_income(): void
    {
        $checking = Account::forKey('checking');
        $id = $this->actingAs($this->admin)->post('/api/reconciliations', [
            'account_id' => $checking->id, 'statement_date' => '2026-09-30', 'ending_balance' => '250.00',
            'statement' => UploadedFile::fake()->createWithContent('bank.csv', "Date,Description,Comments,Check Number,Amount,Balance\n09/20/2026,Mobile deposit,,,$250.00,$250.00\n09/29/2026,Card fee (Pending),,,-$5.00,\n"),
        ], ['Accept' => 'application/json'])->assertOk()->json('id');

        $this->page($id)->assertInertia(fn ($p) => $p->has('missing', 1, fn ($row) => $row->where('cents', 25000)->etc()));
        $this->actingAs($this->admin)->postJson("/api/reconciliations/{$id}/rows/0/add")->assertNoContent();

        $this->assertSame(25000, $checking->netDebitCents());
        $this->assertSame('Mobile deposit', Transaction::sole()->description);
        $this->actingAs($this->admin)->postJson("/api/reconciliations/{$id}/finish")->assertNoContent();
    }

    public function test_a_deposit_of_several_payments_and_an_undone_entry_are_ticked_for_you(): void
    {
        $checking = Account::forKey('checking');
        $income = fn (string $amount, string $date, string $description) => Transaction::create([
            'type' => 'income', 'amount' => $amount, 'category' => 'Other income', 'description' => $description, 'occurred_on' => $date, 'deposit_account_id' => $checking->id,
        ]);
        // Two checks deposited together.
        $income('300.00', '2026-09-10', 'Check A');
        $income('200.00', '2026-09-11', 'Check B');
        // A payment recorded, then corrected: reversed and posted again.
        $income('140.00', '2026-09-05', 'Films')->update(['amount' => '145.00']);
        // Four that make $100 two ways (and out of the $500's 10 days, or
        // they'd make it ambiguous too): left to tick by hand.
        foreach (['60.00', '40.00', '70.00', '30.00'] as $amount) {
            $income($amount, '2026-09-25', "Small {$amount}");
        }

        $id = $this->actingAs($this->admin)->post('/api/reconciliations', [
            'account_id' => $checking->id, 'statement_date' => '2026-09-30', 'ending_balance' => '745.00',
            'statement' => UploadedFile::fake()->createWithContent('bank.csv', implode("\n", [
                'Date,Description,Comments,Check Number,Amount,Balance',
                '09/06/2026,Ramp payment,,,$145.00,',
                '09/12/2026,Mobile deposit,,,$500.00,',
                '09/26/2026,Mobile deposit,,,$100.00,',
            ])),
        ], ['Accept' => 'application/json'])->assertOk()->json('id');

        $cleared = JournalLine::where('bank_reconciliation_id', $id)->with('entry')->get();
        $this->assertEqualsCanonicalizing(['Check A', 'Check B', 'Films', 'Films', 'Films'], $cleared->map(fn ($l) => $l->entry->memo === null ? null : (str_starts_with($l->entry->memo, 'Reverses') ? 'Films' : $l->entry->memo))->all());
        $this->page($id)->assertInertia(fn ($p) => $p
            ->where('summary.cleared_balance_cents', 64500)
            ->where('summary.difference_cents', 10000)
            ->has('missing', 1, fn ($row) => $row->where('cents', 10000)->etc()));
    }

    public function test_the_accountant_sees_reconciliations_but_changes_nothing(): void
    {
        $id = $this->startSeptember()->json('id');
        $accountant = User::factory()->create(['role' => User::ROLE_ACCOUNTANT]);

        $this->actingAs($accountant)->get('/bookkeeping/reconcile')->assertOk();
        $this->actingAs($accountant)->get("/bookkeeping/reconcile/{$id}")->assertOk();
        $this->actingAs($accountant)->get("/bookkeeping/reconcile/{$id}.csv")->assertOk();
        $this->actingAs($accountant)->postJson("/api/reconciliations/{$id}/finish")->assertForbidden();
    }

    public function test_the_bookkeepers_are_reminded_of_accounts_not_reconciled(): void
    {
        Notification::fake();

        $this->artisan('reconcile:remind')->assertSuccessful();

        Notification::assertSentTo($this->admin, ReconciliationDue::class, fn (ReconciliationDue $n) => str_contains($n->toArray($this->admin)['message'], 'Capital One Card (never)'));
    }

    public function test_a_dropped_statement_goes_back_to_the_list_and_other_misses_have_a_way_out(): void
    {
        $id = $this->startSeptember()->json('id');
        $this->actingAs($this->admin)->deleteJson("/api/reconciliations/{$id}")->assertNoContent();

        // Reloaded after it was dropped: the list, not a dead end.
        $this->page($id)->assertRedirect('/bookkeeping/reconcile');

        // Any other page that isn't there: Back, and home.
        $this->actingAs($this->admin)->get('/no-such-page')->assertNotFound()
            ->assertSee('Page not found')->assertSee('Go back')->assertSee('Go home')->assertSee('href="/"', false);
        $this->get('/portal/no-such-page')->assertNotFound()->assertSee('Go to the portal')->assertSee('href="/portal"', false);
    }
}
