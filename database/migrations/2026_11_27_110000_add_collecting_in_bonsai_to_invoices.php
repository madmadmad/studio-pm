<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// An invoice still unpaid when it came over from Bonsai: the client has
// Bonsai's email and pays through Bonsai, so the app sends it no reminders
// until the team moves its collection here (or records the payment).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->boolean('collecting_in_bonsai')->default(false)->after('reminders_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn('collecting_in_bonsai');
        });
    }
};
