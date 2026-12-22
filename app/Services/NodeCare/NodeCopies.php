<?php

namespace App\Services\NodeCare;

use App\Models\User;
use App\Services\Backup\BackupSeal;
use App\Services\Backup\BackupStore;
use App\Services\Links\JoinLinks;
use App\Services\Mesh\WaitingDeliveries;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane node-watch-copies (W-0668) - sealed copies of this node's backup on a linked node the owner
 * chose: the side of the node that sends them.
 *
 * The owner names a linked node as a copy home. The link must be approved and allow storage
 * (JoinLinks::allows). On the schedule of the home, the newest backup of each kind the owner sends
 * (the rows of people, the chat databases, the files) goes there. Each backup is one copy, sent as
 * one stream cut into sealed chunks (NodeCopyPack). Each chunk carries its checksum. The
 * copy home answers with the checksum it stored, and only then the chunk counts as sent. A stopped
 * run continues with the first chunk not yet confirmed. At the end the copy home computes the
 * checksum of the whole copy from what it holds; the copy is "confirmed" when it equals ours.
 *
 * The key stays here: the backup key of this node (BACKUP_SEAL_KEY, else APP_KEY). The copy home
 * never has it. Methods that change something return null when they succeed, or one plain sentence.
 */
class NodeCopies
{
    /** How many rows each list on the page holds. */
    private const LIST_LIMIT = 100;

    /** True once the columns for the kinds are seen. Only a true answer is kept. */
    private bool $kindsSeen = false;

    public function __construct(
        private readonly NodeCareWire $wire,
        private readonly NodeCopyPack $pack,
        private readonly BackupStore $box,
        private readonly JoinLinks $links,
    ) {}

    /** True when this node holds the tables. A box before its database update has none. */
    public function ready(): bool
    {
        return Schema::hasTable('node_copy_homes') && Schema::hasTable('node_copies') && Schema::hasTable('node_copy_chunks') && $this->links->ready();
    }

    /** True when this node can name the kind of a copy. Before its database update only people backups are sent. */
    public function byKind(): bool
    {
        return $this->kindsSeen = $this->kindsSeen || (Schema::hasColumn('node_copies', 'kind') && Schema::hasColumn('node_copy_homes', 'kinds'));
    }

    /**
     * The kinds of backup one home gets. With no choice stored, every kind.
     *
     * @return list<string>
     */
    public function kindsOf(object $home): array
    {
        if (! $this->byKind()) {
            return ['people'];
        }
        $chosen = array_values(array_intersect(BackupStore::KINDS, $this->listOf($home->kinds ?? null)));

        return $chosen === [] ? BackupStore::KINDS : $chosen;
    }

    // ── Choosing a copy home ─────────────────────────────────────────────────────────────────

    /**
     * The owner names the node at the other end of one link as a copy home. $kinds names the kinds of
     * backup to send there; null keeps the choice of the home, or sends every kind to a new one.
     *
     * @param  list<string>|null  $kinds
     */
    public function choose(User $by, string $linkId, ?int $everyHours, ?array $kinds = null): ?string
    {
        if (! $this->ready()) {
            return __('Copies are not ready on this box yet.');
        }
        $link = Str::isUuid($linkId) ? DB::table('peer_links')->where('id', $linkId)->where('status', 'active')->whereNotNull('peer_server_id')->first() : null;
        if ($link === null || ! $this->links->allows((string) $link->id, 'storage')) {
            return __('That box has not agreed to keep copies for this box. Ask it for storage on the Sharing page first.');
        }
        $every = max(1, min(24 * 30, $everyHours ?? (int) config('node_care.copies.every_hours', 24)));
        $extra = [];
        if ($kinds !== null) {
            $kinds = array_values(array_intersect(BackupStore::KINDS, $kinds));
            if ($kinds === []) {
                return __('Choose at least one kind of backup to send.');
            }
            $extra = $this->byKind() ? ['kinds' => json_encode($kinds)] : [];
        }
        $home = DB::table('node_copy_homes')->where('link_id', $link->id)->first();
        if ($home !== null) {
            DB::table('node_copy_homes')->where('id', $home->id)->update(['status' => 'active', 'every_hours' => $every, 'next_run_at' => now(), 'updated_at' => now()] + $extra);

            return null;
        }
        DB::table('node_copy_homes')->insert([
            'id' => (string) Str::uuid(), 'link_id' => (string) $link->id, 'peer_server_id' => (string) $link->peer_server_id,
            'peer_name' => $link->peer_name, 'every_hours' => $every, 'status' => 'active', 'created_by' => (string) $by->id,
            'next_run_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ] + $extra);

        return null;
    }

    /** The owner stops sending copies to a home. The copies there stay until the owner removes them. */
    public function stop(string $homeId): ?string
    {
        $changed = $this->ready() && Str::isUuid($homeId)
            ? DB::table('node_copy_homes')->where('id', $homeId)->where('status', 'active')->update(['status' => 'stopped', 'updated_at' => now()])
            : 0;

        return $changed === 1 ? null : __('This copy home was not found, or it is already stopped.');
    }

    // ── The schedule ─────────────────────────────────────────────────────────────────────────

    /**
     * One run: starts a copy for each home that is due, then sends the copies that are not finished,
     * within a time budget. The next run continues.
     *
     * @return array{started: int, sent_chunks: int, confirmed: int, problems: list<string>}
     */
    public function runDue(?float $maxSeconds = null): array
    {
        $out = ['started' => 0, 'sent_chunks' => 0, 'confirmed' => 0, 'problems' => []];
        if (! $this->ready()) {
            return $out;
        }
        $budget = $maxSeconds ?? (float) max(5, (int) config('node_care.copies.run_seconds', 240));
        $started = microtime(true);
        $homes = DB::table('node_copy_homes')->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('next_run_at')->orWhere('next_run_at', '<=', now()))->orderBy('next_run_at')->limit(self::LIST_LIMIT)->get();
        foreach ($homes as $home) {
            foreach ($this->kindsOf($home) as $kind) {
                $why = $this->start($home, $kind);
                if ($why === null) {
                    $out['started']++;
                } elseif ($why !== '') {
                    $out['problems'][] = $why;
                }
            }
            DB::table('node_copy_homes')->where('id', $home->id)->update(['next_run_at' => now()->addHours((int) $home->every_hours), 'updated_at' => now()]);
        }
        // The smallest copy goes first, so a large file backup does not hold up the rows of people.
        foreach (DB::table('node_copies')->where('status', 'sending')->orderBy('plain_bytes')->orderBy('created_at')->limit(self::LIST_LIMIT)->pluck('id') as $id) {
            $left = $budget - (microtime(true) - $started);
            if ($left <= 0) {
                break;
            }
            $sent = $this->send((string) $id, $left);
            $out['sent_chunks'] += $sent['sent'];
            $out['confirmed'] += (int) $sent['confirmed'];
            if ($sent['error'] !== null) {
                $out['problems'][] = $sent['error'];
            }
        }

        return $out;
    }

    /**
     * Starts one copy of the newest backup of one kind for a home. Gives null when a copy started, an
     * empty text when there was nothing new to send, or one plain sentence.
     */
    public function start(object $home, string $kind = 'people'): ?string
    {
        $mine = fn () => DB::table('node_copies')->where('home_id', $home->id)->when($this->byKind(), fn ($q) => $q->where('kind', $kind));
        if ($mine()->where('status', 'sending')->exists()) {
            return '';
        }
        if (! $this->links->allows((string) $home->link_id, 'storage')) {
            return __('The link to :node no longer allows storage. No copy was sent.', ['node' => $home->peer_name ?? $home->peer_server_id]);
        }
        $dir = $this->box->newest($kind);
        if ($dir === null) {
            // A box with no chat server has no chat backup. Only the backup of people is always due.
            return $kind === 'people' ? __('This box has no backup yet. The hourly backup makes one.') : '';
        }
        $last = $mine()->where('status', 'confirmed')->orderByDesc('created_at')->first();
        if ($last !== null && $last->source_dir === $dir) {
            return '';
        }
        $layout = $this->pack->layout($dir);
        if ($layout === null) {
            return __('The newest backup is not complete. The next run tries again.');
        }
        $chunkBytes = $this->pack->chunkBytes();
        $manifest = $this->box->manifest($dir) ?? [];
        $id = (string) Str::uuid();
        DB::table('node_copies')->insert([
            'id' => $id, 'wire_id' => (string) Str::uuid(), 'home_id' => (string) $home->id, 'source_dir' => mb_substr($dir, 0, 500),
            'source_made_at' => isset($manifest['made_at']) ? Carbon::parse((string) $manifest['made_at']) : now(),
            'tables' => json_encode($this->itemsOf($kind, $manifest)),
            'chunk_bytes' => $chunkBytes, 'chunks' => (int) max(1, ceil($layout['total'] / $chunkBytes)), 'plain_bytes' => $layout['total'],
            'status' => 'sending', 'created_at' => now(), 'updated_at' => now(),
        ] + ($this->byKind() ? ['kind' => $kind] : []));
        DB::table('node_copy_homes')->where('id', $home->id)->update(['last_started_at' => now(), 'updated_at' => now()]);

        return null;
    }

    /**
     * Sends the chunks of one copy that the copy home has not confirmed, then the whole checksum.
     *
     * @return array{sent: int, confirmed: bool, error: ?string}
     */
    public function send(string $copyId, float $maxSeconds = 0.0, int $maxChunks = 0): array
    {
        $out = ['sent' => 0, 'confirmed' => false, 'error' => null];
        $copy = DB::table('node_copies')->where('id', $copyId)->first();
        if ($copy === null || $copy->status !== 'sending') {
            return $out;
        }
        $home = DB::table('node_copy_homes')->where('id', $copy->home_id)->first();
        if ($home === null || ! $this->links->allows((string) $home->link_id, 'storage')) {
            return ['error' => $this->fail($copy, __('The link to the copy home no longer allows storage.'))] + $out;
        }
        $backupKey = BackupSeal::configuredKey();
        if ($backupKey === null) {
            return ['error' => __('Set APP_KEY or BACKUP_SEAL_KEY first. The copy is sealed with it.')] + $out;
        }
        $layout = $this->pack->layout((string) $copy->source_dir);
        if ($layout === null || $layout['total'] !== (int) $copy->plain_bytes) {
            return ['error' => $this->fail($copy, __('The backup of this copy changed or is gone. The next run sends a new copy.'))] + $out;
        }
        $server = (string) $home->peer_server_id;
        $linkWire = (string) DB::table('peer_links')->where('id', $home->link_id)->value('wire_id');
        $wireId = (string) $copy->wire_id;
        $chunks = (int) $copy->chunks;
        $chunkBytes = (int) $copy->chunk_bytes;

        // The copy home learns the size first. A message that arrives twice changes nothing there.
        $begin = $this->wire->post($server, NodeCareWire::COPY_PATH, [
            'type' => 'begin', 'copy' => $wireId, 'link' => $linkWire, 'chunks' => $chunks,
            'series' => (string) ($copy->kind ?? 'people'),
            'bytes' => (int) $copy->plain_bytes + 32 * $chunks, 'made_at' => WaitingDeliveries::iso($copy->source_made_at),
        ]);
        $this->noteRemoved($begin, $server);
        if (($begin['state'] ?? null) === 'full') {
            return ['error' => $this->fail($copy, __('The copy home has no room for this copy. Its operator sets the space.'))] + $out;
        }
        if (($begin['state'] ?? null) === 'refused') {
            return ['error' => $this->fail($copy, __('The copy home refused this copy. Its link does not allow storage there.'))] + $out;
        }
        if (($begin['state'] ?? null) !== 'ready') {
            return ['error' => __('The copy home did not answer. The next run continues.')] + $out;
        }

        $key = NodeCopyPack::copyKey($backupKey, $wireId);
        $started = microtime(true);
        $index = (int) $copy->acked;
        while ($index < $chunks) {
            if (($maxChunks > 0 && $out['sent'] >= $maxChunks) || ($maxSeconds > 0 && microtime(true) - $started > $maxSeconds)) {
                return $out;
            }
            $offset = $index * $chunkBytes;
            try {
                $plain = $this->pack->read($layout, (string) $copy->source_dir, $offset, (int) min($chunkBytes, $layout['total'] - $offset));
                $sealed = NodeCopyPack::seal($key, $wireId, $index, $index === $chunks - 1, $plain);
            } catch (\RuntimeException) {
                // A file of the backup changed or went away during the copy. The next run sends a new copy.
                return ['error' => $this->fail($copy, __('The backup of this copy changed or is gone. The next run sends a new copy.'))] + $out;
            }
            $sha = hash('sha256', $sealed);
            $answer = $this->wire->post($server, NodeCareWire::COPY_PATH, [
                'type' => 'chunk', 'copy' => $wireId, 'idx' => $index, 'sha256' => $sha, 'data' => base64_encode($sealed),
            ]);
            if (($answer['state'] ?? null) === 'full') {
                return ['error' => $this->fail($copy, __('The copy home has no room for this copy. Its operator sets the space.'))] + $out;
            }
            if (($answer['state'] ?? null) !== 'held' || ! hash_equals($sha, (string) ($answer['sha256'] ?? ''))) {
                return ['error' => __('The copy home did not confirm a chunk. The next run continues.')] + $out;
            }
            DB::table('node_copy_chunks')->where('copy_id', $copy->id)->where('idx', $index)->delete();
            DB::table('node_copy_chunks')->insert(['copy_id' => (string) $copy->id, 'idx' => $index, 'sha256' => $sha, 'bytes' => strlen($sealed), 'created_at' => now()]);
            $index++;
            $out['sent']++;
            DB::table('node_copies')->where('id', $copy->id)->update([
                'acked' => $index, 'sealed_bytes' => (int) DB::table('node_copy_chunks')->where('copy_id', $copy->id)->sum('bytes'), 'updated_at' => now(),
            ]);
        }

        $whole = NodeCopyPack::whole(DB::table('node_copy_chunks')->where('copy_id', $copy->id)->orderBy('idx')->pluck('sha256')->all());
        $finish = $this->wire->post($server, NodeCareWire::COPY_PATH, ['type' => 'finish', 'copy' => $wireId, 'chunks' => $chunks, 'whole' => $whole]);
        $this->noteRemoved($finish, $server);
        if (($finish['state'] ?? null) === 'confirmed' && hash_equals($whole, (string) ($finish['whole'] ?? ''))) {
            DB::table('node_copies')->where('id', $copy->id)->update(['status' => 'confirmed', 'whole_sha' => $whole, 'confirmed_at' => now(), 'error' => null, 'updated_at' => now()]);
            $out['confirmed'] = true;

            return $out;
        }
        if (($finish['state'] ?? null) === 'missing') {
            // The copy home lost chunks. They are sent again from the first one it lacks.
            $first = max(0, min($chunks, (int) ($finish['first_missing'] ?? 0)));
            DB::table('node_copy_chunks')->where('copy_id', $copy->id)->where('idx', '>=', $first)->delete();
            DB::table('node_copies')->where('id', $copy->id)->update(['acked' => $first, 'updated_at' => now()]);
        }

        return ['error' => __('The copy home did not confirm the whole copy yet. The next run tries again.')] + $out;
    }

    /** The owner removes one copy. The copy home deletes it. */
    public function remove(string $copyId): ?string
    {
        $copy = $this->ready() && Str::isUuid($copyId) ? DB::table('node_copies')->where('id', $copyId)->first() : null;
        if ($copy === null || $copy->status === 'removed') {
            return __('This copy was not found.');
        }
        $home = DB::table('node_copy_homes')->where('id', $copy->home_id)->first();
        $answer = $home !== null ? $this->wire->post((string) $home->peer_server_id, NodeCareWire::COPY_PATH, ['type' => 'drop', 'copy' => (string) $copy->wire_id]) : null;
        if (! in_array($answer['state'] ?? null, ['dropped', 'not_found'], true)) {
            return __('The copy home did not answer. Try again later.');
        }
        DB::table('node_copies')->where('id', $copy->id)->update(['status' => 'removed', 'removed_at' => now(), 'updated_at' => now()]);

        return null;
    }

    /** The sealed bytes of one chunk, read back from the copy home and checked against our checksum. */
    public function fetchChunk(object $copy, int $index): ?string
    {
        $home = DB::table('node_copy_homes')->where('id', $copy->home_id)->first();
        $want = DB::table('node_copy_chunks')->where('copy_id', $copy->id)->where('idx', $index)->value('sha256');
        if ($home === null || $want === null) {
            return null;
        }
        $answer = $this->wire->post((string) $home->peer_server_id, NodeCareWire::COPY_PATH, ['type' => 'fetch', 'copy' => (string) $copy->wire_id, 'idx' => $index]);
        $data = ($answer['state'] ?? null) === 'chunk' ? base64_decode((string) ($answer['data'] ?? ''), true) : false;
        if (! is_string($data) || ! hash_equals((string) $want, hash('sha256', $data))) {
            return null;
        }

        return $data;
    }

    public function copy(string $copyId): ?object
    {
        return $this->ready() && Str::isUuid($copyId) ? DB::table('node_copies')->where('id', $copyId)->first() : null;
    }

    // ── What the page shows ──────────────────────────────────────────────────────────────────

    /** The copy homes of this node and each copy with its date, size and whether the home confirmed it. */
    public function view(): array
    {
        $out = ['ready' => $this->ready(), 'homes' => [], 'key_set' => trim((string) config('backup.seal_key')) !== '',
            'kinds' => $this->byKindOrPeople(),
            'defaults' => ['every_hours' => (int) config('node_care.copies.every_hours', 24)]];
        if (! $out['ready']) {
            return $out;
        }
        $homes = DB::table('node_copy_homes')->orderByDesc('created_at')->limit(self::LIST_LIMIT)->get();
        foreach ($homes as $h) {
            $copies = DB::table('node_copies')->where('home_id', $h->id)->where('status', '!=', 'removed')->orderByDesc('created_at')->limit(20)->get();
            $out['homes'][] = [
                'id' => (string) $h->id, 'node' => (string) ($h->peer_name ?: $h->peer_server_id), 'status' => (string) $h->status,
                'every_hours' => (int) $h->every_hours, 'next_run_at' => WaitingDeliveries::iso($h->next_run_at),
                'kinds' => $this->kindsOf($h),
                'link_stands' => $this->links->allows((string) $h->link_id, 'storage'),
                'copies' => $copies->map(fn ($c) => [
                    'id' => (string) $c->id, 'kind' => (string) ($c->kind ?? 'people'), 'made_at' => WaitingDeliveries::iso($c->source_made_at), 'sent_at' => WaitingDeliveries::iso($c->created_at),
                    'bytes' => (int) $c->sealed_bytes, 'chunks' => (int) $c->chunks, 'acked' => (int) $c->acked, 'status' => (string) $c->status,
                    'confirmed' => $c->status === 'confirmed', 'confirmed_at' => WaitingDeliveries::iso($c->confirmed_at), 'error' => $c->error,
                    'tables' => $this->listOf($c->tables),
                ])->values()->all(),
            ];
        }

        return $out;
    }

    /** @return list<string> the kinds the page offers */
    private function byKindOrPeople(): array
    {
        return Schema::hasTable('node_copies') && $this->byKind() ? BackupStore::KINDS : ['people'];
    }

    /**
     * The names a drill can choose from: the tables of a people backup, the dumped files of a chat
     * backup, and nothing for the files, which are chosen by their path.
     *
     * @return list<string>
     */
    private function itemsOf(string $kind, array $manifest): array
    {
        return match ($kind) {
            'people' => array_keys((array) ($manifest['tables'] ?? [])),
            'matrix' => array_slice(array_map('strval', array_keys((array) ($manifest['files'] ?? []))), 0, 2000),
            default => [],
        };
    }

    // ── Small helpers ────────────────────────────────────────────────────────────────────────

    /**
     * Marks the copies the copy home removed to make room or to keep its set number. Only copies
     * held on that node are marked: a copy home cannot mark a copy that another node holds.
     */
    private function noteRemoved(?array $answer, string $serverId): void
    {
        $removed = array_values(array_filter((array) ($answer['removed'] ?? []), fn ($w) => is_string($w) && Str::isUuid($w)));
        if ($removed !== []) {
            $homes = DB::table('node_copy_homes')->where('peer_server_id', $serverId)->limit(self::LIST_LIMIT)->pluck('id')->all();
            DB::table('node_copies')->whereIn('home_id', $homes)->whereIn('wire_id', array_slice($removed, 0, 200))->where('status', '!=', 'removed')
                ->update(['status' => 'removed', 'removed_at' => now(), 'updated_at' => now()]);
        }
    }

    private function fail(object $copy, string $why): string
    {
        DB::table('node_copies')->where('id', $copy->id)->update(['status' => 'failed', 'error' => mb_substr($why, 0, 300), 'updated_at' => now()]);

        return $why;
    }

    private function listOf(mixed $value): array
    {
        $list = is_array($value) ? $value : json_decode((string) $value, true);

        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }
}
