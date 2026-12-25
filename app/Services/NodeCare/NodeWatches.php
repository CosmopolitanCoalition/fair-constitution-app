<?php

namespace App\Services\NodeCare;

use App\Models\User;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Mesh\PeerRefusals;
use App\Services\Mesh\WaitingDeliveries;
use App\Services\Notifier\Notifier;
use Carbon\CarbonInterval;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane node-watch-copies (W-0742) - another node tells the owner when this node is down.
 *
 * The owner of a node (A) asks a linked node (B) to watch it. The ask travels over the signed peer
 * channel and hangs on an approved link (peer_links). B's operator approves it, and names the
 * person on B who is told: the owner's own account on B, found by the address the owner gave for
 * this watch only. The watch is a grant: B's operator ends it at any time, and so does the owner.
 *
 * B checks A with a light signed request on the interval of the watch. After the set number of
 * missed checks in a row, B raises one top-priority signal to that person through its own notifier,
 * which also reaches the phone by B's own push path. When A answers again B raises one more signal,
 * with how long A was down. While the state stays the same nothing is raised again.
 *
 * Before an update or a shutdown on purpose, A announces a quiet time to its watchers. Missed checks
 * in that time are not counted, so no alarm is raised.
 *
 * Both nodes hold a row with the same wire_id: "watched" on A, "watcher" on B. A message that arrives
 * twice changes nothing. Methods that change something return null when they succeed, or one plain
 * sentence that says why they did not.
 * A refusal (403 or 422) is recorded for the mesh health page by the peer channel (VerifyPeerSignature).
 * A check for a watch this node does not have (404) is recorded here.
 */
class NodeWatches
{
    public const STATUSES = ['pending', 'active', 'refused', 'ended'];

    /** How many rows each list on the page holds. */
    private const LIST_LIMIT = 100;

    /** The most asks from one node that wait for the operator here at one time. */
    private const PENDING_LIMIT = 20;

    /** Answers of the other node that end a delivery that is owed. */
    private const FINAL_ANSWERS = ['pending', 'active', 'refused', 'ended', 'not_found', 'refused_link', 'invalid'];

    public function __construct(
        private readonly NodeCareWire $wire,
        private readonly InstanceIdentityService $identity,
    ) {}

    /** True when this node holds the tables. A box before its database update has none. */
    public function ready(): bool
    {
        return Schema::hasTable('node_watches') && Schema::hasTable('peer_links');
    }

    // ── On the watched node (A) ──────────────────────────────────────────────────────────────

    /**
     * The owner asks the node at the other end of one link to watch this node.
     * $contact is the owner's address on that node. The other node uses it for this watch only.
     */
    public function ask(User $by, string $linkId, string $contact, ?int $everyMinutes, ?int $misses): ?string
    {
        if (! $this->ready()) {
            return __('Watches are not ready on this box yet.');
        }
        $link = Str::isUuid($linkId) ? DB::table('peer_links')->where('id', $linkId)->where('status', 'active')->whereNotNull('peer_server_id')->first() : null;
        if ($link === null) {
            return __('Choose a linked box first.');
        }
        $contact = mb_substr(trim($contact), 0, 190);
        if (! str_contains($contact, '@')) {
            return __('Enter your address on that box, so it knows whom to tell.');
        }
        $open = DB::table('node_watches')->where('side', 'watched')->where('peer_server_id', (string) $link->peer_server_id)
            ->whereIn('status', ['pending', 'active'])->exists();
        if ($open) {
            return __('That box already watches this box, or the ask waits there.');
        }
        $every = $this->every($everyMinutes !== null ? $everyMinutes * 60 : null);
        $allowed = $this->misses($misses);
        $id = (string) Str::uuid();
        DB::table('node_watches')->insert([
            'id' => $id, 'wire_id' => $id, 'side' => 'watched', 'link_id' => (string) $link->id,
            'peer_server_id' => (string) $link->peer_server_id, 'peer_name' => $link->peer_name,
            'status' => 'pending', 'owner_name' => $this->nameOf($by), 'contact' => $contact,
            'asked_by_user_id' => (string) $by->id, 'every_seconds' => $every, 'misses_allowed' => $allowed,
            'owed' => 'ask', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->deliver($id);

        return null;
    }

    /**
     * Answers one check from the node that watches this node. The answer says "up" while the watch
     * stands here, and "ended" when it does not.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function answerCheck(string $serverId, string $wire): array
    {
        if (! $this->ready()) {
            return [503, ['state' => 'not_ready']];
        }
        if (! Str::isUuid($wire)) {
            return [422, ['state' => 'invalid']];
        }
        $row = DB::table('node_watches')->where('wire_id', $wire)->where('side', 'watched')->first();
        if ($row === null || (string) $row->peer_server_id !== $serverId) {
            PeerRefusals::record($serverId, 'refused_entry', NodeCareWire::CHECK_PATH, 'node-watch: a check for a watch this box does not have');

            return [404, ['state' => 'not_found']];
        }
        if (in_array($row->status, ['ended', 'refused'], true) || ! $this->linkStands($row)) {
            return [200, ['state' => 'ended']];
        }
        if ($row->status === 'pending') {
            // A check from the node that was asked proves it approved. Its decision may still be on the way.
            DB::table('node_watches')->where('id', $row->id)->where('status', 'pending')->update(['status' => 'active', 'owed' => null, 'updated_at' => now()]);
        }
        DB::table('node_watches')->where('id', $row->id)->update(['last_check_at' => now(), 'updated_at' => now()]);

        return [200, ['state' => 'up', 'server_id' => $this->identity->serverId()]];
    }

    /**
     * Tells every node that watches this node that it goes quiet for a while, for an update or a
     * shutdown on purpose. Missed checks in that time raise no alarm.
     *
     * @return array{told: int, failed: int, until: string}
     */
    public function announceQuiet(int $minutes, ?string $reason): array
    {
        $max = max(1, (int) config('node_care.watch.quiet_max_minutes', 1440));
        $until = now()->addMinutes(max(1, min($max, $minutes)));
        $out = ['told' => 0, 'failed' => 0, 'until' => $until->toIso8601String()];
        if (! $this->ready()) {
            return $out;
        }
        $reason = $reason !== null && trim($reason) !== '' ? mb_substr(strip_tags(trim($reason)), 0, 200) : null;
        $rows = DB::table('node_watches')->where('side', 'watched')->where('status', 'active')->orderBy('created_at')->limit(self::LIST_LIMIT)->get();
        foreach ($rows as $row) {
            $answer = $this->wire->post((string) $row->peer_server_id, NodeCareWire::WATCH_PATH, [
                'type' => 'quiet', 'wire' => (string) $row->wire_id, 'until' => $until->toIso8601String(), 'reason' => $reason,
            ]);
            if (($answer['state'] ?? null) === 'quiet') {
                $out['told']++;
                DB::table('node_watches')->where('id', $row->id)->update(['quiet_until' => $until, 'quiet_reason' => $reason, 'updated_at' => now()]);
            } else {
                $out['failed']++;
            }
        }

        return $out;
    }

    // ── On the watching node (B) ─────────────────────────────────────────────────────────────

    /**
     * The operator of this node approves or refuses a watch. An approval names the person on this
     * node who is told: by default the person whose address the owner gave.
     */
    public function decide(User $by, string $watchId, bool $approve, ?string $notifyAddress): ?string
    {
        $row = $this->ready() && Str::isUuid($watchId) ? DB::table('node_watches')->where('id', $watchId)->where('side', 'watcher')->first() : null;
        if ($row === null) {
            return __('This watch was not found.');
        }
        if ($row->status !== 'pending') {
            return __('This watch is already decided.');
        }
        $update = ['decided_by_name' => $this->nameOf($by), 'owed' => 'decision', 'updated_at' => now()];
        if ($approve) {
            $address = trim((string) ($notifyAddress ?: $row->contact));
            // One lookup by the unique address index. No list of people is read.
            $person = $address !== '' ? DB::table('users')->where('email', mb_strtolower($address))->whereNull('deleted_at')->first(['id']) : null;
            if ($person === null && $address !== '') {
                $person = DB::table('users')->where('email', $address)->whereNull('deleted_at')->first(['id']);
            }
            if ($person === null) {
                return __('No one on this box has that address. Ask the owner to make an account here first, or enter the address of a person on this box.');
            }
            $update += ['status' => 'active', 'notify_user_id' => (string) $person->id, 'next_check_at' => now(), 'state' => 'unknown', 'misses' => 0];
        } else {
            $update += ['status' => 'refused'];
        }
        DB::table('node_watches')->where('id', $row->id)->where('status', 'pending')->update($update);
        $this->deliver((string) $row->id);

        return null;
    }

    /**
     * Checks every watched node that is due, a bounded batch at a time. Returns what happened.
     *
     * @return array{checked: int, down: int, back: int, ended: int}
     */
    public function checkDue(?int $limit = null): array
    {
        $out = ['checked' => 0, 'down' => 0, 'back' => 0, 'ended' => 0];
        if (! $this->ready()) {
            return $out;
        }
        $limit = max(1, $limit ?? (int) config('node_care.watch.batch', 200));
        $rows = DB::table('node_watches')->where('side', 'watcher')->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('next_check_at')->orWhere('next_check_at', '<=', now()))
            ->orderBy('next_check_at')->limit($limit)->get();
        foreach ($rows as $row) {
            $result = $this->checkOne($row);
            $out['checked']++;
            if ($result !== null) {
                $out[$result]++;
            }
        }

        return $out;
    }

    /** One check of one watched node. Gives "down", "back", "ended" or null. */
    private function checkOne(object $row): ?string
    {
        $now = now();
        $base = ['last_check_at' => $now, 'next_check_at' => $now->copy()->addSeconds((int) $row->every_seconds), 'updated_at' => $now];
        if (! $this->linkStands($row)) {
            DB::table('node_watches')->where('id', $row->id)->update($base + ['status' => 'ended', 'ended_side' => 'watcher', 'ended_at' => $now]);

            return 'ended';
        }
        $answer = $this->wire->check((string) $row->peer_server_id, (string) $row->wire_id);
        $state = $answer['state'] ?? null;
        $answeredBy = (string) ($answer['server_id'] ?? '');

        if ($state === 'ended') {
            DB::table('node_watches')->where('id', $row->id)->update($base + ['status' => 'ended', 'ended_side' => 'watched', 'ended_at' => $now]);

            return 'ended';
        }
        if ($state === 'up' && strtolower($answeredBy) === strtolower((string) $row->peer_server_id)) {
            $wasDown = $row->state === 'down';
            DB::table('node_watches')->where('id', $row->id)->update($base + [
                'state' => 'up', 'misses' => 0, 'down_since' => null, 'last_ok_at' => $now,
            ]);
            if ($wasDown) {
                $this->tellBack($row, $now);

                return 'back';
            }

            return null;
        }

        // A missed check. In a quiet time the owner announced, it is not counted.
        $quiet = $row->quiet_until !== null && Carbon::parse($row->quiet_until)->greaterThan($now);
        if ($quiet) {
            DB::table('node_watches')->where('id', $row->id)->update($base + ['misses' => 0]);

            return null;
        }
        $misses = (int) $row->misses + 1;
        if ($misses >= (int) $row->misses_allowed && $row->state !== 'down') {
            $since = $row->last_ok_at !== null ? Carbon::parse($row->last_ok_at) : $now;
            DB::table('node_watches')->where('id', $row->id)->update($base + ['misses' => $misses, 'state' => 'down', 'down_since' => $since]);
            $this->tellDown($row, $since);

            return 'down';
        }
        DB::table('node_watches')->where('id', $row->id)->update($base + ['misses' => $misses]);

        return null;
    }

    /** One top-priority signal: the watched node does not answer. */
    private function tellDown(object $row, Carbon $since): void
    {
        if ($row->notify_user_id === null || ! Notifier::ready()) {
            return;
        }
        $name = $this->peerLabel($row);
        app(Notifier::class)->toPerson((string) $row->notify_user_id, 'node_watch', 1,
            fn () => __('Your box :name is not answering', ['name' => $name]),
            fn () => trans_choice('{1} The last answer came at :time. This box checks it every :minutes minute.|[2,*] The last answer came at :time. This box checks it every :minutes minutes.', (int) (max(1, intdiv((int) $row->every_seconds, 60))), [
                'time' => $since->utc()->format('Y-m-d H:i').' UTC', 'minutes' => max(1, intdiv((int) $row->every_seconds, 60)),
            ]),
            'nwc:'.$row->wire_id.':down:'.$since->timestamp);
    }

    /** One more signal: the watched node answers again, with how long it was down. */
    private function tellBack(object $row, Carbon $now): void
    {
        if ($row->notify_user_id === null || ! Notifier::ready()) {
            return;
        }
        $since = $row->down_since !== null ? Carbon::parse($row->down_since) : $now;
        // Lane reader-language: the words and the length of time are in the language of the person who is told.
        $for = fn () => CarbonInterval::seconds(max(0, $now->getTimestamp() - $since->getTimestamp()))->cascade()->locale(str_replace('-', '_', app()->getLocale()))->forHumans(['parts' => 2]);
        app(Notifier::class)->toPerson((string) $row->notify_user_id, 'node_watch', 2,
            fn () => __('Your box :name answers again', ['name' => $this->peerLabel($row)]),
            fn () => __('It was down for :time.', ['time' => $for()]),
            'nwc:'.$row->wire_id.':back:'.$now->timestamp);
    }

    // ── Either side ──────────────────────────────────────────────────────────────────────────

    /** Either side ends a watch. It stops here in this step, and the other node is told. */
    public function end(User $by, string $watchId): ?string
    {
        $row = $this->ready() && Str::isUuid($watchId) ? DB::table('node_watches')->where('id', $watchId)->first() : null;
        if ($row === null) {
            return __('This watch was not found.');
        }
        $changed = DB::table('node_watches')->where('id', $row->id)->whereIn('status', ['pending', 'active'])->update([
            'status' => 'ended', 'ended_side' => $row->side, 'ended_at' => now(), 'owed' => 'end',
            'decided_by_name' => $row->decided_by_name ?? $this->nameOf($by), 'updated_at' => now(),
        ]);
        if ($changed !== 1) {
            return __('This watch has already ended.');
        }
        $this->deliver((string) $row->id);

        return null;
    }

    /**
     * Takes one watch message from a trusted node. The signature is already checked. The sender is
     * the node the signature names, never a value in the body.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function receive(string $serverId, ?string $serverName, array $body): array
    {
        if (! $this->ready()) {
            return [503, ['state' => 'not_ready']];
        }
        foreach (['type', 'wire', 'link', 'owner_name', 'contact', 'every_seconds', 'misses', 'decision', 'decided_by_name', 'until', 'reason'] as $field) {
            if (isset($body[$field]) && ! is_scalar($body[$field])) {
                return [422, ['state' => 'invalid']];
            }
        }
        $wire = (string) ($body['wire'] ?? '');
        if (! Str::isUuid($wire)) {
            return [422, ['state' => 'invalid']];
        }

        return match ((string) ($body['type'] ?? '')) {
            'ask' => $this->takeAsk($serverId, $serverName, $wire, $body),
            'decision' => $this->takeDecision($serverId, $wire, $body),
            'end' => $this->takeEnd($serverId, $wire),
            'quiet' => $this->takeQuiet($serverId, $wire, $body),
            default => [422, ['state' => 'invalid']],
        };
    }

    /** On the watching node: a node asks to be watched. The operator decides later. */
    private function takeAsk(string $serverId, ?string $serverName, string $wire, array $body): array
    {
        $linkWire = (string) ($body['link'] ?? '');
        $link = Str::isUuid($linkWire)
            ? DB::table('peer_links')->where('wire_id', $linkWire)->where('peer_server_id', $serverId)->where('status', 'active')->first()
            : null;
        if ($link === null) {
            return [403, ['state' => 'refused_link']];
        }
        $existing = DB::table('node_watches')->where('wire_id', $wire)->first();
        if ($existing !== null) {
            if ((string) $existing->peer_server_id !== $serverId || $existing->side !== 'watcher') {
                return [403, ['state' => 'refused_link']];
            }

            return [200, ['state' => (string) $existing->status]];
        }
        // A linked node waits for the operator with a bounded number of asks, so it cannot fill the table.
        if (DB::table('node_watches')->where('side', 'watcher')->where('peer_server_id', $serverId)->where('status', 'pending')->count() >= self::PENDING_LIMIT) {
            return [429, ['state' => 'busy']];
        }
        $contact = mb_substr(trim((string) ($body['contact'] ?? '')), 0, 190);
        DB::table('node_watches')->insert([
            'id' => (string) Str::uuid(), 'wire_id' => $wire, 'side' => 'watcher', 'link_id' => (string) $link->id,
            'peer_server_id' => $serverId, 'peer_name' => $serverName !== null ? mb_substr(strip_tags($serverName), 0, 160) : $link->peer_name,
            'status' => 'pending', 'owner_name' => mb_substr(strip_tags(trim((string) ($body['owner_name'] ?? ''))), 0, 160) ?: null,
            'contact' => $contact !== '' ? strip_tags($contact) : null,
            'every_seconds' => $this->every(isset($body['every_seconds']) ? (int) $body['every_seconds'] : null),
            'misses_allowed' => $this->misses(isset($body['misses']) ? (int) $body['misses'] : null),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return [200, ['state' => 'pending']];
    }

    /** On the watched node: the decision of the node that was asked. */
    private function takeDecision(string $serverId, string $wire, array $body): array
    {
        $row = $this->mine($serverId, $wire, 'watched');
        if ($row === null) {
            return [404, ['state' => 'not_found']];
        }
        if ($row->status !== 'pending') {
            return [200, ['state' => (string) $row->status]];
        }
        $approved = (string) ($body['decision'] ?? '') === 'approved';
        DB::table('node_watches')->where('id', $row->id)->where('status', 'pending')->update([
            'status' => $approved ? 'active' : 'refused', 'owed' => null,
            'decided_by_name' => mb_substr(strip_tags((string) ($body['decided_by_name'] ?? '')), 0, 160) ?: null, 'updated_at' => now(),
        ]);

        return [200, ['state' => $approved ? 'active' : 'refused']];
    }

    /** Either side: the other node ended the watch. */
    private function takeEnd(string $serverId, string $wire): array
    {
        $row = DB::table('node_watches')->where('wire_id', $wire)->first();
        if ($row === null || (string) $row->peer_server_id !== $serverId) {
            return [404, ['state' => 'not_found']];
        }
        DB::table('node_watches')->where('id', $row->id)->whereIn('status', ['pending', 'active'])->update([
            'status' => 'ended', 'ended_side' => $row->side === 'watched' ? 'watcher' : 'watched', 'ended_at' => now(), 'owed' => null, 'updated_at' => now(),
        ]);

        return [200, ['state' => 'ended']];
    }

    /** On the watching node: the watched node goes quiet until a time, for an update or a shutdown on purpose. */
    private function takeQuiet(string $serverId, string $wire, array $body): array
    {
        $row = $this->mine($serverId, $wire, 'watcher');
        if ($row === null || $row->status !== 'active') {
            return [404, ['state' => 'not_found']];
        }
        try {
            $until = Carbon::parse((string) ($body['until'] ?? ''));
        } catch (\Throwable) {
            return [422, ['state' => 'invalid']];
        }
        $max = now()->addMinutes(max(1, (int) config('node_care.watch.quiet_max_minutes', 1440)));
        if ($until->greaterThan($max)) {
            $until = $max;
        }
        $reason = trim((string) ($body['reason'] ?? ''));
        DB::table('node_watches')->where('id', $row->id)->update([
            'quiet_until' => $until->lessThan(now()) ? null : $until, 'quiet_reason' => $reason !== '' ? mb_substr(strip_tags($reason), 0, 200) : null,
            'misses' => 0, 'updated_at' => now(),
        ]);

        return [200, ['state' => 'quiet', 'until' => $until->toIso8601String()]];
    }

    /** Sends again what the other node has not received yet. Returns how many arrived. */
    public function resendOwed(int $limit = 200): int
    {
        if (! $this->ready()) {
            return 0;
        }
        $done = 0;
        foreach (DB::table('node_watches')->whereNotNull('owed')->orderBy('updated_at')->limit($limit)->pluck('id') as $id) {
            $done += (int) $this->deliver((string) $id);
        }

        return $done;
    }

    /** Delivers the message this node owes for one watch. True when the other node took it. */
    private function deliver(string $id): bool
    {
        $row = DB::table('node_watches')->where('id', $id)->first();
        if ($row === null || $row->owed === null) {
            return false;
        }
        $message = match ((string) $row->owed) {
            'ask' => ['type' => 'ask', 'wire' => (string) $row->wire_id, 'link' => $this->linkWire($row), 'owner_name' => $row->owner_name,
                'contact' => $row->contact, 'every_seconds' => (int) $row->every_seconds, 'misses' => (int) $row->misses_allowed],
            'decision' => ['type' => 'decision', 'wire' => (string) $row->wire_id, 'decision' => $row->status === 'active' ? 'approved' : 'refused',
                'decided_by_name' => $row->decided_by_name],
            'end' => ['type' => 'end', 'wire' => (string) $row->wire_id],
            default => null,
        };
        if ($message === null) {
            return false;
        }
        $answer = $this->wire->post((string) $row->peer_server_id, NodeCareWire::WATCH_PATH, $message);
        $state = $answer['state'] ?? null;
        if (! in_array($state, self::FINAL_ANSWERS, true)) {
            return false;
        }
        $update = ['owed' => null, 'updated_at' => now()];
        if ($row->owed === 'ask' && $state === 'refused_link') {
            $update['status'] = 'refused';
        }
        DB::table('node_watches')->where('id', $id)->where('owed', $row->owed)->update($update);

        return true;
    }

    // ── What the page shows ──────────────────────────────────────────────────────────────────

    /** The watches of this node: who watches it, and what it watches. Every signed-in person reads it. */
    public function view(bool $operator): array
    {
        $out = ['ready' => $this->ready(), 'watched_by' => [], 'watching' => [], 'links' => [],
            'defaults' => ['every_minutes' => max(1, intdiv($this->every(null), 60)), 'misses' => $this->misses(null)]];
        if (! $out['ready']) {
            return $out;
        }
        $rows = DB::table('node_watches')->orderByDesc('created_at')->limit(self::LIST_LIMIT * 2)->get();
        $names = [];
        $notify = array_values(array_unique(array_filter($rows->pluck('notify_user_id')->all())));
        if ($notify !== []) {
            foreach (DB::table('users')->whereIn('id', $notify)->get(['id', 'name']) as $u) {
                $names[(string) $u->id] = (string) $u->name;
            }
        }
        foreach ($rows as $r) {
            $item = [
                'id' => (string) $r->id, 'node' => $this->peerLabel($r), 'status' => (string) $r->status, 'state' => (string) $r->state,
                'owner' => $r->owner_name, 'every_minutes' => max(1, intdiv((int) $r->every_seconds, 60)), 'misses_allowed' => (int) $r->misses_allowed,
                'misses' => (int) $r->misses, 'last_check_at' => WaitingDeliveries::iso($r->last_check_at), 'last_ok_at' => WaitingDeliveries::iso($r->last_ok_at),
                'down_since' => WaitingDeliveries::iso($r->down_since), 'quiet_until' => WaitingDeliveries::iso($r->quiet_until), 'quiet_reason' => $r->quiet_reason,
                'decided_by' => $r->decided_by_name, 'ended_side' => $r->ended_side, 'ended_at' => WaitingDeliveries::iso($r->ended_at),
                'since' => WaitingDeliveries::iso($r->created_at), 'not_told' => $r->owed !== null,
                'can_end' => $operator && in_array($r->status, ['pending', 'active'], true),
            ];
            if ($r->side === 'watched') {
                $item['contact'] = $operator ? $r->contact : null;
                $out['watched_by'][] = $item;
            } else {
                $item['contact'] = $operator ? $r->contact : null;
                $item['told'] = $r->notify_user_id !== null ? ($names[(string) $r->notify_user_id] ?? null) : null;
                $item['can_decide'] = $operator && $r->status === 'pending';
                $out['watching'][] = $item;
            }
        }
        if ($operator) {
            $out['links'] = $this->nodeLinks();
        }

        return $out;
    }

    /**
     * The active links of this node that reach another node, for the operator's choices.
     *
     * @return list<array{id: string, node: string, target: string, storage: bool}>
     */
    public function nodeLinks(): array
    {
        if (! $this->ready()) {
            return [];
        }

        return DB::table('peer_links')->where('status', 'active')->whereNotNull('peer_server_id')->orderBy('created_at')->limit(self::LIST_LIMIT)->get()
            ->map(fn ($l) => [
                'id' => (string) $l->id, 'node' => (string) ($l->peer_name ?: $l->peer_server_id), 'target' => (string) $l->target_label,
                'storage' => in_array('storage', $this->listOf($l->scopes), true),
            ])->values()->all();
    }

    // ── Small helpers ────────────────────────────────────────────────────────────────────────

    /** The row of a watch on this side, when the sender is the node at the other end. */
    private function mine(string $serverId, string $wire, string $side): ?object
    {
        $row = DB::table('node_watches')->where('wire_id', $wire)->where('side', $side)->first();

        return $row !== null && (string) $row->peer_server_id === $serverId ? $row : null;
    }

    /** True while the link the watch hangs on stands. */
    private function linkStands(object $row): bool
    {
        return $row->link_id !== null && DB::table('peer_links')->where('id', $row->link_id)->where('status', 'active')->exists();
    }

    private function linkWire(object $row): ?string
    {
        return $row->link_id !== null ? (string) DB::table('peer_links')->where('id', $row->link_id)->value('wire_id') : null;
    }

    private function every(?int $seconds): int
    {
        $floor = max(10, (int) config('node_care.watch.every_floor_seconds', 60));
        $value = $seconds !== null && $seconds > 0 ? $seconds : (int) config('node_care.watch.every_seconds', 300);

        return max($floor, min(86400, $value));
    }

    private function misses(?int $misses): int
    {
        $value = $misses !== null && $misses > 0 ? $misses : (int) config('node_care.watch.misses', 3);

        return max(1, min(20, $value));
    }

    private function peerLabel(object $row): string
    {
        return (string) ($row->peer_name ?: $row->peer_server_id);
    }

    private function nameOf(User $by): string
    {
        return mb_substr((string) (($by->display_name ?? null) ?: $by->name), 0, 160);
    }

    private function listOf(mixed $value): array
    {
        $list = is_array($value) ? $value : json_decode((string) $value, true);

        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }
}
