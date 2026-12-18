<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A client's hosting contact: who hears about their servers (updates,
// vulnerabilities, patches). On top of primary and billing, any number per
// client, and a client can have none.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->boolean('is_hosting')->default(false)->after('is_billing');
        });
    }

    public function down(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropColumn('is_hosting');
        });
    }
};
