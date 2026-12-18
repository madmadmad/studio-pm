<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Client updates: one message about the servers (updates, vulnerabilities,
// patches) emailed to the hosting contacts picked for it, each their own
// email. A draft keeps the contacts picked; once sent, each email is a
// recipient row with its name and address as they were. A contact who
// unsubscribes gets no more.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_updates', function (Blueprint $table) {
            $table->id();
            $table->string('subject')->default('');
            $table->longText('body')->nullable();
            $table->json('contact_ids')->nullable();
            $table->string('status')->default('draft');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
        });

        Schema::create('client_update_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_update_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('email');
            $table->string('company_name')->nullable();
            $table->string('status')->default('pending');
            $table->string('error')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
        });

        Schema::table('contacts', function (Blueprint $table) {
            $table->timestamp('updates_unsubscribed_at')->nullable()->after('is_hosting');
        });
    }

    public function down(): void
    {
        Schema::table('contacts', fn (Blueprint $table) => $table->dropColumn('updates_unsubscribed_at'));
        Schema::dropIfExists('client_update_recipients');
        Schema::dropIfExists('client_updates');
    }
};
