<?php

namespace App\Services\Replication;

use App\Models\User;
use App\Services\Backup\BackupStore;
use App\Services\Links\JoinLinks;
use App\Support\LockedArea;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Reading a sealed copy back into the tables (W-0505, lane copies-restore).
 *
 * A restore has two steps. The preview asks the holder for every part, checks each part against
 * the hash this box recorded (or the sealed list of parts, on a new box), opens it with the key,
 * and compares each row with the row of the same id here. It writes nothing to the tables. It
 * records what would be added, what is the same, and what differs.
 *
 * The confirmation reads the parts again. If the list of parts is not the one the preview read,
 * nothing is written. Every part is checked and opened before the first row is written. A row
 * that is not here is added. A row that differs is handled as the owner chose: keep mine, take
 * the copy, or keep both (the copy is added as a new row). A row is never overwritten without
 * that choice. Rows that do not belong to the owner of the copy are skipped.
 *
 * Every restore, every refusal and every key file is recorded with the person and the time.
 *
 * The key file: the person takes it on the box that made the copy and keeps it with a phrase.
 * On a new box the person brings the file and chooses the link to the box that holds the copy.
 * The new box shows the holder the takeover secret, keeps the key wrapped by its own key, and
 * can then restore the copy.
 */
class CopyRestore
{
    public const CHOICES = ['mine', 'copy', 'both'];

    /** Rows that differ shown in one preview. */
    private const SHOW_ROWS = 200;

    /** Ids in one lookup. */
    private const ID_BATCH = 400;

    /** Restores shown in the list. */
    private const LIST_LIMIT = 50;

    /** The largest key file this box reads. */
    public const MAX_KEY_FILE = 65536;

    private const CHANGED = 'A part of this copy was changed on the other box. Nothing was restored.';

    private const MISSING = 'The other box did not give back every part of this copy. Nothing was restored.';

    /** @var array<string, array<string, true>> the columns of each table, read once */
    private array $columns = [];

    /** True while a preview must give no title: the person keeps a locked area (W-0607). */
    private bool $hideLabels = false;

    public function __construct(
        private readonly ReplicationOwner $owner,
        private readonly ReplicationStores $stores,
        private readonly CopySeal $seal,
        private readonly CopyIndex $index,
        private readonly CopyKeyFile $keyFile,
        private readonly JoinLinks $links,
        private readonly BackupStore $files,
    ) {}

    public function ready(): bool
    {
        return $this->owner->ready() && $this->index->ready() && Schema::hasTable('replication_restores') && Schema::hasColumn('replication_copies', 'origin');
    }

    // ── Preview ──────────────────────────────────────────────────────────────────────────────

    /**
     * Reads the copy back and compares it with the tables. Writes nothing to the tables.
     *
     * @return array{error: ?string, restore: ?array<string, mixed>}
     */
    public function preview(User $by, string $copyId): array
    {
        if (! $this->ready()) {
            return ['error' => __('Restores are not ready on this box yet.'), 'restore' => null];
        }
        $copy = $this->owner->copy($copyId);
        if ($copy === null || ! $this->owner->mayManage($by, $copy)) {
            return ['error' => __('This copy was not found.'), 'restore' => null];
        }
        [$key, $plan, $error] = $this->prepare($copy);
        if ($error !== null) {
            return $this->refuse($by, $copy, $error);
        }

        // A person with a locked area gets no titles in a preview. The preview does not know
        // whether the area is open in this session, so it names the rows by id.
        $this->hideLabels = LockedArea::ready() && DB::table('locked_areas')->where('user_id', (string) $by->id)->exists();
        $state = $this->newState();
        $error = $this->readParts($copy, $key, $plan['parts'], fn (array $p) => $this->fetchPart($copy, $p[0]), function (array $p, array $rows) use ($plan, $copy, &$state) {
            foreach ($this->examine($plan, $copy, $p[1], $rows, $state['parents']) as $entry) {
                $this->count($state, $entry);
            }
        });
        if ($error !== null) {
            return $this->refuse($by, $copy, $error);
        }

        $id = (string) Str::uuid();
        DB::table('replication_restores')->insert($this->base($by, $copy, 'restore') + [
            'id' => $id, 'status' => 'previewed', 'manifest_sha' => $plan['sha'],
            'summary' => json_encode(['tables' => $state['tables'], 'rows' => $state['rows'], 'files_left_out' => $plan['left_out'], 'more_rows' => $state['more']], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            'added' => $state['add'], 'same' => $state['same'], 'differ' => $state['differ'], 'skipped' => $state['foreign'],
        ]);

        return ['error' => null, 'restore' => $this->present(DB::table('replication_restores')->where('id', $id)->first(), true)];
    }

    // ── Confirmation ─────────────────────────────────────────────────────────────────────────

    /**
     * Writes the copy into the tables as the preview showed it, with the owner's choice for
     * rows that differ. $choices may name a different choice for single rows by "table:id".
     *
     * @param  array<string, string>  $choices
     * @return array{error: ?string, restore: ?array<string, mixed>}
     */
    public function confirm(User $by, string $restoreId, string $choice, array $choices = []): array
    {
        if (! $this->ready()) {
            return ['error' => __('Restores are not ready on this box yet.'), 'restore' => null];
        }
        if (! in_array($choice, self::CHOICES, true)) {
            return ['error' => __('Choose keep mine, take the copy, or keep both.'), 'restore' => null];
        }
        $choices = array_filter($choices, fn ($v, $k) => is_string($k) && in_array($v, self::CHOICES, true), ARRAY_FILTER_USE_BOTH);
        $row = Str::isUuid($restoreId)
            ? DB::table('replication_restores')->where('id', $restoreId)->where('kind', 'restore')->where('user_id', (string) $by->id)->first()
            : null;
        if ($row === null) {
            return ['error' => __('This restore was not found.'), 'restore' => null];
        }
        $copy = $this->owner->copy((string) $row->copy_id);
        if ($copy === null || ! $this->owner->mayManage($by, $copy)) {
            return ['error' => __('This copy was not found.'), 'restore' => null];
        }
        // One confirmation runs. A second click finds the restore taken.
        $taken = DB::table('replication_restores')->where('id', $restoreId)->where('status', 'previewed')->update(['status' => 'running', 'choice' => $choice, 'updated_at' => now()]);
        if ($taken !== 1) {
            return ['error' => __('This restore was already done. Make a new preview.'), 'restore' => null];
        }

        [$key, $plan, $error] = $this->prepare($copy);
        if ($error === null && ! hash_equals((string) $row->manifest_sha, $plan['sha'])) {
            $error = __('The copy changed since the preview. Look at the new preview first. Nothing was restored.');
        }
        if ($error !== null) {
            return $this->finishRefused($restoreId, $error);
        }

        // Every part is read, checked and opened before the first row is written. The sealed bytes
        // wait in a folder of this restore. They stay sealed there and the folder is removed after.
        $dir = rtrim((string) config('replication.root'), '/').'/restore/'.$restoreId;
        $state = $this->newState();
        try {
            $this->files->ensure($dir);
            $error = $this->readParts($copy, $key, $plan['parts'], fn (array $p) => $this->fetchPart($copy, $p[0]), function (array $p, array $rows, string $sealed) use ($dir) {
                if (file_put_contents($dir.'/'.$p[0].'.bin', $sealed) !== strlen($sealed)) {
                    throw new \RuntimeException(__('A part could not be kept for the restore.'));
                }
            });
            if ($error !== null) {
                return $this->finishRefused($restoreId, $error);
            }
            $error = $this->readParts($copy, $key, $plan['parts'], function (array $p) use ($dir) {
                $data = @file_get_contents($dir.'/'.$p[0].'.bin');

                return is_string($data) ? $data : null;
            }, function (array $p, array $rows) use ($plan, $copy, $choice, $choices, &$state) {
                $entries = $this->examine($plan, $copy, $p[1], $rows, $state['parents']);
                DB::transaction(function () use ($entries, $choice, $choices, &$state) {
                    foreach ($entries as $entry) {
                        $this->apply($entry, $choice, $choices, $state);
                    }
                });
            });
        } catch (\Throwable) {
            $error = __('The restore stopped early. Rows written before the stop are kept and listed.');
        } finally {
            $this->files->remove($dir);
        }

        DB::table('replication_restores')->where('id', $restoreId)->update([
            'status' => $error === null ? 'done' : 'refused', 'reason' => $error,
            'added' => $state['add'], 'same' => $state['same'], 'differ' => $state['differ'], 'kept' => $state['kept'],
            'replaced' => $state['replaced'], 'both' => $state['both'], 'skipped' => $state['foreign'], 'failed' => $state['failed'],
            'confirmed_at' => now(), 'updated_at' => now(),
        ]);

        return ['error' => $error, 'restore' => $this->present(DB::table('replication_restores')->where('id', $restoreId)->first(), false)];
    }

    // ── The list ─────────────────────────────────────────────────────────────────────────────

    /**
     * The restores and key files of this person and of the copies this person manages, newest
     * first, each with who and when.
     *
     * @return list<array<string, mixed>>
     */
    public function history(User $by): array
    {
        if (! $this->ready()) {
            return [];
        }
        $copyIds = array_column($this->owner->view($by)['copies'] ?? [], 'id');
        $rows = DB::table('replication_restores')->where(function ($q) use ($by, $copyIds) {
            $q->where('user_id', (string) $by->id);
            if ($copyIds !== []) {
                $q->orWhereIn('copy_id', $copyIds);
            }
        })->orderByDesc('created_at')->limit(self::LIST_LIMIT)->get();
        // The names of the people in the list, read by id. The list holds at most LIST_LIMIT people.
        $ids = $rows->pluck('user_id')->map(fn ($v) => (string) $v)->unique()->values()->all();
        $names = $ids === [] ? [] : DB::table('users')->whereIn('id', $ids)->pluck('name', 'id')->all();

        return $rows->map(fn ($r) => $this->present($r, false) + ['who' => $names[(string) $r->user_id] ?? null])->values()->all();
    }

    // ── The key file ─────────────────────────────────────────────────────────────────────────

    /**
     * Makes the key file of a copy of the person's own data. The file is given once. This box
     * keeps neither the file nor the phrase.
     *
     * @return array{error: ?string, file: ?array<string, mixed>, name: ?string}
     */
    public function exportKey(User $by, string $copyId, string $phrase): array
    {
        $none = ['file' => null, 'name' => null];
        if (! $this->ready()) {
            return ['error' => __('Restores are not ready on this box yet.')] + $none;
        }
        $copy = $this->owner->copy($copyId);
        if ($copy === null || ! $this->owner->mayManage($by, $copy)) {
            return ['error' => __('This copy was not found.')] + $none;
        }
        if ($copy->owner_type !== 'person') {
            return ['error' => __('A key file is made for copies of your own data. A household copy is restored on this box.')] + $none;
        }
        if ($copy->status !== 'active') {
            return ['error' => __('This copy is stopped. Start it again first.')] + $none;
        }
        if (mb_strlen($phrase) < CopyKeyFile::MIN_PHRASE) {
            return ['error' => trans_choice('{1} Choose a phrase of at least :min_phrase character.|[2,*] Choose a phrase of at least :min_phrase characters.', CopyKeyFile::MIN_PHRASE, ['min_phrase' => CopyKeyFile::MIN_PHRASE])] + $none;
        }
        $key = $this->seal->key((string) $copy->id);
        if ($key === null) {
            return ['error' => __('This box cannot open the key of this copy.')] + $none;
        }
        $file = $this->keyFile->make(
            ['what' => __('The key of a sealed copy. Keep this file and its phrase safe. Anyone with both can open the copy.'),
                'store' => (string) $copy->store, 'holder' => (string) $copy->holder_server_id, 'holder_name' => $copy->holder_name, 'made_at' => now()->toIso8601String()],
            ['key' => base64_encode($key), 'copy' => (string) $copy->id, 'owner_id' => (string) $copy->owner_id, 'store' => (string) $copy->store],
            $phrase, (string) $copy->id, (int) $copy->key_version,
        );
        DB::table('replication_copies')->where('id', $copy->id)->update(['key_exported_at' => now(), 'updated_at' => now()]);
        // The holder gets the list of parts and the takeover check now, so the file works at once.
        $listed = $this->index->send($this->owner->copy((string) $copy->id), true);
        DB::table('replication_restores')->insert($this->base($by, $copy, 'key_export') + [
            'id' => (string) Str::uuid(), 'status' => 'done',
            'reason' => $listed ? null : __('The other box does not have the list of parts yet. Send the copy again.'),
        ]);

        return ['error' => null, 'file' => $file, 'name' => 'copy-key-'.$copy->store.'-'.now()->format('Y-m-d').'.json'];
    }

    /**
     * Brings a copy to this box with its key file. The person chooses the link to the box that
     * holds the copy. That box must agree that the key fits before the copy is added here.
     */
    public function importKey(User $by, string $text, string $phrase, string $linkId): ?string
    {
        if (! $this->ready()) {
            return __('Restores are not ready on this box yet.');
        }
        $file = strlen($text) <= self::MAX_KEY_FILE ? json_decode($text, true) : null;
        if (! is_array($file) || ($file['format'] ?? null) !== CopyKeyFile::FORMAT) {
            return __('This is not a key file.');
        }
        $secret = $this->keyFile->open($file, $phrase);
        $key = is_array($secret) ? base64_decode((string) ($secret['key'] ?? ''), true) : false;
        $copyId = (string) ($file['copy'] ?? '');
        $store = (string) ($secret['store'] ?? '');
        if (! is_string($key) || strlen($key) !== 32 || ($secret['copy'] ?? null) !== $copyId || ! Str::isUuid($copyId)) {
            return __('The phrase does not open this key file.');
        }
        if (! in_array($store, $this->stores->available('person'), true)) {
            return __('This box does not keep that kind of data.');
        }
        if ($this->owner->copy($copyId) !== null) {
            return __('This copy is already on this box.');
        }
        $link = Str::isUuid($linkId)
            ? DB::table('peer_links')->where('id', $linkId)->where('direction', 'outgoing')->where('requester_user_id', (string) $by->id)->first()
            : null;
        if ($link === null || ! $this->links->allows($linkId, 'storage') || (string) $link->peer_server_id !== (string) ($file['holder'] ?? '')) {
            return __('Choose the box that holds this copy. It must have agreed to hold copies for you.');
        }
        if (DB::table('replication_copies')->where(['owner_type' => 'person', 'owner_id' => (string) $by->id, 'store' => $store, 'link_id' => $linkId])->exists()) {
            return __('You already have a copy of this kind on that box. Stop it first.');
        }

        $answer = $this->index->transport()->send((string) $link->peer_server_id, [
            'type' => 'claim', 'copy' => $copyId, 'link' => (string) $link->wire_id, 'secret' => $this->index->claimSecret($key, $copyId),
        ]);
        if (! is_array($answer)) {
            return __('The other box did not answer. Try again later.');
        }
        if (($answer['state'] ?? null) !== 'claimed') {
            return __('The other box does not know this key. The key file may be older than the last stop of the copy.');
        }

        DB::transaction(function () use ($by, $copyId, $store, $link, $linkId, $file, $key) {
            DB::table('replication_copies')->insert([
                'id' => $copyId, 'owner_type' => 'person', 'owner_id' => (string) $by->id, 'created_by_user_id' => (string) $by->id,
                'store' => $store, 'link_id' => $linkId, 'link_wire_id' => (string) $link->wire_id,
                'holder_server_id' => (string) $link->peer_server_id, 'holder_name' => $link->peer_name,
                'status' => 'active', 'key_version' => (int) $file['key_version'], 'origin' => 'imported', 'key_exported_at' => now(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->seal->putKey($copyId, $key);
            DB::table('replication_restores')->insert([
                'id' => (string) Str::uuid(), 'kind' => 'key_import', 'copy_id' => $copyId, 'owner_type' => 'person', 'owner_id' => (string) $by->id,
                'store' => $store, 'user_id' => (string) $by->id, 'status' => 'done', 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        return null;
    }

    // ── Reading the parts ────────────────────────────────────────────────────────────────────

    /**
     * The key and the list of parts to read. On the box that made the copy the list is the
     * record of the parts here. On a box the copy was brought to, the list is the sealed list
     * the holder keeps.
     *
     * @return array{0: ?string, 1: ?array<string, mixed>, 2: ?string}
     */
    private function prepare(object $copy): array
    {
        if ($copy->status !== 'active') {
            return [null, null, __('This copy is stopped. A stopped copy cannot be read back.')];
        }
        $key = $this->seal->key((string) $copy->id);
        if ($key === null) {
            return [null, null, __('This box does not have the key of this copy. Bring the key file first.')];
        }
        $tables = $this->stores->restoreTables((string) $copy->store);
        $ownerColumn = $this->stores->ownerColumn((string) $copy->owner_type);
        if ($tables === [] || $ownerColumn === null) {
            return [null, null, __('This box does not keep that kind of data.')];
        }
        if (DB::table('replication_parts')->where('copy_id', $copy->id)->exists()) {
            $parts = $this->index->localManifest((string) $copy->id);
            if ($parts === null) {
                return [null, null, __('Some parts of this copy are bad or not sent yet. Repair the copy first.')];
            }
            $source = (string) $copy->owner_id;
        } else {
            [$list, $error] = $this->index->fetch($copy, $key);
            if ($error !== null) {
                return [null, null, $error];
            }
            if (($list['owner_type'] ?? null) !== $copy->owner_type || ($list['store'] ?? null) !== $copy->store) {
                return [null, null, __('The list of parts does not match this copy. Nothing was restored.')];
            }
            $parts = $list['parts'];
            $source = (string) $list['owner_id'];
        }

        // Tables are written in the order of the store, so a parent row comes before its children.
        $order = [];
        $defs = [];
        foreach ($tables as $i => $def) {
            $order[$def[0]] = $i;
            $defs[$def[0]] = $def;
        }
        $leftOut = 0;
        $walk = [];
        foreach ($parts as $p) {
            if (isset($order[$p[1]])) {
                $walk[] = $p;
            } else {
                $leftOut++;
            }
        }
        if ($walk === []) {
            return [null, null, __('This copy holds no rows to restore yet.')];
        }
        usort($walk, fn ($a, $b) => [$order[$a[1]], $a[2]] <=> [$order[$b[1]], $b[2]]);
        $sha = hash('sha256', implode("\n", array_map(fn ($p) => $p[0].'|'.$p[3], $walk)));

        return [$key, ['parts' => $walk, 'defs' => $defs, 'owner_column' => $ownerColumn, 'source' => $source, 'sha' => $sha, 'left_out' => $leftOut], null];
    }

    /**
     * Reads each part from $sealedOf, checks it against its hash, opens it, and hands its rows to
     * $onPart. Stops at the first part that is missing, changed or unreadable.
     */
    private function readParts(object $copy, string $key, array $parts, callable $sealedOf, callable $onPart): ?string
    {
        foreach ($parts as $p) {
            $sealed = $sealedOf($p);
            if (! is_string($sealed) || $sealed === '') {
                return __(self::MISSING);
            }
            if (! hash_equals($p[3], hash('sha256', $sealed))) {
                return __(self::CHANGED);
            }
            $plain = $this->seal->open($key, (string) $copy->id, $p[0], (int) $p[4], $sealed);
            if ($plain === null) {
                return __(self::CHANGED);
            }
            $rows = [];
            foreach (explode("\n", $plain) as $line) {
                if ($line === '') {
                    continue;
                }
                $row = json_decode($line, true);
                if (! is_array($row)) {
                    return __('A part of this copy could not be read. Nothing was restored.');
                }
                $rows[] = $row;
            }
            $onPart($p, $rows, $sealed);
        }

        return null;
    }

    /** The sealed bytes of one part from the holder, or null. */
    private function fetchPart(object $copy, string $partId): ?string
    {
        $answer = $this->index->transport()->send((string) $copy->holder_server_id, ['type' => 'fetch', 'copy' => (string) $copy->id, 'part' => $partId]);
        $data = is_array($answer) && ($answer['state'] ?? null) === 'part' ? base64_decode((string) ($answer['data'] ?? ''), true) : false;

        return is_string($data) ? $data : null;
    }

    // ── Comparing and writing rows ───────────────────────────────────────────────────────────

    /**
     * Sorts the rows of one part: add (not here), same, differ, or foreign (not the owner's,
     * never written). The owner column is set to the owner of the copy on this box. A row read
     * through a parent must name a parent from the copy or a parent the owner has here.
     *
     * @param  array<string, array<string, true>>  $parents  ids of parent rows seen in the copy, by table
     * @return list<array{kind: string, table: string, id: string, row: array<string, mixed>, local: ?array<string, mixed>}>
     */
    private function examine(array $plan, object $copy, string $table, array $rows, array &$parents): array
    {
        $def = $plan['defs'][$table];
        $ownerColumn = $plan['owner_column'];
        $target = (string) $copy->owner_id;
        $columns = $this->columnsOf($table);
        $child = isset($def[1]);

        $entries = [];
        foreach ($rows as $row) {
            $id = $row['id'] ?? null;
            if (! is_string($id) && ! is_int($id)) {
                $entries[] = ['kind' => 'foreign', 'table' => $table, 'id' => '', 'row' => [], 'local' => null];

                continue;
            }
            $row = array_intersect_key($row, $columns);
            $kind = null;
            if (! $child) {
                if ((string) ($row[$ownerColumn] ?? '') !== $plan['source']) {
                    $kind = 'foreign';
                } else {
                    $row[$ownerColumn] = $target;
                    $parents[$table][(string) $id] = true;
                }
            }
            $entries[] = ['kind' => $kind, 'table' => $table, 'id' => (string) $id, 'row' => $row, 'local' => null];
        }

        // The rows of the same ids here, read by id in batches.
        $open = array_values(array_filter(array_map(fn ($e) => $e['kind'] === null ? $e['id'] : null, $entries), fn ($v) => $v !== null));
        $locals = [];
        foreach (array_chunk($open, self::ID_BATCH) as $chunk) {
            foreach (DB::table($table)->whereIn('id', $chunk)->get() as $local) {
                $locals[(string) $local->id] = (array) $local;
            }
        }

        // For a child table: the parents that are not in the copy must be the owner's rows here.
        $owned = [];
        if ($child) {
            $ask = [];
            foreach ($entries as $e) {
                if ($e['kind'] !== null) {
                    continue;
                }
                foreach ([(string) ($e['row'][$def[2]] ?? ''), (string) ($locals[$e['id']][$def[2]] ?? '')] as $parent) {
                    if ($parent !== '' && ! isset($parents[$def[1]][$parent])) {
                        $ask[$parent] = true;
                    }
                }
            }
            foreach (array_chunk(array_map('strval', array_keys($ask)), self::ID_BATCH) as $chunk) {
                foreach (DB::table($def[1])->whereIn('id', $chunk)->where($ownerColumn, $target)->pluck('id') as $v) {
                    $owned[(string) $v] = true;
                }
            }
        }
        $parentOk = fn (string $parent) => $parent !== '' && (isset($parents[$def[1]][$parent]) || isset($owned[$parent]));

        foreach ($entries as $i => $e) {
            if ($e['kind'] !== null) {
                continue;
            }
            $local = $locals[$e['id']] ?? null;
            if ($child && ! $parentOk((string) ($e['row'][$def[2]] ?? ''))) {
                $entries[$i]['kind'] = 'foreign';
            } elseif ($local === null) {
                $entries[$i]['kind'] = 'add';
            } elseif ($child ? ! $parentOk((string) ($local[$def[2]] ?? '')) : (string) ($local[$ownerColumn] ?? '') !== $target) {
                $entries[$i]['kind'] = 'foreign';
                // A row here of the same id that is not the owner's is never a parent for rows of the copy.
                unset($parents[$table][$e['id']]);
            } else {
                $entries[$i]['kind'] = $this->changedColumns($e['row'], $local) === [] ? 'same' : 'differ';
                $entries[$i]['local'] = $local;
            }
        }

        return $entries;
    }

    /** The columns whose values differ between the row of the copy and the row here. */
    private function changedColumns(array $row, array $local): array
    {
        $out = [];
        foreach ($row as $column => $value) {
            if ($column !== 'id' && array_key_exists($column, $local) && self::norm($value) !== self::norm($local[$column])) {
                $out[] = (string) $column;
            }
        }

        return $out;
    }

    private static function norm(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            is_bool($value) => $value ? '1' : '0',
            is_array($value) => (string) json_encode($value),
            default => (string) $value,
        };
    }

    /** Writes one row as the owner chose. A row that cannot be written is counted, and the rest go on. */
    private function apply(array $entry, string $choice, array $choices, array &$state): void
    {
        $table = $entry['table'];
        switch ($entry['kind']) {
            case 'add':
                $this->write(fn () => DB::table($table)->insert($entry['row'])) ? $state['add']++ : $state['failed']++;
                break;
            case 'same':
                $state['same']++;
                break;
            case 'differ':
                $state['differ']++;
                $chosen = $choices[$table.':'.$entry['id']] ?? $choice;
                if ($chosen === 'mine') {
                    $state['kept']++;
                } elseif ($chosen === 'copy') {
                    $values = $entry['row'];
                    unset($values['id']);
                    $this->write(fn () => DB::table($table)->where('id', $entry['id'])->update($values)) ? $state['replaced']++ : $state['failed']++;
                } else {
                    $values = ['id' => (string) Str::uuid()] + $entry['row'];
                    $this->write(fn () => DB::table($table)->insert($values)) ? $state['both']++ : $state['failed']++;
                }
                break;
            default:
                $state['foreign']++;
        }
    }

    /** Runs one write in its own savepoint, so a refused row does not undo the others. */
    private function write(callable $fn): bool
    {
        try {
            DB::transaction(fn () => $fn());

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array<string, true> */
    private function columnsOf(string $table): array
    {
        return $this->columns[$table] ??= array_fill_keys(Schema::getColumnListing($table), true);
    }

    // ── Records ──────────────────────────────────────────────────────────────────────────────

    private function newState(): array
    {
        return ['tables' => [], 'rows' => [], 'more' => 0, 'parents' => [], 'add' => 0, 'same' => 0, 'differ' => 0, 'foreign' => 0,
            'kept' => 0, 'replaced' => 0, 'both' => 0, 'failed' => 0];
    }

    /** Counts one row of the preview, and keeps a short description of a row that differs. */
    private function count(array &$state, array $entry): void
    {
        $kind = $entry['kind'];
        $state['tables'][$entry['table']] ??= ['add' => 0, 'same' => 0, 'differ' => 0, 'foreign' => 0];
        $state['tables'][$entry['table']][$kind]++;
        $state[$kind]++;
        if ($kind !== 'differ') {
            return;
        }
        if (count($state['rows']) >= self::SHOW_ROWS) {
            $state['more']++;

            return;
        }
        $label = null;
        $hidden = $this->hideLabels
            || ($entry['table'] === 'personal_notes' && LockedArea::isLocked((string) ($entry['local']['user_id'] ?? ''), 'note', $entry['id']));
        foreach ($hidden ? [] : ['title', 'name', 'subject', 'summary'] as $column) {
            if (is_string($entry['local'][$column] ?? null) && $entry['local'][$column] !== '') {
                $label = mb_substr($entry['local'][$column], 0, 80);
                break;
            }
        }
        $state['rows'][] = [
            'key' => $entry['table'].':'.$entry['id'], 'table' => $entry['table'], 'id' => $entry['id'], 'label' => $label,
            'columns' => array_slice($this->changedColumns($entry['row'], (array) $entry['local']), 0, 8),
        ];
    }

    private function base(User $by, object $copy, string $kind): array
    {
        return [
            'kind' => $kind, 'copy_id' => (string) $copy->id, 'owner_type' => (string) $copy->owner_type, 'owner_id' => (string) $copy->owner_id,
            'store' => (string) $copy->store, 'user_id' => (string) $by->id, 'created_at' => now(), 'updated_at' => now(),
        ];
    }

    /** Records a restore that was refused before it read anything, and gives the sentence. */
    private function refuse(User $by, object $copy, string $reason): array
    {
        $id = (string) Str::uuid();
        DB::table('replication_restores')->insert($this->base($by, $copy, 'restore') + ['id' => $id, 'status' => 'refused', 'reason' => $reason]);

        return ['error' => $reason, 'restore' => $this->present(DB::table('replication_restores')->where('id', $id)->first(), false)];
    }

    private function finishRefused(string $restoreId, string $reason): array
    {
        DB::table('replication_restores')->where('id', $restoreId)->update(['status' => 'refused', 'reason' => $reason, 'confirmed_at' => now(), 'updated_at' => now()]);

        return ['error' => $reason, 'restore' => $this->present(DB::table('replication_restores')->where('id', $restoreId)->first(), false)];
    }

    /** One record as the page shows it. The preview carries the rows that differ. */
    private function present(object $r, bool $withRows): array
    {
        $summary = json_decode((string) ($r->summary ?? ''), true);
        $out = [
            'id' => (string) $r->id, 'kind' => $r->kind, 'copy_id' => (string) $r->copy_id, 'store' => $r->store, 'status' => $r->status,
            'choice' => $r->choice, 'reason' => $r->reason, 'when' => $r->created_at, 'confirmed_at' => $r->confirmed_at,
            'counts' => [
                'add' => (int) $r->added, 'same' => (int) $r->same, 'differ' => (int) $r->differ, 'kept' => (int) $r->kept,
                'replaced' => (int) $r->replaced, 'both' => (int) $r->both, 'skipped' => (int) $r->skipped, 'failed' => (int) $r->failed,
            ],
        ];
        if ($withRows && is_array($summary)) {
            $out['tables'] = $summary['tables'] ?? [];
            $out['rows'] = $summary['rows'] ?? [];
            $out['more_rows'] = (int) ($summary['more_rows'] ?? 0);
            $out['files_left_out'] = (int) ($summary['files_left_out'] ?? 0);
        }

        return $out;
    }
}
