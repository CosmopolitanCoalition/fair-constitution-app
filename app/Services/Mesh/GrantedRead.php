<?php

namespace App\Services\Mesh;

use App\Services\Consent\ConsentLedger;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Links\JoinLinks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane linked-shares (W-0617): the one check before data of this node goes to another node.
 *
 * Data leaves this node for a linked node only when all three are true at the moment of the read:
 *
 *   1. The join link with that node is approved and still active, and it allows the scope of the
 *      item (JoinLinks::allows).
 *   2. A live grant in the consent ledger covers that item, or the whole datastore of that item,
 *      for the party on the other side of that link. Live means: the present state says active,
 *      and the signed entries say it is open for "read" and not expired (ConsentLedger::allowedAt).
 *   3. The audience rule of the item allows it: the item still belongs to the party that gave the
 *      grant, it does not belong to an organization, and it is not locked (LinkedItems).
 *
 * The receiver is named by the link: receiverRef is the wire id of the join link that both nodes
 * hold. One link has one party on the other side, so the link names the receiver exactly.
 *
 * Other lanes that move data between nodes call allows() or grantsFor() before they answer.
 */
class GrantedRead
{
    /** The most grants one read looks at. */
    private const GRANT_LIMIT = 200;

    private ?string $own = null;

    public function __construct(
        private readonly JoinLinks $links,
        private readonly ConsentLedger $ledger,
        private readonly InstanceIdentityService $identity,
    ) {}

    public function ready(): bool
    {
        return $this->ledger->ready();
    }

    /**
     * May this node give this one item to the other side of this link right now?
     * $kind is calendar, event, note or file. An event is allowed when its calendar is.
     */
    public function allows(string $peerServerId, string $receiverRef, string $kind, string $itemId): bool
    {
        if (! Str::isUuid($itemId)) {
            return false;
        }
        if ($kind === 'event') {
            if (! Schema::hasTable('personal_events')) {
                return false;
            }
            $calendar = DB::table('personal_events')->where('id', $itemId)->whereNull('deleted_at')->value('calendar_id');
            if ($calendar === null) {
                return false;
            }
            $kind = 'calendar';
            $itemId = (string) $calendar;
        }
        $type = LinkedItems::typeOf($kind);
        $link = $type !== null ? $this->link($peerServerId, $receiverRef) : null;
        if ($link === null) {
            return false;
        }
        $row = LinkedItems::row($type, $itemId);
        if ($row === null) {
            return false;
        }
        foreach ($this->grantsFor($link, $peerServerId) as $grant) {
            if ($this->covers($grant, $type, $row)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The active link that this node holds with that node under that wire id, or null. A link on
     * this node only, a link with another node, or an ended link is null.
     */
    public function link(string $peerServerId, string $receiverRef): ?object
    {
        if (! Str::isUuid($peerServerId) || ! Str::isUuid($receiverRef) || ! $this->ready()) {
            return null;
        }

        return DB::table('peer_links')->where('wire_id', $receiverRef)->where('peer_server_id', $peerServerId)
            ->whereIn('direction', ['outgoing', 'incoming'])->where('status', 'active')->first();
    }

    /**
     * The grants that this node gave to the other side of this link and that are live now. Each
     * one is checked against its signed entries at this moment.
     *
     * @return list<object>
     */
    public function grantsFor(object $link, string $peerServerId): array
    {
        $own = $this->ownServer();
        if ($own === null || (string) $link->peer_server_id !== $peerServerId) {
            return [];
        }
        $rows = DB::table('consent_grants')->where('link_id', $link->id)->where('status', 'active')
            ->where('grantor_server_id', $own)->where('grantee_server_id', $peerServerId)
            ->orderBy('created_at')->limit(self::GRANT_LIMIT)->get();
        $out = [];
        foreach ($rows as $grant) {
            if ($this->live($grant)) {
                $out[] = $grant;
            }
        }

        return $out;
    }

    /** Does this live grant cover this item, and does the audience rule of the item allow it? */
    public function covers(object $grant, string $type, object $row): bool
    {
        $whatType = (string) $grant->what_type;
        $whatId = (string) $grant->what_id;
        if ($whatType === $type) {
            if ($whatId !== (string) $row->id) {
                return false;
            }
        } elseif ($whatType === 'store') {
            $owner = LinkedItems::stores($type)[$whatId] ?? null;
            if ($owner === null || LinkedItems::ownerKind($row) !== $owner) {
                return false;
            }
        } else {
            return false;
        }

        return LinkedItems::audienceAllows($type, $row, $grant);
    }

    /** Rule 1 and rule 2 for one grant: the link allows its scope, and its signed entries say open for read now. */
    private function live(object $grant): bool
    {
        if (! $this->links->allows((string) $grant->link_id, ConsentLedger::scopeFor((string) $grant->what_type, (string) $grant->what_id))) {
            return false;
        }

        return $this->ledger->allowedAt((string) $grant->id, 'read', now());
    }

    private function ownServer(): ?string
    {
        if ($this->own !== null) {
            return $this->own;
        }
        try {
            $id = $this->identity->serverId();
        } catch (\Throwable) {
            return null;
        }

        return $this->own = ($id !== '' ? $id : null);
    }
}
