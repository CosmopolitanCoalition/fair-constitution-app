<?php

namespace App\Services\Atlas;

use App\Models\FederationPeer;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Mesh\PeerBlocks;
use App\Services\Node\SelfAddress;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1116: the map entries that travel between linked boxes.
 *
 * An entry goes to every linked box when its owner opened it to linked boxes or to everybody. It
 * goes over the signed peer channel, sealed to the key of the box that gets it. It ends there after
 * LIFE_DAYS days unless this box sends it again, which it does REFRESH_DAYS days before the end.
 *
 * Taking back: map_entry_sends holds what each box was given. The row is written before the message
 * goes, so an entry that may have arrived can always be taken back. When an entry is hidden, moved
 * or no longer allowed, the box says so at once (changed()). A box that was away hears it from the
 * next pass of atlas:map-entries that reaches it, and its copy ends on its own date in any case.
 *
 * What to send is read again at the moment of sending, never carried from the moment of the choice.
 * Messages to one box go one after the other (a lock), and each one has a higher number than the
 * one before, so an older message never brings a hidden entry back.
 *
 * A box never passes on an entry it got from another box.
 */
class MapExchange
{
    public const SENDS = 'map_entry_sends';

    public const HELD = 'map_entries_held';

    public const PATH = '/api/federation/map-entries';

    public const LIFE_DAYS = 7;

    /** An entry with fewer days left than this is sent again. */
    private const REFRESH_DAYS = 4;

    /** The most entries of one message, and the most this box keeps of one other box. */
    public const BATCH = 50;

    public const MAX_HELD = 5000;

    private const MAX_PEERS = 200;

    /** A box that did not answer is left alone this long by the pass of each minute. */
    private const REST_SECONDS = 300;

    /** The most time one pass takes. The next pass goes on with the boxes that are left. */
    private const PASS_SECONDS = 50.0;

    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    public function __construct(
        private readonly MapChoices $choices,
        private readonly InstanceIdentityService $identity,
        private readonly FederationClient $client,
        private readonly PlaceFacts $places,
    ) {}

    public function ready(): bool
    {
        try {
            return Schema::hasTable(self::SENDS) && Schema::hasTable(self::HELD) && Schema::hasTable('federation_peers');
        } catch (\Throwable) {
            return false;
        }
    }

    // ── Giving ───────────────────────────────────────────────────────────────────────────────

    /**
     * Entries of this box changed. The linked boxes hear it after the answer to the person is out.
     * An entry that is no longer open is marked first, so it is taken back also when this step is lost.
     *
     * @param  list<string>  $entryIds
     */
    public function changed(array $entryIds): void
    {
        try {
            if (! $this->ready() || ! self::linksOn()) {
                return;
            }
            $open = array_keys($this->choices->forBoxes($entryIds)['entries']);
            $gone = array_values(array_diff($entryIds, $open));
            $given = $gone === [] ? 0 : DB::table(self::SENDS)->whereIn('entry_id', $gone)->update(['owed' => 'remove', 'updated_at' => now()]);
            if ($open === [] && $given === 0) {
                return; // no box was given one of these
            }
            dispatch(fn () => app(self::class)->deliver($entryIds, null, true))->afterResponse();
        } catch (\Throwable $e) {
            report($e); // The choice is saved. The pass of each minute sends it.
        }
    }

    /**
     * Brings the linked boxes up to date, or one of them, or about these entries only. `$now` also
     * tries a box that did not answer a moment ago.
     *
     * @param  list<string>|null  $entryIds
     * @return int how many messages about an entry arrived
     */
    public function deliver(?array $entryIds = null, ?string $server = null, bool $now = false): int
    {
        if (! $this->ready() || ! self::linksOn()) {
            return 0;
        }
        $done = 0;
        $end = microtime(true) + self::PASS_SECONDS;
        // A box that did not answer a moment ago comes last, so it never holds up a removal on the others.
        $peers = collect($this->peers($server))->sortBy(fn (FederationPeer $p) => Cache::has('map-entries:rest:'.$p->server_id) ? 1 : 0)->values();
        foreach ($peers as $peer) {
            if (microtime(true) >= $end) {
                break;
            }
            $rest = 'map-entries:rest:'.$peer->server_id;
            if (! $now && Cache::has($rest)) {
                continue;
            }
            try {
                [$sent, $answers] = Cache::lock('map-entries:'.$peer->server_id, 120)->block($entryIds === null ? 1 : 15, fn () => $this->deliverTo($peer, $entryIds));
            } catch (LockTimeoutException) {
                continue; // another pass is with this box now
            }
            $done += $sent;
            $answers ? Cache::forget($rest) : Cache::put($rest, true, self::REST_SECONDS);
        }

        return $done;
    }

    /** What has passed its date goes, on both sides. */
    public function prune(): void
    {
        if ($this->ready()) {
            // An entry that ended over there needs no taking back any more.
            DB::table(self::SENDS)->where('expires_at', '<', now()->subDay())->delete();
            DB::table(self::HELD)->where('expires_at', '<', now())->delete();
        }
    }

    /** @return array{0: int, 1: bool} how many arrived, and whether the box answers */
    private function deliverTo(FederationPeer $peer, ?array $entryIds): array
    {
        $server = (string) $peer->server_id;
        $done = 0;
        // What this box may show now, page by page.
        $after = null;
        do {
            // The number is taken before the read, so a later change always has a higher one.
            $seq = (int) now()->getPreciseTimestamp(3);
            $page = $this->choices->forBoxes($entryIds, $after);
            $after = $page['last'];
            $given = $this->given($server, array_keys($page['entries']));
            $ops = [];
            foreach ($page['entries'] as $id => $entry) {
                $entry = $this->outgoing($entry);
                $digest = hash('sha256', json_encode($entry, self::JSON));
                $row = $given[$id] ?? null;
                if ($row !== null && $row->owed === null && $row->digest === $digest && Carbon::parse($row->expires_at)->gt(now()->addDays(self::REFRESH_DAYS))) {
                    continue;
                }
                $ops[] = ['op' => 'put', 'id' => $id, 'seq' => max($seq, (int) ($row->seq ?? 0) + 1), 'entry' => $entry, 'digest' => $digest];
            }
            foreach (array_chunk($ops, self::BATCH) as $batch) {
                if (! $this->send($peer, $batch)) {
                    return [$done, false];
                }
                $done += count($batch);
            }
        } while ($entryIds === null && $after !== null);

        // What the box was given and may not have any more.
        $from = null;
        do {
            $rows = DB::table(self::SENDS)->where('peer_server_id', $server)
                ->when($entryIds !== null, fn ($q) => $q->whereIn('entry_id', $entryIds))
                ->when($from !== null, fn ($q) => $q->where('entry_id', '>', $from))->orderBy('entry_id')->limit(200)->get();
            $open = $this->choices->forBoxes($rows->pluck('entry_id')->map(fn ($v) => (string) $v)->all())['entries'];
            $gone = $rows->filter(fn ($r) => ! isset($open[(string) $r->entry_id]))
                ->map(fn ($r) => ['op' => 'remove', 'id' => (string) $r->entry_id, 'seq' => max((int) now()->getPreciseTimestamp(3), (int) $r->seq + 1)])->values()->all();
            foreach (array_chunk($gone, self::BATCH) as $batch) {
                if (! $this->send($peer, $batch)) {
                    return [$done, false];
                }
                $done += count($batch);
            }
            $from = $rows->last()?->entry_id;
        } while ($entryIds === null && $rows->count() === 200);

        return [$done, true];
    }

    /** Sends one message. The rows say what is owed before it goes, and are settled only by an answer. */
    private function send(FederationPeer $peer, array $ops): bool
    {
        $server = (string) $peer->server_id;
        $until = now()->addDays(self::LIFE_DAYS);
        foreach ($ops as $op) {
            $row = DB::table(self::SENDS)->where('peer_server_id', $server)->where('entry_id', $op['id']);
            // The time stays when the same message is owed already, so the status page says how long it waits.
            (clone $row)->where(fn ($q) => $q->whereNull('owed')->orWhere('owed', '!=', $op['op']))->update(['updated_at' => now()]);
            $values = ['seq' => $op['seq'], 'owed' => $op['op']] + ($op['op'] === 'put' ? ['digest' => $op['digest'], 'expires_at' => $until] : []);
            if ($row->update($values) === 0) {
                DB::table(self::SENDS)->insert($values + ['id' => (string) Str::uuid(), 'peer_server_id' => $server, 'entry_id' => $op['id'], 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        $wire = array_map(fn ($op) => ['op' => $op['op'], 'id' => $op['id'], 'seq' => $op['seq']]
            + ($op['op'] === 'put' ? ['entry' => $op['entry'], 'until' => $until->timestamp] : []), $ops);
        try {
            $answer = $this->client->post((string) $peer->url, self::PATH, [
                'version' => 1, 'sealed' => InstanceIdentityService::sealTo((string) $peer->public_key, json_encode(['entries' => $wire], self::JSON)),
            ], max(1, (int) config('cga.capability.read_timeout_seconds', 5)));
            if (! $answer->successful() || $answer->json('state') !== 'ok') {
                return false;
            }
        } catch (\Throwable) {
            return false;
        }
        foreach ($ops as $op) {
            // Only the row as it was sent is settled: a hide that came in between stays owed.
            $row = DB::table(self::SENDS)->where('peer_server_id', $server)->where('entry_id', $op['id'])->where('seq', $op['seq'])->where('owed', $op['op']);
            $op['op'] === 'put' ? $row->update(['owed' => null, 'updated_at' => now()]) : $row->delete();
        }

        return true;
    }

    /** An entry as it leaves: a link names the address other boxes know, or it stays here. */
    private function outgoing(array $entry): array
    {
        unset($entry['picture']);
        if (isset($entry['card'])) {
            $base = rtrim((string) SelfAddress::url(), '/');
            $parts = parse_url((string) $entry['card']);
            $entry['card'] = $base.($parts['path'] ?? '').(isset($parts['query']) ? '?'.$parts['query'] : '');
            if ($base === '') {
                unset($entry['card']);
            }
        }

        return $entry;
    }

    // ── Getting ──────────────────────────────────────────────────────────────────────────────

    /**
     * One message of a linked box. The signature was checked with the key this box holds for it.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function receive(FederationPeer $peer, array $body): array
    {
        if (! $this->ready()) {
            return [503, ['state' => 'not_ready']];
        }
        $server = strtolower((string) $peer->server_id);
        try {
            $data = is_string($body['sealed'] ?? null) ? json_decode($this->identity->openSealed($body['sealed']), true, 16) : null;
        } catch (\Throwable) {
            $data = null;
        }
        $ops = is_array($data) ? ($data['entries'] ?? null) : null;
        if (! Str::isUuid($server) || ! is_array($ops) || ! array_is_list($ops) || count($ops) > self::BATCH) {
            return [422, ['state' => 'invalid']];
        }
        foreach ($ops as $op) {
            if (! is_array($op) || ! is_string($op['id'] ?? null) || ! Str::isUuid($op['id']) || ! is_int($op['seq'] ?? null) || $op['seq'] < 1) {
                return [422, ['state' => 'invalid']];
            }
        }
        $reach = (array) (((array) ($peer->metadata ?? []))['reach'] ?? []);
        $hosts = MapEntryClean::hosts(array_merge([(string) $peer->url], (array) ($reach['addresses'] ?? [])));
        $kept = 0;
        foreach ($ops as $op) {
            $kept += $this->take($peer, $server, $op, $hosts) ? 1 : 0;
        }

        return [200, ['state' => 'ok', 'kept' => $kept]];
    }

    /** @param list<string> $hosts */
    private function take(FederationPeer $peer, string $server, array $op, array $hosts): bool
    {
        $id = strtolower($op['id']);
        $row = DB::table(self::HELD)->where('source_server_id', $server)->where('entry_id', $id)->first(['id', 'seq', 'subject_type']);
        $entry = ($op['op'] ?? null) === 'put' ? MapEntryClean::entry(['id' => $id] + (array) ($op['entry'] ?? []), $hosts) : null;
        $audience = $op['entry']['audience'] ?? null;
        $until = min((int) ($op['until'] ?? 0), now()->addDays(self::LIFE_DAYS)->timestamp);
        if ($entry === null || ! in_array($audience, ['linked', 'public'], true) || $until <= now()->timestamp) {
            // Taken back, or not readable. Hiding is always followed: nothing of the entry stays.
            if ($row !== null) {
                DB::table(self::HELD)->where('id', $row->id)->update(['seq' => max((int) $row->seq, $op['seq']), 'audience' => null, 'entry' => null,
                    'south' => null, 'west' => null, 'north' => null, 'east' => null, 'removed_at' => now(), 'updated_at' => now()]);
                if ($row->subject_type === 'node') {
                    $this->forgetReachEntry($peer);
                }
            } elseif (($op['op'] ?? null) === 'remove' && $this->room($server)) {
                // The message that brought the entry can still be on its way. The number is kept, so that one comes too late.
                DB::table(self::HELD)->insertOrIgnore(['id' => (string) Str::uuid(), 'source_server_id' => $server, 'entry_id' => $id, 'seq' => $op['seq'],
                    'removed_at' => now(), 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);
            }

            return false;
        }
        if ($row !== null && $op['seq'] <= (int) $row->seq) {
            return false; // an older message, or the same one again
        }
        if ($row === null && ! $this->room($server)) {
            return false;
        }
        $edges = $entry['level'] === 'square' ? $entry['square']['bounds'] : ($this->places->bounds([$entry['place']['id']])[$entry['place']['id']] ?? ['south' => null, 'west' => null, 'north' => null, 'east' => null]);
        $values = $edges + ['seq' => $op['seq'], 'subject_type' => $entry['type'], 'audience' => $audience, 'entry' => json_encode($entry, self::JSON),
            'removed_at' => null, 'expires_at' => Carbon::createFromTimestamp($until), 'updated_at' => now()];
        if ($row !== null) {
            // Asked again in the write: a newer message can arrive between the read above and here.
            return DB::table(self::HELD)->where('id', $row->id)->where('seq', '<', $op['seq'])->update($values) > 0;
        } else {
            DB::table(self::HELD)->insertOrIgnore($values + ['id' => (string) Str::uuid(), 'source_server_id' => $server, 'entry_id' => $id, 'created_at' => now()]);
        }

        return true;
    }

    private function room(string $server): bool
    {
        return DB::table(self::HELD)->where('source_server_id', $server)->count() < self::MAX_HELD;
    }

    /** The same entry of a node can stand in its reach document, read before. It goes with this one. */
    private function forgetReachEntry(FederationPeer $peer): void
    {
        $metadata = (array) ($peer->metadata ?? []);
        if (isset($metadata['reach']['map_entry'])) {
            unset($metadata['reach']['map_entry']);
            $peer->metadata = $metadata;
            $peer->save();
        }
    }

    /**
     * The entries of the linked boxes this reader sees, the newest first. A public one is for
     * everybody, a linked one for people signed in here. A box that is blocked or no longer linked
     * shows nothing from the same moment. The size of an area is checked again with the map data here.
     *
     * @return list<array<string, mixed>> each with `box`, the name of the box it came from
     */
    public function layer(MapViewer $viewer, int $limit, ?MapView $view = null): array
    {
        return array_map(fn ($e) => array_diff_key($e, ['server_id' => 0]), $this->seen($viewer, $limit, $view));
    }

    /**
     * How each linked box shows itself to this reader, for the mesh status page. A box that shows no
     * place to the reader is not in the answer.
     *
     * @return array<string, array<string, mixed>> server id => entry
     */
    public function boxes(MapViewer $viewer): array
    {
        $out = [];
        foreach ($this->seen($viewer, self::MAX_PEERS, null, 'node') as $e) {
            $out[$e['server_id']] ??= array_diff_key($e, ['server_id' => 0]);
        }

        return $out;
    }

    /** The entries of layer(), or of one kind only, each with the server id of its box. @return list<array<string, mixed>> */
    private function seen(MapViewer $viewer, int $limit, ?MapView $view, ?string $type = null): array
    {
        if ($viewer->kind === 'box' || ! $this->ready()) {
            return [];
        }
        $names = [];
        $reach = [];
        foreach ($this->peers(null) as $peer) {
            $names[strtolower((string) $peer->server_id)] = (string) ($peer->name ?: $peer->url ?: $peer->server_id);
            $stands = ((array) ($peer->metadata ?? []))['reach']['map_entry'] ?? null;
            if (is_array($stands) && (int) ($stands['until'] ?? 0) > now()->timestamp) {
                $reach[strtolower((string) $peer->server_id)] = $stands;
            }
        }
        if ($names === []) {
            return [];
        }
        $q = DB::table(self::HELD)->whereIn('source_server_id', array_keys($names))->whereNull('removed_at')->where('expires_at', '>', now())
            ->when($type !== null, fn ($t) => $t->where('subject_type', $type))
            ->whereIn('audience', $viewer->kind === 'person' ? ['linked', 'public'] : ['public']);
        $view?->narrow($q);
        $out = [];
        foreach ($q->orderByDesc('updated_at')->limit(max(1, $limit))->get(['source_server_id', 'entry']) as $r) {
            $entry = json_decode((string) $r->entry, true);
            if (is_array($entry)) {
                $out[] = $entry + ['box' => $names[strtolower((string) $r->source_server_id)], 'server_id' => strtolower((string) $r->source_server_id)];
            }
        }
        // A node that opened its entry to everybody also says it in its reach document. The entry that came
        // over the channel, or the word that it is gone, is the newer one.
        if ($reach !== []) {
            $told = DB::table(self::HELD)->whereIn('source_server_id', array_keys($reach))->where('subject_type', 'node')->where('expires_at', '>', now())
                ->distinct()->pluck('source_server_id')->map(fn ($v) => strtolower((string) $v))->all();
            foreach (array_diff_key($reach, array_flip($told)) as $server => $entry) {
                unset($entry['until']);
                $place = $entry['place']['id'] ?? null;
                $edges = $entry['square']['bounds'] ?? ($place === null ? null : ($this->places->bounds([$place])[$place] ?? null));
                if ($view === null || $view->touches($edges)) {
                    $out[] = $entry + ['box' => $names[$server], 'server_id' => $server];
                }
            }
        }

        return $this->largeEnough($out);
    }

    /**
     * An area this box knows as too small does not show, whatever the other box says. An area it knows
     * has the name of this box's own map data, so another box cannot call one place by the name of another.
     *
     * @param  list<array<string, mixed>>  $entries
     * @return list<array<string, mixed>>
     */
    private function largeEnough(array $entries): array
    {
        $places = $this->places->places(array_map(fn ($e) => (string) $e['place']['id'], array_filter($entries, fn ($e) => isset($e['place']['id']))));

        $out = [];
        foreach ($entries as $e) {
            $known = $places[$e['place']['id'] ?? ''] ?? null;
            if ($known !== null) {
                if (($known['population'] ?? 0) < MapChoices::AREA_FLOOR) {
                    continue;
                }
                $e['place']['name'] = $known['name'];
            }
            $out[] = $e;
        }

        return $out;
    }

    // ── Small reads ──────────────────────────────────────────────────────────────────────────

    /** @return list<FederationPeer> the linked boxes that are not blocked, or the one named */
    private function peers(?string $server): array
    {
        // One read of the blocks in force. A block whose end was approved is asked about on its own.
        $blocked = PeerBlocks::ready() ? DB::table('peer_blocks')->whereNull('ended_at')->limit(200)->pluck('server_id')->map(fn ($v) => (string) $v)->all() : [];

        return FederationPeer::query()->when($server !== null, fn ($q) => $q->where('server_id', $server))
            ->whereNotNull('public_key')->orderBy('created_at')->limit(self::MAX_PEERS)->get()
            ->filter(fn (FederationPeer $p) => $p->isTrusted() && (string) $p->public_key !== '' && (string) $p->url !== '' 
                && ! (in_array((string) $p->server_id, $blocked, true) && PeerBlocks::blocks((string) $p->server_id)))
            ->values()->all();
    }

    /** @param list<string> $ids @return array<string, object> */
    private function given(string $server, array $ids): array
    {
        return $ids === [] ? [] : DB::table(self::SENDS)->where('peer_server_id', $server)->whereIn('entry_id', $ids)->get()->keyBy(fn ($r) => (string) $r->entry_id)->all();
    }

    private static function linksOn(): bool
    {
        try {
            return (bool) DB::table('instance_settings')->whereNull('deleted_at')->value('federation_enabled');
        } catch (\Throwable) {
            return false;
        }
    }
}
