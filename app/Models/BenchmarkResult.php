<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BenchmarkResult extends Model
{
    protected $connection = 'sqlite';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'params' => 'array',
            'extra' => 'array',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(BenchmarkRun::class, 'benchmark_run_id');
    }

    public function backendLabel(): string
    {
        return config("benchmark.backends.{$this->backend}.label", $this->backend);
    }

    public function variantLabel(): string
    {
        return config("benchmark.backends.{$this->backend}.variants.{$this->variant}.label", $this->variant);
    }

    /** "pgvector · HNSW index" */
    public function seriesLabel(): string
    {
        return $this->backendLabel().' · '.$this->variantLabel();
    }
}
