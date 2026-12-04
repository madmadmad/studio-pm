<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The Linode servers the hosting bills list, and who each is for, so a
// month's bill splits by its own lines (App\Services\LinodeBillSplit).
// A server is one client's, Not billed (ours, or hosted free), or shared:
// its sites say who's on it, and its cost divides evenly between them.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hosting_servers', function (Blueprint $table) {
            $table->id();
            // Which Linode account it's on (config services.linode.tokens).
            $table->string('account');
            $table->unsignedBigInteger('linode_id');
            $table->string('label');
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('not_billed')->default(false);
            $table->boolean('shared')->default(false);
            // The latest invoice it was on: older ones are retired.
            $table->date('last_billed_on')->nullable();
            $table->timestamps();
            $table->unique(['account', 'linode_id']);
        });

        // The sites on a shared server: one share per client (several sites
        // of one client still one share); a null client is Not billed.
        Schema::create('hosting_server_sites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hosting_server_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hosting_server_sites');
        Schema::dropIfExists('hosting_servers');
    }
};
