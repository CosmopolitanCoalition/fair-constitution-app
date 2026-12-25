<?php

namespace App\Services\Assistant\Sessions;

use App\Domain\Organizations\StaffTask;
use App\Models\User;
use App\Services\Assistant\StorePolicy;
use App\Services\Organizations\OrgDelegationService;
use Illuminate\Support\Facades\DB;

/**
 * W-1113, lane 2 - the one owner of the question who may read, talk to and manage an assistant.
 *
 * The answer is made from the membership rows at the moment of the question. Nothing is kept
 * between calls, so a membership that ended a moment ago gives nothing on the next request.
 *
 * A personal assistant belongs to its person and to nobody else. A shared assistant names a group
 * for each right:
 *   officers   the head of a household; the agent and the board of an organization, and a person
 *              the agent gave the task "assistants"; the serving representatives of a community
 *   members    the officers and the members. A household guest reads and does not talk.
 *   everyone   any reader, signed in or not. Only a community has this, and only to read: the
 *              conversations of a community are public record (operator ruling 2026-12-24).
 *   nobody     only for talking. The assistant is closed and its conversations stay readable.
 *
 * A conversation that was declared sensitive is narrowed further: only the person charged with the
 * matter and the people involved reach it, each with no more than the rights above. The person
 * charged must hold the manage right now. This narrows the officers and the public alike.
 */
class AssistantRights
{
    public const OFFICERS = 'officers';

    public const MEMBERS = 'members';

    public const EVERYONE = 'everyone';

    public const NOBODY = 'nobody';

    public const CHARGED = 'charged';

    public const INVOLVED = 'involved';

    /** Nothing at all. */
    private const NONE = ['read' => false, 'talk' => false, 'manage' => false, 'relation' => 'none'];

    /** How wide each group is. A right is never wider than the right it needs. */
    private const WIDTH = [self::NOBODY => 0, self::OFFICERS => 1, self::MEMBERS => 2, self::EVERYONE => 3];

    public function __construct(private readonly StorePolicy $policy, private readonly OrgDelegationService $staff) {}

    /**
     * The groups a new assistant of this kind of owner starts with.
     *
     * @return array{may_read: string, may_talk: string, may_manage: string}
     */
    public static function defaults(string $kind): array
    {
        return match ($kind) {
            'household', 'organization' => ['may_read' => self::MEMBERS, 'may_talk' => self::MEMBERS, 'may_manage' => self::OFFICERS],
            'community' => ['may_read' => self::EVERYONE, 'may_talk' => self::MEMBERS, 'may_manage' => self::OFFICERS],
            default => ['may_read' => 'owner', 'may_talk' => 'owner', 'may_manage' => 'owner'],
        };
    }

    /**
     * The groups a manager can choose for each right. The managers are always the officers, and the
     * read right of a community is always everyone.
     *
     * @return array{may_read: list<string>, may_talk: list<string>}
     */
    public static function choices(string $kind): array
    {
        return match ($kind) {
            'household', 'organization' => ['may_read' => [self::OFFICERS, self::MEMBERS], 'may_talk' => [self::NOBODY, self::OFFICERS, self::MEMBERS]],
            'community' => ['may_read' => [self::EVERYONE], 'may_talk' => [self::NOBODY, self::OFFICERS, self::MEMBERS]],
            default => ['may_read' => [], 'may_talk' => []],
        };
    }

    /** Is the first group wider than the second? */
    public static function wider(string $a, string $b): bool
    {
        return (self::WIDTH[$a] ?? 0) > (self::WIDTH[$b] ?? 0);
    }

    /**
     * What this reader may do with this assistant now. A null person is a reader who is not signed in.
     *
     * @return array{read: bool, talk: bool, manage: bool, relation: string}
     */
    public function of(object $assistant, ?string $userId): array
    {
        if (($assistant->deleted_at ?? null) !== null) {
            return self::NONE;
        }
        $kind = (string) $assistant->owner_kind;
        if ($kind === AssistantBook::PERSON) {
            $own = $userId !== null && (string) $assistant->owner_id === $userId;

            return ['read' => $own, 'talk' => $own, 'manage' => $own, 'relation' => $own ? 'owner' : 'none'];
        }
        if (! in_array($kind, StorePolicy::OWNER_KINDS, true)) {
            return self::NONE;
        }
        $relation = $userId === null ? 'none' : $this->relation($userId, $kind, (string) $assistant->owner_id);
        $officer = in_array($relation, ['head', 'officer'], true);
        $member = $officer || in_array($relation, ['adult', 'child', 'member'], true);
        $in = fn (string $group): bool => match ($group) {
            self::OFFICERS => $officer,
            self::MEMBERS => $member,
            self::EVERYONE => $kind === 'community',
            default => false,
        };
        // The record of a community is public whatever the row says. A household guest reads what the members read.
        $read = $kind === 'community' || $in((string) $assistant->may_read) || ($relation === 'guest' && $assistant->may_read === self::MEMBERS);

        return ['read' => $read, 'talk' => $read && $in((string) $assistant->may_talk), 'manage' => $officer, 'relation' => $relation];
    }

    /**
     * What this reader may do in one conversation of this assistant now.
     *
     * @return array{read: bool, talk: bool, manage: bool, relation: string, part: ?string}
     */
    public function in(object $assistant, object $conversation, ?string $userId): array
    {
        $r = $this->of($assistant, $userId) + ['part' => null];
        if (($conversation->assistant_id ?? null) === null || (string) $conversation->assistant_id !== (string) $assistant->id || ($conversation->deleted_at ?? null) !== null) {
            return ['part' => null] + self::NONE;
        }
        if (($conversation->sensitive_at ?? null) === null) {
            return $r;
        }
        $part = $userId === null ? null : DB::table('assistant_conversation_people')->where('conversation_id', $conversation->id)->where('person_id', $userId)->value('part');
        // The person charged with the matter reaches it because of the office. When the office ends, so does this.
        $in = $r['read'] && ($part === self::INVOLVED || ($part === self::CHARGED && $r['manage']));

        return ['read' => $in, 'talk' => $in && $r['talk'], 'manage' => $r['manage'], 'relation' => $r['relation'], 'part' => $in ? (string) $part : null];
    }

    /** May this person say something in this shared conversation now? */
    public function talks(object $conversation, string $userId): bool
    {
        $a = ($conversation->assistant_id ?? null) === null ? null : DB::table('assistants')->where('id', $conversation->assistant_id)->whereNull('deleted_at')->first();

        return $a !== null && $this->in($a, $conversation, $userId)['talk'];
    }

    /** May this person make an assistant for this owner now? */
    public function makes(string $userId, string $kind, string $ownerId): bool
    {
        return $kind === AssistantBook::PERSON ? $ownerId === $userId
            : in_array($kind, StorePolicy::OWNER_KINDS, true) && in_array($this->relation($userId, $kind, $ownerId), ['head', 'officer'], true);
    }

    /** What the person is to this owner now. A person the agent of an organization gave the task counts as an officer here. */
    private function relation(string $userId, string $kind, string $ownerId): string
    {
        $relation = $this->policy->relation($userId, $kind, $ownerId);
        if ($kind !== 'organization' || $relation === 'officer') {
            return $relation;
        }
        // The task ends with the organization, whoever holds it.
        $live = DB::table('organizations')->where('id', $ownerId)->where('status', '!=', 'dissolved')->whereNull('deleted_at')->exists();
        $user = $live ? User::query()->find($userId) : null;

        return $user !== null && rescue(fn () => $this->staff->mayPerform($ownerId, $user, StaffTask::ASSISTANTS), false, false) ? 'officer' : $relation;
    }
}
