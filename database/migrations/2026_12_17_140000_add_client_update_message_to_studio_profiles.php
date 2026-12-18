<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// The message a new client update starts with ("Save as default" on an
// update changes it), seeded from the config default.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studio_profiles', function (Blueprint $table) {
            $table->longText('client_update_message')->nullable()->after('invoice_email_message');
        });

        DB::table('studio_profiles')->update(['client_update_message' => config('client_updates.default_message')]);
    }

    public function down(): void
    {
        Schema::table('studio_profiles', function (Blueprint $table) {
            $table->dropColumn('client_update_message');
        });
    }
};
