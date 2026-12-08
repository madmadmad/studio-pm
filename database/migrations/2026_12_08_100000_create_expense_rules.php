<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// What to do with a bank charge whose name contains some text ("Google
// Ads" → Advertising, Mercy's project, billable): set as it comes in from
// the bank feed, or dismiss it.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_rules', function (Blueprint $table) {
            $table->id();
            $table->string('match');
            $table->string('name')->nullable();
            $table->foreignId('category_id')->nullable()->constrained('expense_categories')->nullOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('is_billable')->default(false);
            $table->boolean('dismiss')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_rules');
    }
};
