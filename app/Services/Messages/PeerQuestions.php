<?php

namespace App\Services\Messages;

/**
 * W-0546: a transport that also brings back the answer of the other node. DirectMessages uses
 * it to ask the other node for the Matrix name of a person, so that a conversation across two
 * nodes is an end-to-end encrypted Matrix room. A transport without it keeps such a
 * conversation on the signed node link.
 */
interface PeerQuestions
{
    /**
     * Sends one signed question to the other node. Returns its answer, or null when it gave none.
     *
     * @param  array{link_id: string, server_id: string}  $route
     * @param  array<string, mixed>  $envelope
     * @return array<string, mixed>|null
     */
    public function ask(array $route, array $envelope): ?array;
}
