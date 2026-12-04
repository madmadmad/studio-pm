<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\HostingServer;
use App\Models\User;
use App\Services\LinodeBillSplit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

// Linode charges split by their own invoice lines (LinodeBillSplit,
// hosting:split-linode), against a faked Linode API.
class LinodeBillSplitTest extends TestCase
{
    use RefreshDatabase;

    private Company $acme;

    private Company $bolt;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.linode.tokens' => ['main' => 'main-token', 'andersons' => 'andersons-token']]);
        $this->acme = Company::create(['name' => 'Acme Co']);
        $this->bolt = Company::create(['name' => 'Bolt Inc']);
    }

    // Main: invoice #1 of $40.00 on Dec 1 -- Acme's server and its backup,
    // a shared server ($10, three owners: Acme twice, Bolt, Not billed),
    // and our own. The Andersons' account: invoice #9 of $5.00.
    private function fakeLinode(array $extraLines = []): void
    {
        $lines = [
            ['label' => 'Linode 2GB - acme-site (100)', 'total' => 12.00],
            ['label' => 'Backup Service Linode 2GB - acme-site (100)', 'total' => 2.50],
            ['label' => 'Linode 4GB - madhouse-web-1 (200)', 'total' => 10.00],
            ['label' => 'studio-pm (300)', 'total' => 15.50],
            ['label' => 'Nanode 1GB - gone (400)', 'total' => 0.00],
            ...$extraLines,
        ];
        Http::fake(function ($request) use ($lines, $extraLines) {
            $main = $request->header('Authorization')[0] === 'Bearer main-token';

            return match (true) {
                str_contains($request->url(), '/account/invoices/1/items') => Http::response(['data' => $lines, 'pages' => 1]),
                str_contains($request->url(), '/account/invoices/9/items') => Http::response(['data' => [['label' => 'Linode 2GB - andersons-food (500)', 'total' => 5.00]], 'pages' => 1]),
                str_contains($request->url(), '/account/invoices') => Http::response(['data' => $main
                    ? [['id' => 1, 'date' => '2026-12-01T05:48:01', 'total' => 40.0 + array_sum(array_column($extraLines, 'total'))]]
                    : [['id' => 9, 'date' => '2026-12-01T05:49:58', 'total' => 5.0]], 'pages' => 1]),
            };
        });
    }

    private function servers(): void
    {
        HostingServer::create(['account' => 'main', 'linode_id' => 100, 'label' => 'acme-site', 'company_id' => $this->acme->id]);
        $shared = HostingServer::create(['account' => 'main', 'linode_id' => 200, 'label' => 'madhouse-web-1', 'shared' => true]);
        $shared->sites()->createMany([
            ['name' => 'acme.com', 'company_id' => $this->acme->id],
            ['name' => 'acme.guide', 'company_id' => $this->acme->id],
            ['name' => 'bolt.com', 'company_id' => $this->bolt->id],
            ['name' => 'madmadmad.com', 'company_id' => null],
        ]);
        HostingServer::create(['account' => 'main', 'linode_id' => 300, 'label' => 'studio-pm', 'not_billed' => true]);
        HostingServer::create(['account' => 'main', 'linode_id' => 400, 'label' => 'gone', 'not_billed' => true]);
        HostingServer::create(['account' => 'andersons', 'linode_id' => 500, 'label' => 'andersons-food', 'company_id' => $this->bolt->id]);
    }

    private function charge(float $amount, string $date = '2026-12-03', string $name = 'LINODE . AKAMAI'): Expense
    {
        $hosting = ExpenseCategory::firstOrCreate(['name' => 'Hosting']);

        return Expense::create(['name' => $name, 'amount' => $amount, 'currency' => 'USD', 'date' => $date, 'category_id' => $hosting->id, 'is_billable' => false, 'billing_status' => 'unbilled']);
    }

    public function test_a_line_names_its_server(): void
    {
        $this->assertSame([22450477, 'sn-law'], LinodeBillSplit::server('Backup Service Linode 2GB - sn-law (22450477)'));
        $this->assertSame([3222427, 'RamgeAcres'], LinodeBillSplit::server('Nanode 1GB (pending upgrade) - RamgeAcres (3222427)'));
        $this->assertSame([105403297, 'studio-pm'], LinodeBillSplit::server('studio-pm (105403297)'));
        $this->assertSame([109274123, 'goodgrief-Ubuntu-20.04-LTS-Di-us-southeast'], LinodeBillSplit::server('Dedicated 4GB - goodgrief-Ubuntu-20.04-LTS-Di-us-southeast (109274123)'));
    }

    // Each line to its server's client; the shared server's $10 three
    // ways (Acme once for two sites, Bolt, Not billed), the odd cent to
    // one of them so the shares add up to the charge.
    public function test_a_charge_splits_by_its_invoice_lines(): void
    {
        $this->servers();
        $this->fakeLinode();
        $bill = $this->charge(40.00);

        $plan = app(LinodeBillSplit::class)->plan($bill);

        $this->assertSame('split', $plan['status']);
        $this->assertSame(1, $plan['invoice']['id']);
        $this->assertEquals([$this->acme->id => 1783, $this->bolt->id => 334, '' => 1883], $plan['shares']);
        $this->assertSame(4000, array_sum($plan['shares']));

        app(LinodeBillSplit::class)->save($bill, $plan['shares']);
        $this->assertEquals(['17.83', '3.34', '18.83'], [
            $bill->splits()->where('company_id', $this->acme->id)->value('amount'),
            $bill->splits()->where('company_id', $this->bolt->id)->value('amount'),
            $bill->splits()->whereNull('company_id')->value('amount'),
        ]);
    }

    // The smaller charge matches the Andersons' account's invoice.
    public function test_the_other_account_is_matched_by_total(): void
    {
        $this->servers();
        $this->fakeLinode();

        $plan = app(LinodeBillSplit::class)->plan($this->charge(5.00));

        $this->assertSame('andersons', $plan['account']);
        $this->assertEquals([$this->bolt->id => 500], $plan['shares']);
    }

    // A server nobody's said yet holds the bill back, and joins the list.
    public function test_an_unassigned_server_holds_the_bill(): void
    {
        $this->servers();
        $this->fakeLinode([['label' => 'Linode 2GB - mystery (600)', 'total' => 7.00]]);

        $plan = app(LinodeBillSplit::class)->plan($this->charge(47.00));

        $this->assertSame('unassigned', $plan['status']);
        $this->assertSame(['mystery'], $plan['unassigned']);
        $this->assertFalse(HostingServer::where('linode_id', 600)->sole()->isAssigned());
    }

    public function test_a_charge_with_no_invoice_of_its_total_waits(): void
    {
        $this->servers();
        $this->fakeLinode();

        $this->assertSame('no_invoice', app(LinodeBillSplit::class)->plan($this->charge(41.00))['status']);
        $this->assertSame('no_invoice', app(LinodeBillSplit::class)->plan($this->charge(40.00, '2026-12-20'))['status'], 'more than a week after the invoice');
    }

    // The command splits the year's Linode charges (a dry run changes
    // nothing), puts Laravel Cloud to Not billed, and leaves a bill
    // already split alone unless --force.
    public function test_the_command_splits_the_years_charges(): void
    {
        $this->servers();
        $this->fakeLinode();
        $linode = $this->charge(40.00);
        $cloud = $this->charge(19.89, '2026-11-17', 'LARAVEL CLOUD');

        $this->artisan('hosting:split-linode', ['--year' => 2026, '--dry-run' => true])->expectsOutputToContain('Dry run')->assertSuccessful();
        $this->assertSame(0, $linode->splits()->count());

        $this->artisan('hosting:split-linode', ['--year' => 2026])->assertSuccessful();
        $this->assertSame(3, $linode->splits()->count());
        $this->assertEquals('19.89', $cloud->splits()->whereNull('company_id')->sole()->amount);

        $linode->splits()->delete();
        $linode->splits()->create(['company_id' => $this->acme->id, 'amount' => 40]);
        $this->artisan('hosting:split-linode', ['--year' => 2026])->assertSuccessful();
        $this->assertSame(1, $linode->splits()->count(), 'already split: left alone');
        $this->artisan('hosting:split-linode', ['--year' => 2026, '--force' => true])->assertSuccessful();
        $this->assertSame(3, $linode->splits()->count());
    }

    // The Servers page lists them; a server is assigned a client, Not
    // billed or Shared (then sites added, changed, removed) through the API.
    public function test_servers_are_assigned_on_the_servers_page(): void
    {
        $this->servers();
        $mystery = HostingServer::create(['account' => 'main', 'linode_id' => 600, 'label' => 'mystery']);
        $manager = User::factory()->create();

        $this->actingAs($manager)->get('/bookkeeping/hosting/servers')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Bookkeeping/HostingServers')->has('servers', 6)->has('companies', 2));

        $this->patchJson("/api/hosting-servers/{$mystery->id}", ['assign' => 'client', 'company_id' => $this->bolt->id])
            ->assertOk()->assertJson(['company_id' => $this->bolt->id, 'assigned' => true]);
        $this->patchJson("/api/hosting-servers/{$mystery->id}", ['assign' => 'client'])->assertUnprocessable();
        $this->patchJson("/api/hosting-servers/{$mystery->id}", ['assign' => 'not_billed'])->assertJson(['company_id' => null, 'not_billed' => true]);
        $this->postJson("/api/hosting-servers/{$mystery->id}/sites", ['name' => 'x.com'])->assertUnprocessable();

        $this->patchJson("/api/hosting-servers/{$mystery->id}", ['assign' => 'shared'])->assertJson(['shared' => true, 'not_billed' => false]);
        $site = $this->postJson("/api/hosting-servers/{$mystery->id}/sites", ['name' => 'acme.net', 'company_id' => $this->acme->id])
            ->assertOk()->assertJsonCount(1, 'sites')->json('sites.0.id');
        $this->patchJson("/api/hosting-server-sites/{$site}", ['company_id' => null])->assertJsonPath('sites.0.company_id', null);
        $this->deleteJson("/api/hosting-server-sites/{$site}")->assertJsonCount(0, 'sites');

        $this->patchJson("/api/hosting-servers/{$mystery->id}", ['assign' => null])->assertJson(['assigned' => false]);
    }
}
