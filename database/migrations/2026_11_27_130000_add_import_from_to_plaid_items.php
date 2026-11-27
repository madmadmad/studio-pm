<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A connected bank's charges come in from this date on: the history before
// it came over from Bonsai (bonsai:import), so the feed starts where that
// left off instead of pulling Plaid's ~90 days in again. And a bank charge
// can be matched to an expense the team already entered by hand.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plaid_items', function (Blueprint $table) {
            $table->date('import_from')->nullable()->after('institution_name');
        });
        // An expense the team entered that a bank charge was matched to (not
        // one the feed made): the bank's later changes never edit or delete it.
        Schema::table('expenses', function (Blueprint $table) {
            $table->boolean('plaid_matched')->default(false)->after('plaid_transaction_id');
        });
    }

    public function down(): void
    {
        Schema::table('plaid_items', function (Blueprint $table) {
            $table->dropColumn('import_from');
        });
        Schema::table('expenses', function (Blueprint $table) {
            $table->dropColumn('plaid_matched');
        });
    }
};
