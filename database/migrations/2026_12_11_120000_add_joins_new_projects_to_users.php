<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Put on every new project as it's created (Project::addDefaultTeam).
            // On for everyone: most projects involve the whole studio. Existing
            // projects are left as they are.
            $table->boolean('joins_new_projects')->default(true)->after('permissions');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('joins_new_projects');
        });
    }
};
