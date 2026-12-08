<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A journal entry proposed but not posted (by Claude, through the studio
// connector): it waits on Bookkeeping > Journal until a super admin or
// the accountant posts or discards it. It can carry the statement line it
// settles, linked when it's posted.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('journal_entry_drafts', function (Blueprint $table) {
            $table->id();
            $table->date('entry_date');
            $table->string('memo');
            $table->text('reason')->nullable();
            $table->json('lines');
            $table->foreignId('bank_reconciliation_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('statement_row')->nullable();
            $table->string('status', 16)->default('pending'); // pending | posted | discarded
            $table->foreignId('journal_entry_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('journal_entry_drafts');
    }
};
