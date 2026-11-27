<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Files on a project: what the team uploads (the Files tab), and the
// proposals brought over from Bonsai as PDFs (bonsai:proposals), which show
// on the Proposals tab instead.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); // who uploaded it
            $table->string('disk');
            $table->string('path');
            $table->string('filename'); // the name to show and download as
            $table->string('mime_type')->nullable();
            $table->unsignedBigInteger('size')->default(0); // bytes
            // A Bonsai proposal: its Bonsai id, title, status, total and dates.
            $table->unsignedBigInteger('bonsai_proposal_id')->nullable()->unique();
            $table->json('bonsai')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_files');
    }
};
