<?php

namespace App\Services\Sites;

/**
 * W-1050: the print and post service that makes and sends a toolkit.
 *
 * Toolkit\TrepStar is the real one. Toolkit\ToolkitPrint makes it with the key of the connection an
 * editor of the site chose. A site with no connection takes the list for a print shop, or an officer
 * marks a request as sent by hand, with the tracking code.
 */
interface ToolkitFulfilment
{
    /** The name of the service, for the officer page. */
    public function name(): string;

    /**
     * Orders one toolkit for one approved request.
     *
     * @param  array{id: string, place: string, details: list<array{label: string, value: string}>, ref?: string, parcel?: array<string, string>, mode?: string}  $request
     * @return array{ok: bool, tracking: ?string, message: string}
     */
    public function send(array $request): array;
}
