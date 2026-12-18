<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Site reviews: clients pin comments on a project's dev site (the embed
// script, public/embed/review.js), and the team works through them on the
// project's Site Reviews tab, checking each off when it's done. A review's
// link (its token) is the whole of the access: anyone holding it, from a
// page on one of its allowed origins, can comment. The token is kept in the
// clear so the link can be copied again; a new link (a new token) shuts the
// old one out.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('dev_url');
            $table->json('allowed_origins');
            $table->string('token', 64)->unique();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // A pin. Where it sits is kept two ways (see the embed's
        // anchor.js): the element clicked (a CSS selector, and the click as a
        // fraction of that element's box), and as a fallback the click as a
        // fraction of the whole page. Resolved (checked off) by whoever did
        // it: the team in the app, or a reviewer on the site.
        Schema::create('review_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_review_id')->constrained()->cascadeOnDelete();
            $table->string('page_url', 2048);
            $table->string('page_key', 64)->index();
            $table->string('page_title')->nullable();
            $table->text('selector')->nullable();
            $table->decimal('offset_x', 7, 4)->nullable();
            $table->decimal('offset_y', 7, 4)->nullable();
            $table->decimal('doc_x', 7, 4);
            $table->decimal('doc_y', 7, 4);
            $table->unsignedInteger('viewport_width');
            $table->unsignedInteger('viewport_height')->nullable();
            $table->string('element_tag', 32)->nullable();
            $table->string('element_text', 255)->nullable();
            $table->text('body');
            $table->string('author_name');
            $table->string('author_email');
            $table->string('status')->default('open');
            $table->timestamp('resolved_at')->nullable();
            $table->string('resolved_by')->nullable();
            $table->timestamps();

            $table->index(['site_review_id', 'page_key']);
        });

        // A reply on a pin's thread: from the site (a reviewer, by name and
        // email) or from the team in the app (user_id).
        Schema::create('review_replies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('review_comment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body');
            $table->string('author_name');
            $table->string('author_email')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('review_replies');
        Schema::dropIfExists('review_comments');
        Schema::dropIfExists('site_reviews');
    }
};
