<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Who the studio pays: each expense can name its vendor, and the ones that
// get a 1099 (contractors, a landlord) are totalled for the CPA each year.
// A W-9 is kept as its PDF; tax ID numbers aren't typed into the app.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendors', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('legal_name')->nullable();
            $table->string('email')->nullable();
            $table->text('address')->nullable();
            $table->boolean('is_1099')->default(false);
            $table->string('form_1099', 8)->nullable(); // nec | misc
            $table->string('w9_path')->nullable();
            $table->string('w9_filename')->nullable();
            $table->timestamp('w9_received_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::table('expenses', function (Blueprint $table) {
            $table->foreignId('vendor_id')->nullable()->after('project_id')->constrained()->nullOnDelete();
        });

        Schema::table('expense_rules', function (Blueprint $table) {
            $table->foreignId('vendor_id')->nullable()->after('project_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('expense_rules', fn (Blueprint $table) => $table->dropConstrainedForeignId('vendor_id'));
        Schema::table('expenses', fn (Blueprint $table) => $table->dropConstrainedForeignId('vendor_id'));
        Schema::dropIfExists('vendors');
    }
};
