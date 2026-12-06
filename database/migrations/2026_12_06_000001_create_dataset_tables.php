<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The embedded corpus every backend is loaded from. id = line number in
        // the AG News train split, so corpus size N is simply ids 1..N.
        Schema::create('dataset_documents', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->unsignedTinyInteger('label')->index();
            $table->string('title');
            $table->text('body');
            $table->binary('embedding')->nullable(); // pack('g*') float32 little-endian
        });

        // Search queries: the AG News test split, embedded with the query prefix.
        Schema::create('dataset_queries', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->unsignedTinyInteger('label')->index();
            $table->text('text');
            $table->binary('embedding')->nullable();
        });

        // Exact nearest neighbours, used to score recall.
        // kind: search (subject = query id), filtered (query id, within the
        // query's label), similar (subject = document id, itself excluded).
        Schema::create('ground_truths', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('size');
            $table->string('kind', 16);
            $table->unsignedInteger('subject_id');
            $table->json('ids');
            $table->unique(['size', 'kind', 'subject_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ground_truths');
        Schema::dropIfExists('dataset_queries');
        Schema::dropIfExists('dataset_documents');
    }
};
