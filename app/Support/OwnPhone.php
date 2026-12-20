<?php

namespace App\Support;

use App\Services\Node\BoxAddress;
use App\Services\Notifier\Notifier;
use Illuminate\Http\Request;

/**
 * Work row W-0921: a ballot or a vote is marked on the person's own phone, never on a shared display.
 *
 * A TV kiosk session (DisplaySession::isKiosk) is a shared display, even after a member opened it.
 * There the ballot page, the referendum question and every chamber vote show a "mark this on your
 * own phone" card with a QR code of the same page, instead of the controls. The page reads the
 * shared prop ownPhone (HandleInertiaRequests). ScopeSharedDisplay refuses the writes of a ballot
 * and a vote from such a session, so the guard holds when a page is old or a request is made by hand.
 */
final class OwnPhone
{
    /** The writes of a ballot, a referendum ballot and a chamber vote. */
    public const WRITES = ['elections/*/approvals', 'elections/*/approvals/*', 'elections/*/races/*/ballots', 'elections/*/referendum-ballots',
        'votes/*/cast', 'votes/*/tiebreak'];

    public const REFUSAL = 'Mark this on your own phone. A shared display does not cast a ballot or a vote.';

    /**
     * The card of a kiosk session: the address of this page at the address a phone reaches
     * (BoxAddress), and the note shown beside it. Null on every other session.
     *
     * @return array{url: string, note: ?string}|null
     */
    public static function card(Request $request): ?array
    {
        if (! DisplaySession::isKiosk($request)) {
            return null;
        }
        $path = Notifier::localPath($request->getRequestUri()) ?? '/';

        return ['url' => BoxAddress::link($path, $request), 'note' => BoxAddress::note($request)];
    }

    /** True when this request writes a ballot or a vote from a shared display. */
    public static function refuses(Request $request): bool
    {
        return DisplaySession::isKiosk($request) && ! $request->isMethodSafe() && $request->is(...self::WRITES);
    }
}
