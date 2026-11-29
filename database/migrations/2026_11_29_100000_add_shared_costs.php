<?php

use Database\Seeders\ChartOfAccountsSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Shared Costs: what the studio pays for Madhouse Films too (Google
// Workspace, Slack...) and bills on to it at cost. Its invoices' payments
// credit Shared Costs Recovered, an expense account, rather than income.
return new class extends Migration
{
    public function up(): void
    {
        (new ChartOfAccountsSeeder)->run();

        $account = DB::table('accounts')->where('system_key', 'shared_costs_recovered')->value('id');
        if (! DB::table('invoice_categories')->where('name', 'Shared Costs')->exists()) {
            DB::table('invoice_categories')->insert([
                'name' => 'Shared Costs', 'revenue_account_id' => $account, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    // Accounts and categories are never deleted; the rows stay.
    public function down(): void {}
};
