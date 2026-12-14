<?php

namespace App\Services\Messages;

use App\Models\User;
use App\Services\Consent\ConsentLedger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane messages-across (W-0546): the one rule for data that leaves this node in a conversation.
 *
 * Something of a conversation goes to another node only when all three hold at the moment it is
 * sent:
 *   1. the link with that node is approved and allows messages (PeerLinkTransport asks JoinLinks),
 *   2. the person who writes holds a live grant in the consent ledger that lets the other side of
 *      that link read their messages (granted() here),
 *   3. the audience of the conversation holds the receiver: the address the data goes to is the
 *      other member of this conversation, on the node of the route (audienceAllows() here).
 *
 * The check runs again for every send and every retry. A grant that ended refuses the next one.
 */
class PeerMessageGate
{
    /** The datastore of messages in the node catalogue. A grant names it. */
    public const STORE = 'messages';

    /** The verb a grant gives: the other side may read the messages it is sent. */
    public const VERB = 'read';

    public function __construct(private readonly ConsentLedger $ledger) {}

    /** Does this person hold a live grant of their messages to the other side of this link? */
    public function granted(User $from, string $linkId): bool
    {
        if (! Str::isUuid($linkId) || ! $this->ledger->ready()) {
            return false;
        }
        $uid = (string) $from->id;
        $rows = DB::table('consent_grants')->where('link_id', $linkId)->where('status', 'active')
            ->where('what_type', 'store')->where('what_id', self::STORE)
            ->where('grantor_type', 'person')->where('grantor_id', $uid)
            ->limit(10)->get(['grantee_type', 'grantee_id', 'grantee_server_id']);
        foreach ($rows as $g) {
            $grantee = ConsentLedger::party((string) $g->grantee_type, $g->grantee_id !== null ? (string) $g->grantee_id : null, (string) $g->grantee_server_id);
            // The ledger reads the signed entry, the end date and the link again. Any doubt is a no.
            if ($this->ledger->allowed($grantee, self::STORE, self::VERB, ConsentLedger::person($uid))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Is the receiver in the audience of this conversation? The audience of a conversation is the
     * people in it. Data for another node goes only to the other member of a conversation of two
     * people, at the address and on the node that member row names.
     */
    public function audienceAllows(string $conversationId, string $serverId, string $toAddress): bool
    {
        if (! Str::isUuid($conversationId) || ! Str::isUuid($serverId)) {
            return false;
        }
        $kind = DB::table('dm_conversations')->where('id', $conversationId)->value('kind');
        if ($kind !== 'direct') {
            return false;
        }

        return DB::table('dm_members')->where('conversation_id', $conversationId)->whereNull('user_id')->whereNull('left_at')
            ->where('remote_server_id', strtolower($serverId))->where('remote_address', strtolower(trim($toAddress)))->exists();
    }
}
