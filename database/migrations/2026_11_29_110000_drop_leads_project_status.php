<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// No more Leads: a project is made with its proposal, so it starts out
// Estimated. Any project still in Leads moves there.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->string('status')->default('estimated')->change();
        });
        DB::table('projects')->where('status', 'leads')->update(['status' => 'estimated']);
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->string('status')->default('leads')->change();
        });
    }
};
