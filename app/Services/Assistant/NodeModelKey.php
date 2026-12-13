<?php

namespace App\Services\Assistant;

/**
 * W-0519 - the one question "what is the node-level model key". The assistant asks here and
 * nowhere else. The class behind it can change (a keyset, a community key) without a change
 * in the assistant.
 */
interface NodeModelKey
{
    /**
     * The node's own model, or null when the node has none.
     *
     * @return array{endpoint: string, model: string, key: string}|null
     */
    public function model(): ?array;
}
