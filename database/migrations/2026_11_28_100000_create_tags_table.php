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
    // The tags and their colors in Bonsai (its project list's company_tags).
    private const BONSAI_TAGS = [
        'Brand' => '#D32F2F',
        'Collateral' => '#CDDC39',
        'Digital Marketing' => '#880E4F',
        'Environmental' => '#9575CD',
        'Hosting' => '#03A9F4',
        'Messaging' => '#388E3C',
        'Project Management' => '#FFA000',
        'Social Media' => '#F57C00',
        'Website' => '#0D47A1',
        'Website Maintenance' => '#4DB6AC',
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
