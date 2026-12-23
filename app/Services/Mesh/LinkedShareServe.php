<?php

namespace App\Services\Mesh;

use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Consent\ConsentLedger;
use App\Services\Links\JoinLinks;
use App\Support\LockedArea;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Lane linked-shares (W-0617): the side of the node that owns the data.
 *
 * A person shares one calendar, one note or one file with the other side of a link. That is one
 * grant in the consent ledger that names the item. A whole datastore can also be shared on the
 * sharing page, and then every item of that store is covered.
 *
 * When the other node asks what is shared under a link, this class builds the answer. Every item
 * in it passed GrantedRead at this moment. An item with no live grant is never in the answer. A
 * grant that ended is not in the next answer.
 *
 * Methods that change something return null when they succeed, or one plain sentence that says
 * why they did not.
 */
class LinkedShareServe
{
    /** The most items one answer holds, and the most events one answer holds. */
    public const MAX_ITEMS = 200;

    public const MAX_EVENTS = 300;

    /** The most rows a person can pick from, for each kind. */
    private const PICK_LIMIT = 50;

    /** The longest note text that travels. */
    private const MAX_BODY = 20000;

    public function __construct(
        private readonly GrantedRead $granted,
        private readonly ConsentLedger $ledger,
        private readonly JoinLinks $links,
        private readonly LinkedShareWire $wire,
    ) {}

    // ── Sharing one item ─────────────────────────────────────────────────────────────────────

    /**
     * The owner shares one calendar, note or file with the other side of a link, to read only.
     * $days null means until it is withdrawn.
     */
    public function share(User $by, string $linkId, string $kind, string $itemId, ?int $days): ?string
    {
        $type = LinkedItems::typeOf($kind);
        $row = $type !== null ? LinkedItems::row($type, $itemId) : null;
        if ($row === null) {
            return __('Choose what you want to share.');
        }
        $owner = LinkedItems::ownerKind($row);
        if ($owner === null) {
            return __('An organization owns this. Its officers decide how it is shared.');
        }
        $found = $this->links->linksOf($by, $linkId);
        if ($found === []) {
            return __('There is no link here. Sharing needs an approved link first.');
        }
        $link = $found[0]['link'];
        if ($owner === 'individual' && (string) ($row->user_id ?? '') !== (string) $by->id) {
            return __('Only the owner of this can share it.');
        }
        if ($owner === 'household' && ((string) $link->kind !== 'household' || (string) $link->target_id !== (string) $row->household_id)) {
            return __('A household shares its own things under a link to that household.');
        }
        if ($kind === 'note' && LockedArea::isLocked((string) ($row->user_id ?? ''), 'note', (string) $row->id)) {
            return __('This note is locked. Unlock it first.');
        }

        // The ledger checks the link, its scope, the side of the owner, and signs the grant.
        return $this->ledger->grant($by, (string) $link->id, (string) $type, (string) $row->id, ['read'], $days);
    }

    /**
     * What this person can share with a linked node: their links to other nodes, and their own
     * calendars, notes and household files.
     *
     * @return array{ready: bool, links: list<array<string, mixed>>, items: array<string, list<array{id: string, name: string}>>}
     */
    public function shareable(User $by): array
    {
        $out = ['ready' => $this->granted->ready(), 'links' => [], 'items' => ['calendar' => [], 'note' => [], 'file' => []]];
        if (! $out['ready']) {
            return $out;
        }
        foreach ($this->links->linksOf($by) as $found) {
            $l = $found['link'];
            if ($l->status !== 'active' || $l->peer_server_id === null || ! in_array((string) $l->kind, ['person', 'household'], true)) {
                continue;
            }
            $out['links'][] = [
                'id' => (string) $l->id, 'kind' => (string) $l->kind, 'node' => (string) ($l->peer_name ?? ''),
                'with' => in_array('requester', $found['sides'], true) ? (string) $l->target_label : (string) $l->requester_name,
                'household' => (string) $l->kind === 'household' && in_array('target', $found['sides'], true) && $l->target_id !== null ? (string) $l->target_id : null,
            ];
        }
        $me = (string) $by->id;
        $mine = fn ($q) => $q->where('user_id', $me)
            ->when(Schema::hasColumn($q->from, 'household_id'), fn ($w) => $w->whereNull('household_id'))
            ->when(Schema::hasColumn($q->from, 'organization_id'), fn ($w) => $w->whereNull('organization_id'));
        if (Schema::hasTable('personal_calendars')) {
            $out['items']['calendar'] = DB::table('personal_calendars')->tap($mine)->orderBy('name')->limit(self::PICK_LIMIT)->get(['id', 'name'])
                ->map(fn ($r) => ['id' => (string) $r->id, 'name' => (string) $r->name, 'household' => null])->all();
        }
        if (Schema::hasTable('personal_notes')) {
            $out['items']['note'] = DB::table('personal_notes')->tap($mine)->whereNull('deleted_at')->where('status', 'active')
                // A locked note is never offered: its title stays inside the locked area.
                ->tap(fn ($q) => LockedArea::exclude($q, null, $me, 'note', 'personal_notes.id', 'personal_notes.user_id'))->orderByDesc('updated_at')->limit(self::PICK_LIMIT)->get(['id', 'title', 'body'])
                ->map(fn ($r) => ['id' => (string) $r->id, 'name' => (string) (($r->title ?? null) ?: mb_substr((string) $r->body, 0, 60)), 'household' => null])->all();
        }
        // The calendars, notes and files of the households whose link this person decides.
        $households = array_values(array_filter(array_unique(array_column($out['links'], 'household'))));
        if ($households !== []) {
            foreach (['calendar' => ['personal_calendars', 'name', false], 'note' => ['personal_notes', 'title', true], 'file' => ['household_files', 'name', true]] as $kind => [$table, $name, $soft]) {
                if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'household_id')) {
                    continue;
                }
                $rows = DB::table($table)->whereIn('household_id', $households)->when($soft, fn ($q) => $q->whereNull('deleted_at'))
                    ->when($kind === 'note', fn ($q) => LockedArea::exclude($q, null, $me, 'note', 'personal_notes.id', 'personal_notes.user_id'))
                    ->orderByDesc('updated_at')->limit(self::PICK_LIMIT)->get();
                foreach ($rows as $r) {
                    $label = (string) (($r->{$name} ?? null) ?: mb_substr((string) ($r->body ?? ''), 0, 60));
                    $out['items'][$kind][] = ['id' => (string) $r->id, 'name' => $label, 'household' => (string) $r->household_id];
                }
            }
        }

        return $out;
    }

    // ── Answering another node ───────────────────────────────────────────────────────────────

    /**
     * The other node asks what this node shares under one link. The answer holds every item a
     * live grant covers now, sealed for that node.
     *
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public function answer(FederationPeer $peer, string $wire, string $nonce): array
    {
        if (! $this->granted->ready()) {
            return [503, ['state' => 'not_ready']];
        }
        $server = strtolower((string) $peer->server_id);
        $link = $this->granted->link($server, $wire);
        if ($link === null) {
            return [403, ['state' => 'no_link']];
        }
        $items = [];
        $events = 0;
        foreach ($this->granted->grantsFor($link, $server) as $grant) {
            foreach ($this->rowsOf($grant) as [$type, $row]) {
                $key = $type.':'.$row->id;
                if (isset($items[$key]) || count($items) >= self::MAX_ITEMS || ! $this->granted->covers($grant, $type, $row)) {
                    continue;
                }
                $items[$key] = $this->shape($type, $row, $grant);
                if ($type === 'cal') {
                    foreach ($this->eventsOf((string) $row->id, self::MAX_EVENTS - $events, $grant) as $event) {
                        $items['event:'.$event['id']] = $event;
                        $events++;
                    }
                }
            }
        }

        return [200, $this->wire->seal($server, (string) $peer->public_key, $wire, 'list', null, $nonce, [
            'node' => $this->ledgerNodeName(), 'items' => array_values($items),
        ])];
    }

    /**
     * The other node asks for the bytes of one shared file. The check is made again now.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function answerFile(FederationPeer $peer, string $wire, string $fileId, string $nonce): array
    {
        $server = strtolower((string) $peer->server_id);
        if ($this->granted->link($server, $wire) === null) {
            return [403, ['state' => 'no_link']];
        }
        if (! $this->granted->allows($server, $wire, 'file', $fileId)) {
            return [404, ['state' => 'not_shared']];
        }
        $row = LinkedItems::row('file', $fileId);
        $disk = Storage::disk((string) config('household.files.disk', 'local'));
        $path = (string) ($row->path ?? '');
        if ($row === null || $path === '' || ! $disk->exists($path)) {
            return [404, ['state' => 'not_found']];
        }
        $size = (int) $disk->size($path);
        if ($size > self::maxFileBytes()) {
            return [413, ['state' => 'too_large']];
        }
        $content = (string) $disk->get($path);

        return [200, $this->wire->seal($server, (string) $peer->public_key, $wire, 'file', $fileId, $nonce, [
            'id' => (string) $row->id, 'name' => (string) $row->name, 'mime' => (string) $row->mime,
            'bytes' => strlen($content), 'sha256' => hash('sha256', $content), 'content' => base64_encode($content),
        ])];
    }

    /** The largest file that travels in one answer, in bytes. The setting cga.linked_shares.max_file_bytes changes it. */
    public static function maxFileBytes(): int
    {
        return max(1024, (int) config('cga.linked_shares.max_file_bytes', 8 * 1024 * 1024));
    }

    /**
     * The rows one grant may cover: the one item it names, or the items of the store it names
     * that belong to the party that gave it.
     *
     * @return list<array{0: string, 1: object}>
     */
    private function rowsOf(object $grant): array
    {
        $whatType = (string) $grant->what_type;
        if (LinkedItems::isType($whatType)) {
            $row = LinkedItems::row($whatType, (string) $grant->what_id);

            return $row !== null ? [[$whatType, $row]] : [];
        }
        if ($whatType !== 'store' || $grant->grantor_id === null) {
            return [];
        }
        $out = [];
        foreach (LinkedItems::TYPES as $type => $def) {
            $owner = $def['stores'][(string) $grant->what_id] ?? null;
            if ($owner === null || ! Schema::hasTable($def['table'])) {
                continue;
            }
            $q = DB::table($def['table'])->when($def['soft'], fn ($w) => $w->whereNull('deleted_at'));
            if ($owner === 'household') {
                if (! Schema::hasColumn($def['table'], 'household_id')) {
                    continue;
                }
                $q->where('household_id', (string) $grant->grantor_id);
            } else {
                $q->where('user_id', (string) $grant->grantor_id)
                    ->when(Schema::hasColumn($def['table'], 'household_id'), fn ($w) => $w->whereNull('household_id'));
            }
            foreach ($q->when(Schema::hasColumn($def['table'], 'organization_id'), fn ($w) => $w->whereNull('organization_id'))
                ->orderBy('id')->limit(self::MAX_ITEMS)->get() as $row) {
                $out[] = [$type, $row];
            }
        }

        return $out;
    }

    /** One item as it travels. Only the fields a reader needs. */
    private function shape(string $type, object $row, object $grant): array
    {
        $base = ['id' => (string) $row->id, 'grant' => (string) $grant->id, 'owner' => (string) $grant->grantor_name, 'changed_at' => self::utc($row->updated_at ?? null)];

        return match ($type) {
            'cal' => $base + ['kind' => 'calendar', 'title' => (string) $row->name],
            'note' => $base + ['kind' => 'note', 'title' => $row->title !== null ? (string) $row->title : null, 'body' => mb_substr((string) $row->body, 0, self::MAX_BODY)],
            default => $base + ['kind' => 'file', 'title' => (string) $row->name, 'mime' => (string) $row->mime, 'bytes' => (int) $row->bytes],
        };
    }

    /**
     * The events of one shared calendar, from a month ago to a year ahead.
     *
     * @return list<array<string, mixed>>
     */
    private function eventsOf(string $calendarId, int $room, object $grant): array
    {
        if ($room <= 0 || ! Schema::hasTable('personal_events')) {
            return [];
        }

        return DB::table('personal_events')->where('calendar_id', $calendarId)->whereNull('deleted_at')
            ->where('ends_at', '>=', now()->subDays(31))->where('starts_at', '<', now()->addDays(366))
            ->orderBy('starts_at')->limit($room)->get()
            ->map(fn ($e) => [
                'kind' => 'event', 'id' => (string) $e->id, 'parent' => $calendarId, 'grant' => (string) $grant->id, 'owner' => (string) $grant->grantor_name,
                'title' => (string) $e->title, 'starts_at' => self::utc($e->starts_at), 'ends_at' => self::utc($e->ends_at),
                'all_day' => (bool) $e->all_day, 'location' => $e->location !== null ? (string) $e->location : null,
                'body' => $e->notes !== null ? mb_substr((string) $e->notes, 0, self::MAX_BODY) : null,
                'status' => (string) ($e->status ?? 'confirmed'), 'changed_at' => self::utc($e->updated_at ?? null),
            ])->all();
    }

    /** A time in UTC as text, or null. */
    private static function utc(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return Carbon::parse((string) $value)->utc()->format('Y-m-d\TH:i:s\Z');
        } catch (\Throwable) {
            return null;
        }
    }

    private function ledgerNodeName(): string
    {
        $name = Schema::hasTable('instance_settings') ? (string) DB::table('instance_settings')->whereNull('deleted_at')->value('instance_name') : '';

        return trim($name) !== '' ? mb_substr(trim($name), 0, 160) : '';
    }

    /** True when the id is a uuid. A small helper for the controller. */
    public static function isId(mixed $value): bool
    {
        return is_string($value) && Str::isUuid($value);
    }
}
