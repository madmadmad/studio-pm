<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Project tags (Brand, Website, Hosting...), a project any number of them:
// for finding projects, kept apart from invoice categories (which post to
// the ledger). Starts with the studio's tags from Bonsai.
return new class extends Migration
{
    // The tags and colors from Bonsai's project list.
    private const BONSAI_TAGS = [
        'Brand' => '#C8413A',
        'Collateral' => '#D3DE5A',
        'Digital Marketing' => '#7E1B4E',
        'Environmental' => '#9A7DCB',
        'Hosting' => '#4FA8EC',
        'Messaging' => '#4F8F45',
        'Project Management' => '#F3A43B',
        'Social Media' => '#E8873A',
        'Website' => '#1F4A9E',
        'Website Maintenance' => '#6DB5AC',
    ];

    public function up(): void
    {
        Schema::create('tags', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('color', 7); // a hex code
            $table->timestamps();
        });

        Schema::create('project_tag', function (Blueprint $table) {
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained()->cascadeOnDelete();
            $table->primary(['project_id', 'tag_id']);
        });

        $now = now();
        DB::table('tags')->insert(collect(self::BONSAI_TAGS)
            ->map(fn ($color, $name) => ['name' => $name, 'color' => $color, 'created_at' => $now, 'updated_at' => $now])
            ->values()->all());
    }

    public function down(): void
    {
        Schema::dropIfExists('project_tag');
        Schema::dropIfExists('tags');
    }
};
