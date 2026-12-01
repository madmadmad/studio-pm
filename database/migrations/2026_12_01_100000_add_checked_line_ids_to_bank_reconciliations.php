<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The entries looked at on a statement and found not to be on it (a
// payment the bank hasn't deposited yet, say), so nobody looks them up
// again while ticking.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_reconciliations', function (Blueprint $table) {
            $table->json('checked_line_ids')->nullable()->after('statement_rows');
        });
    }

    public function down(): void
    {
        Schema::table('bank_reconciliations', function (Blueprint $table) {
            $table->dropColumn('checked_line_ids');
        });
    }
};
