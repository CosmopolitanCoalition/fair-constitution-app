<?php

namespace App\Services\Mesh;

use App\Support\LockedArea;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane linked-shares (W-0617): the single items a person can share with a linked node.
 *
 * A grant in the consent ledger names either a whole datastore ('store') or one item. One item is
 * named by a short type and the id of its row:
 *
 *   cal   one calendar (personal_calendars) and the events on it
 *   note  one note (personal_notes)
 *   file  one file a household holds (household_files)
 *
 * The owner of an item is read from its row. A row with a household_id belongs to that household.
 * A row with an organization_id belongs to an organization and is never shared from here. Every
 * other row belongs to the person in user_id.
 *
 * A grant on a whole datastore also covers the items of that store: the store "calendar" covers the
 * calendars of the person who gave it, "household_calendar", "household_notes" and
 * "household_files" cover the calendars, notes and files of the household that gave it.
 */
class LinkedItems
{
    /** The item types, by the name the ledger stores (at most six letters). */
    public const TYPES = [
        'cal' => ['kind' => 'calendar', 'table' => 'personal_calendars', 'soft' => false, 'scope' => 'calendar', 'stores' => ['calendar' => 'individual', 'household_calendar' => 'household']],
        'note' => ['kind' => 'note', 'table' => 'personal_notes', 'soft' => true, 'scope' => 'datastore', 'stores' => ['household_notes' => 'household']],
        'file' => ['kind' => 'file', 'table' => 'household_files', 'soft' => true, 'scope' => 'datastore', 'stores' => ['household_files' => 'household']],
    ];

    /** The name people and pages use for each type. */
    public const KINDS = ['calendar' => 'cal', 'note' => 'note', 'file' => 'file'];

    public static function isType(string $type): bool
    {
        return isset(self::TYPES[$type]);
    }

    /** The type the ledger stores for a kind a page names, or null. */
    public static function typeOf(string $kind): ?string
    {
        return self::KINDS[$kind] ?? null;
    }

    /** The join link scope an item of this type needs. */
    public static function scopeFor(string $type): string
    {
        return self::TYPES[$type]['scope'] ?? 'datastore';
    }

    /**
     * The owner of an item as the ledger names owners: 'individual' or 'household'. When the row is
     * not on this node (an item of another node, named in a grant that reached this node), the
     * answer is 'item': the kind of party then only has to be a person or a household. Null when
     * the id is not an id, or the row belongs to an organization.
     */
    public static function ownerOf(string $type, string $id): ?string
    {
        if (! self::isType($type) || ! Str::isUuid($id)) {
            return null;
        }
        $row = self::row($type, $id);
        if ($row === null) {
            return 'item';
        }

        return self::ownerKind($row);
    }

    /** 'household', 'individual', or null for a row an organization owns. */
    public static function ownerKind(object $row): ?string
    {
        if (($row->organization_id ?? null) !== null) {
            return null;
        }

        return ($row->household_id ?? null) !== null ? 'household' : 'individual';
    }

    /** The row of one item on this node, or null. A removed row is not found. */
    public static function row(string $type, string $id): ?object
    {
        $def = self::TYPES[$type] ?? null;
        if ($def === null || ! Str::isUuid($id) || ! Schema::hasTable($def['table'])) {
            return null;
        }

        return DB::table($def['table'])->where('id', $id)
            ->when($def['soft'], fn ($q) => $q->whereNull('deleted_at'))->first();
    }

    /** The name of an item for the sharing page: a calendar name, a note title, a file name. */
    public static function label(string $type, string $id): ?string
    {
        $row = self::row($type, $id);
        if ($row === null) {
            return null;
        }
        // The title of a locked note stays inside the locked area.
        if ($type === 'note' && LockedArea::isLocked((string) ($row->user_id ?? ''), 'note', (string) $row->id)) {
            return null;
        }
        $text = match ($type) {
            'cal' => (string) ($row->name ?? ''),
            'note' => (string) (($row->title ?? null) ?: mb_substr((string) ($row->body ?? ''), 0, 60)),
            default => (string) ($row->name ?? ''),
        };

        return trim($text) !== '' ? mb_substr(trim($text), 0, 120) : null;
    }

    /**
     * May this item leave this node at all, for the party that gave the grant? The item must
     * belong to that party now, must not belong to an organization, and a locked note never leaves.
     *
     * @param  object  $grant  a consent_grants row
     */
    public static function audienceAllows(string $type, object $row, object $grant): bool
    {
        $owner = self::ownerKind($row);
        if ($owner === null) {
            return false;
        }
        $grantorType = (string) $grant->grantor_type;
        $grantorId = $grant->grantor_id !== null ? (string) $grant->grantor_id : '';
        if ($owner === 'household') {
            if ($grantorType !== 'household' || $grantorId !== (string) $row->household_id) {
                return false;
            }
        } elseif ($grantorType !== 'person' || $grantorId === '' || $grantorId !== (string) ($row->user_id ?? '')) {
            return false;
        }
        // A note its owner locked stays on this node.
        if ($type === 'note' && LockedArea::isLocked((string) ($row->user_id ?? ''), 'note', (string) $row->id)) {
            return false;
        }

        return true;
    }

    /** The datastores whose grant covers items of this type, with the owner kind of each. */
    public static function stores(string $type): array
    {
        return self::TYPES[$type]['stores'] ?? [];
    }
}
