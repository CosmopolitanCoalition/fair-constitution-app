<?php

namespace App\Services\Flows\Box;

use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Support\DisplaySession;

/**
 * Lane GF11: is the person of a box guide the owner of this box?
 *
 * A real run asks the same question as the pages: the signed-in person is the operator, and no PIN
 * or shared-display mode took that right off this request (DisplaySession::operator). The shared
 * services the guides call take the answer as their `owner` value and refuse with their own words.
 *
 * Practice: the person practises the owner's job, so the guide passes true. The act still runs
 * through the same service, inside a rehearsal that keeps nothing (Practice\Rehearsal).
 */
final class BoxOwner
{
    public static function is(FlowHolder $holder): bool
    {
        if (! $holder->isPerson()) {
            return false;
        }
        if (Rehearsal::open()) {
            return true;
        }
        $request = request();
        if ($request->user() !== null && (string) $request->user()->getKey() === $holder->userId()) {
            return DisplaySession::operator($request);
        }

        return (bool) $holder->user->is_operator;
    }
}
