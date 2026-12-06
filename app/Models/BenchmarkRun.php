<?php

namespace App\Models;

use App\Benchmark\CommandLine;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $command
 * @property array<string, mixed>|null $arguments
 * @property string $status queued|running|done|failed|cancelled
 */
class BenchmarkRun extends Model
{
    protected $connection = 'sqlite';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'arguments' => 'array',
            'environment' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function results(): HasMany
    {
        return $this->hasMany(BenchmarkResult::class);
    }

    public function isActive(): bool
    {
        return in_array($this->status, ['queued', 'running'], true);
    }

    public function appendLog(string $text): void
    {
        // Appended in SQL so the parent command and its workers never overwrite each other.
        static::query()->whereKey($this->getKey())->update([
            'log' => \DB::connection($this->connection)->raw("COALESCE(log, '') || ".\DB::connection($this->connection)->getPdo()->quote($text)),
        ]);
    }

    /** The command line that reproduces this run. */
    public function commandLine(): string
    {
        return CommandLine::display($this->command, $this->arguments ?? []);
    }

    public function durationSeconds(): ?float
    {
        if (! $this->started_at) {
            return null;
        }

        return $this->started_at->diffInMilliseconds($this->finished_at ?? now()) / 1000;
    }
}
