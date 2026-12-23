<?php

namespace App\Services\Sites;

/**
 * W-1050: the print and post service that makes and sends a toolkit.
 *
 * This box holds no real one yet: the calls of the owner's print service are written from the
 * service's own description and proven with the owner's key, never from a guess. Until a class is
 * bound to this interface, an officer marks a request as sent by hand, with the tracking code.
 */
interface ToolkitFulfilment
{
    /** The name of the service, for the officer page. */
    public function name(): string;

    /**
     * Orders one toolkit for one approved request.
     *
     * @param  array{id: string, place: string, details: list<array{label: string, value: string}>}  $request
     * @return array{ok: bool, tracking: ?string, message: string}
     */
    public function send(array $request): array;
}
