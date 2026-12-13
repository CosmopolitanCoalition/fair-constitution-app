<?php

namespace App\Services\Assistant\Memory;

/**
 * Picks the memories that matter for one question.
 *
 * The memory store calls this with the person's kept memories, already opened. The first
 * implementation ranks by shared words and by how recent a memory is. A vector index can take its
 * place later: bind another class to this interface in the container.
 */
interface MemoryRecall
{
    /**
     * @param  list<array<string, mixed>>  $memories  each has: id, text, kind, pinned, confidence, last_used_at, created_at
     * @return list<array<string, mixed>> at most $limit memories, best first, each with a 'match' count of shared words
     */
    public function rank(string $query, array $memories, int $limit): array;
}
