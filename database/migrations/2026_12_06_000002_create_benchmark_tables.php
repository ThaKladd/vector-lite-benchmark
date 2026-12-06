<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per command run (from the CLI or queued from the web UI).
        Schema::create('benchmark_runs', function (Blueprint $table) {
            $table->id();
            $table->string('command');        // bench:run, bench:load, ...
            $table->json('arguments')->nullable();
            $table->string('label')->nullable();
            $table->string('status', 16)->default('queued')->index(); // queued, running, done, failed, cancelled
            $table->string('source', 8)->default('cli');               // cli, web
            $table->unsignedInteger('pid')->nullable();
            $table->json('environment')->nullable();
            $table->longText('log')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        // One row per measured (backend, variant, size, operation).
        Schema::create('benchmark_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('benchmark_run_id')->constrained()->cascadeOnDelete();
            $table->string('backend', 32);
            $table->string('variant', 32);
            $table->unsignedInteger('size');
            $table->string('operation', 32); // search, filtered, similar, lookup, insert, load, index
            $table->unsignedSmallInteger('k')->nullable();
            $table->json('params')->nullable();
            $table->unsignedInteger('samples')->default(0);
            $table->double('mean_ms')->nullable();
            $table->double('p50_ms')->nullable();
            $table->double('p95_ms')->nullable();
            $table->double('p99_ms')->nullable();
            $table->double('min_ms')->nullable();
            $table->double('max_ms')->nullable();
            $table->double('stddev_ms')->nullable();
            $table->double('ops_per_sec')->nullable();
            $table->double('recall')->nullable();
            $table->double('total_seconds')->nullable();
            $table->double('peak_memory_mb')->nullable();
            $table->json('extra')->nullable();
            $table->timestamps();
            $table->index(['backend', 'variant', 'size', 'operation']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('benchmark_results');
        Schema::dropIfExists('benchmark_runs');
    }
};
