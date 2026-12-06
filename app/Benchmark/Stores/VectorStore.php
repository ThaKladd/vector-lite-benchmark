<?php

namespace App\Benchmark\Stores;

/**
 * One vector database as the benchmark sees it. A store holds one copy of
 * the corpus per size, with whatever tables/indexes all of its variants
 * need; the variant picks how it is queried.
 *
 * A document is ['id' => int, 'label' => int, 'title' => string, 'body' => string, 'vector' => list<float>].
 * A hit is ['id' => int, 'score' => float (cosine similarity), 'body' => string].
 */
abstract class VectorStore
{
    /** @param array<string, mixed> $params */
    public function __construct(
        protected string $variant,
        protected array $params = [],
    ) {}

    /** Null when the backend can be used, otherwise why not. */
    abstract public function unavailableReason(): ?string;

    /** Versions and settings worth recording with a run. @return array<string, mixed> */
    abstract public function info(): array;

    /** Documents stored for this size (in the table/namespace this variant queries). */
    abstract public function count(int $size): int;

    /** Drop and recreate empty structures for a size. */
    abstract public function reset(int $size): void;

    /** @param list<array> $documents */
    abstract public function insertBatch(int $size, array $documents): void;

    /**
     * Build indexes after the bulk load, timing each one.
     *
     * @param  callable(string): void  $log
     * @return list<array{variant: string, name: string, seconds: float, extra?: array}>
     */
    abstract public function buildIndexes(int $size, callable $log): array;

    /** Called once per worker before measuring, e.g. to set search parameters. */
    public function prepareSession(int $size): void {}

    /** @return list<array{id: int, score: float, body: string}> */
    abstract public function search(int $size, array $vector, int $k, ?int $label = null): array;

    /** Nearest neighbours of a stored document, excluding itself. @return list<array{id: int, score: float, body: string}> */
    abstract public function similar(int $size, int $id, int $k): array;

    /** @return array{id: int, body: string, vector: list<float>}|null */
    abstract public function lookup(int $size, int $id): ?array;

    /** Insert one document into the live (indexed) store. */
    abstract public function insert(int $size, array $document): void;

    /** @param list<int> $ids */
    abstract public function delete(int $size, array $ids): void;

    /** Called after each measured operation (outside the timing). */
    public function afterOperation(): void {}

    public function param(string $name, mixed $default = null): mixed
    {
        return $this->params[$name] ?? $default;
    }

    /** @return array<string, mixed> */
    public function params(): array
    {
        return $this->params;
    }

    public function variant(): string
    {
        return $this->variant;
    }
}
