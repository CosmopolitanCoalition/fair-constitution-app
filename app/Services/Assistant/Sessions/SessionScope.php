<?php

namespace App\Services\Assistant\Sessions;

use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\ToolCatalog;

/**
 * W-1113, lane 2 - what one turn knows about the assistant that answers it.
 *
 * It only narrows. The tool list of an assistant takes tools away from the speaking person and never
 * gives one: AssistantAccess asks refusal() and then goes through every other step of its check.
 *
 * In a shared conversation other people read the answer. So a tool that reads or writes the private
 * things of the speaking person (mail, calendar, contacts, notes, their own tasks and accounts) is
 * refused there whatever the list says. SHARED names the tools that are left. A tool that is not
 * named is refused, so a new tool stays out until somebody puts it here. In a conversation of a
 * household, the calendar, the task lists and the notes the household shares are read, and only those.
 */
final class SessionScope
{
    /** The tools a shared conversation may use: public record, the state of the box and its network, and a form filed after a card. */
    public const SHARED = [
        'community_elections', 'community_bills', 'community_meeting', 'rtn_new_laws', 'frm_file_form',
        'server_status', 'bkp_status', 'nbx_status', 'mbd_status', 'sit_status', 'nvc_problems', 'nvc_ack', 'nvc_graph',
    ];

    /**
     * The tools an assistant in a room of people may use, and only when its own tool list names their
     * toolkit. They read and change nothing. The room is told which ones, because an answer about "my
     * community" says where the person who asked lives.
     */
    public const ROOM = [
        'community_elections', 'community_bills', 'community_meeting', 'rtn_new_laws', 'server_status', 'bkp_status', 'nbx_status', 'mbd_status', 'nvc_problems',
    ];

    /** @param  ?list<string>  $toolGroups  the toolkits of the assistant. Null is every tool the person may use. */
    public function __construct(
        public readonly string $assistantId,
        public readonly string $ownerKind,
        public readonly string $ownerId,
        public readonly ?string $name = null,
        public readonly ?string $subject = null,
        public readonly ?string $directive = null,
        public readonly ?array $toolGroups = null,
        public readonly bool $kept = true,
        public readonly ?string $ownerName = null,
        public readonly ?string $speaker = null,
        public readonly bool $manages = true,
        public readonly bool $sensitive = false,
        /** W-1113, lane 4: the seat of the assistant in a room of people, whose model answers there, and which one. */
        public readonly ?string $room = null,
        public readonly ?string $modelOf = null,
        public readonly ?string $modelKey = null,
    ) {}

    public function shared(): bool
    {
        return $this->room !== null || $this->ownerKind !== AssistantBook::PERSON;
    }

    /** A named or a shared assistant has memories of its own. A throwaway one keeps none, and in a room none is read or made. */
    public function remembers(): bool
    {
        return $this->room === null && $this->kept && ($this->shared() || ($this->name ?? '') !== '');
    }

    /**
     * May this conversation add a memory to the assistant? The memories are read by every reader of the
     * assistant, so nothing that is said in a sensitive matter goes in.
     */
    public function mayAddMemory(): bool
    {
        return $this->remembers() && ! $this->sensitive;
    }

    /**
     * Why this tool is not used here, or null when this assistant leaves it to the rest of the check.
     *
     * @param  array<string, mixed>  $tool  a row of the tool catalog
     */
    public function refusal(array $tool): ?string
    {
        if ($this->room !== null) {
            return in_array((string) $tool['id'], self::roomTools($this->toolGroups), true) ? null : 'shared-private';
        }
        if ($this->toolGroups !== null && ! in_array((string) $tool['toolkit'], $this->toolGroups, true)) {
            return 'not-this-assistant';
        }
        if (! $this->shared() || in_array((string) $tool['id'], self::SHARED, true) || $this->readsHousehold((string) $tool['id'])) {
            return null;
        }

        return 'shared-private';
    }

    /**
     * The tools an assistant with this tool list has in a room. With no list of its own it has none there.
     *
     * @param  ?list<string>  $groups
     * @return list<string>
     */
    public static function roomTools(?array $groups): array
    {
        return array_values(array_filter(self::ROOM, fn ($id) => in_array((string) (ToolCatalog::find($id)['toolkit'] ?? ''), $groups ?? [], true)));
    }

    /** Is this tool read here from what the household of the assistant shares? */
    public function readsHousehold(string $toolId): bool
    {
        return $this->room === null && $this->ownerKind === 'household' && isset(AssistantAccess::SHARED_STORES[$toolId]);
    }
}
