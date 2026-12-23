<?php

namespace App\Services\Messages;

use App\Services\Matrix\MatrixClientService;
use App\Services\Matrix\MatrixPostingGateService;
use App\Services\Matrix\MatrixRoomCreationService;
use App\Support\SecretVault;

/**
 * The one class that says how a conversation is protected, and that says it truthfully.
 *
 *   matrix  The conversation is an encrypted Matrix room. The keys are in each person's own Matrix
 *           app. This node cannot read the messages, so the page does not show or send them.
 *   sealed  The messages are stored on this node, sealed with the node's vault. The node opens
 *           them to show them. This is NOT end-to-end encryption, and the page says so.
 *
 * A conversation keeps the mode it was made with. A room that could not be made falls back to
 * sealed, and the label follows the stored mode, never the wish.
 */
class MessagePrivacy
{
    public const SEALED = 'sealed';

    public const MATRIX = 'matrix';

    public function __construct(
        private readonly MatrixRoomCreationService $rooms,
        private readonly MatrixPostingGateService $posting,
        private readonly MatrixClientService $client,
    ) {}

    /** Does this node run Matrix? The appservice keys are set when it does. */
    public function matrixRuns(): bool
    {
        return trim((string) config('matrix.appservice.as_token')) !== '' && trim((string) config('matrix.appservice.hs_token')) !== '';
    }

    /** The mode a new conversation on this node asks for. */
    public function wanted(): string
    {
        return config('messages.encryption', 'auto') !== 'sealed' && $this->matrixRuns() ? self::MATRIX : self::SEALED;
    }

    /**
     * Makes the encrypted room of a conversation and invites its people. Returns the room id, or
     * null when the room could not be made.
     *
     * W-0546: $moreMxids are people of other nodes. Their homeserver takes the invitation over
     * Matrix federation.
     *
     * @param  list<string>  $userIds
     * @param  list<string>  $moreMxids
     */
    public function openRoom(?string $title, array $userIds, bool $direct, array $moreMxids = []): ?string
    {
        try {
            $mxids = array_values(array_unique([...array_values($this->posting->matrixUserIdsFor($userIds)), ...$moreMxids]));
            $made = $this->rooms->createEncryptedRoom($title, $mxids, $direct);

            return $made['room_id'] !== '' ? $made['room_id'] : null;
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /** W-0546: the Matrix name of a person of this node, for another node that invites them. */
    public function mxidOf(string $userId): ?string
    {
        try {
            return $this->posting->matrixUserIdsFor([$userId])[$userId] ?? null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * W-0546: true when a Matrix name or room id belongs to this homeserver: the part after the
     * first colon is the server name.
     */
    public static function onServer(string $id, string $serverName, string $sigil): bool
    {
        if ($serverName === '' || ! str_starts_with($id, $sigil) || strlen($id) > 255 || preg_match('/^.[^:\s]+:([A-Za-z0-9.\-]+(?::\d{1,5})?)$/', $id, $m) !== 1) {
            return false;
        }

        return strtolower($m[1]) === strtolower($serverName);
    }

    /**
     * W-0504: sets, in an encrypted room, who reads the earlier messages. The homeserver holds the
     * rule: "shared" is every member, "joined" is each member from the time that member joined.
     * True when the homeserver took it.
     */
    public function setRoomHistory(string $roomId, bool $fromJoining): bool
    {
        try {
            $this->client->sendStateEvent($roomId, 'm.room.history_visibility', '', ['history_visibility' => $fromJoining ? 'joined' : 'shared']);

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    /** Takes one person out of an encrypted room. True when the homeserver did it. */
    public function removeFromRoom(string $roomId, string $userId): bool
    {
        try {
            $mxid = $this->posting->matrixUserIdsFor([$userId])[$userId] ?? null;
            if ($mxid === null) {
                return false;
            }
            $this->client->kick($roomId, $mxid, __('Removed from the conversation.'));

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** Seals a text for one conversation. A sealed text copied to another conversation does not open. */
    public function seal(string $conversationId, string $plain): string
    {
        return SecretVault::seal('dm:'.$conversationId, $plain);
    }

    public function open(string $conversationId, ?string $sealed): string
    {
        return $sealed === null || $sealed === '' ? '' : (string) SecretVault::open('dm:'.$conversationId, $sealed);
    }

    /**
     * What the page says about a conversation's protection.
     *
     * @return array{mode: string, end_to_end: bool, sealed_at_rest: bool, readable_here: bool}
     */
    public function label(string $mode): array
    {
        $matrix = $mode === self::MATRIX;

        return [
            'mode' => $matrix ? self::MATRIX : self::SEALED,
            'end_to_end' => $matrix,
            'sealed_at_rest' => ! $matrix,
            // The node has no key of an encrypted room, so this page cannot show its messages.
            'readable_here' => ! $matrix,
        ];
    }
}
