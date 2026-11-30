<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// An invoice or proposal goes to any number of the client's contacts
// (contact_ids, in order; contact_id stays the first, for greetings and
// older code). One that named a contact starts with that one -- an invoice
// also with the client's other billing contacts, who were CC'd on it until
// now, so it reaches the same people.
return new class extends Migration
{
    public function up(): void
    {
        foreach (['invoices', 'proposals'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->json('contact_ids')->nullable()->after('contact_id');
            });
            DB::table($table)->whereNotNull('contact_id')->orderBy('id')->each(function ($row) use ($table) {
                $ids = [(int) $row->contact_id];
                if ($table === 'invoices') {
                    $billing = DB::table('contacts')->where('company_id', $row->company_id)->where('is_billing', true)
                        ->whereNotNull('email')->where('email', '!=', '')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id);
                    $ids = array_values(array_unique([...$ids, ...$billing]));
                }
                DB::table($table)->where('id', $row->id)->update(['contact_ids' => json_encode($ids)]);
            });
        }
    }

    public function down(): void
    {
        foreach (['invoices', 'proposals'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('contact_ids'));
        }
    }
};
