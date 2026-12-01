<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Invoices brought in from Bonsai, marked for good: Bonsai already
// emailed their clients, so the app never sends them automatic reminders
// (launch, Dec 2026) -- whatever happens to collecting_in_bonsai, and
// whatever number the import had to give one.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->boolean('from_bonsai')->default(false)->after('collecting_in_bonsai');
        });

        DB::table('invoices')
            ->whereIn('id', DB::table('import_records')->where('source', 'bonsai')->where('record_type', 'App\\Models\\Invoice')->select('record_id'))
            ->update(['from_bonsai' => true]);
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn('from_bonsai');
        });
    }
};
