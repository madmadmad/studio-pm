<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The studio's contract (its Agreement for Services, a PDF uploaded in
// Settings), linked from every proposal: accepting a proposal is agreeing to
// it. Each proposal keeps the version its client was sent and accepted, so a
// newer contract never changes what an earlier client agreed to. Old
// versions' files are kept for that reason.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studio_profiles', function (Blueprint $table) {
            $table->string('contract_path')->nullable();
            $table->string('contract_filename')->nullable();
            $table->timestamp('contract_updated_at')->nullable();
        });
        Schema::table('proposals', function (Blueprint $table) {
            $table->string('contract_path')->nullable()->after('disclaimer');
        });
    }

    public function down(): void
    {
        Schema::table('studio_profiles', function (Blueprint $table) {
            $table->dropColumn(['contract_path', 'contract_filename', 'contract_updated_at']);
        });
        Schema::table('proposals', function (Blueprint $table) {
            $table->dropColumn('contract_path');
        });
    }
};
