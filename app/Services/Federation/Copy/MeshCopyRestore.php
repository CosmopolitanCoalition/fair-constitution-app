<?php

namespace App\Services\Federation\Copy;

use App\Domain\Ballots\BallotBox;
use App\Jobs\Federation\MeshCopyApplyJob;
use App\Models\Election;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Federation\BallotKeyRewrapService;
use App\Services\Federation\Handover\AuthorityHandovers;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Federation\PartitionExportService;
use App\Services\Mesh\MeshSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Work row W-0996: this node opens the rows it keeps for another node into its own tables.
 *
 * TWO CALLERS.
 *   applyFrom  a handover or a return brings a place to this node (HandoverWire::intake). The
 *              rows the other node copied are opened first, so the place arrives with every
 *              record and every ballot.
 *   open       the other node is gone. After the wait of the mesh (MeshSettings) the operator of
 *              this node opens the community from the copy and this node holds the place.
 *
 * HOW A ROW IS OPENED. Tables are opened in the order of the config, parents first. A sealed row
 * is opened with this node's key. Only the copied columns that this node's table has are written.
 * A row this node already holds is replaced only when the copy is newer by the row's own time of
 * change; a row with no such time is kept as it is. With a place given, a row of a place outside
 * it is left in the store. A row with no place column is placed by its parent row (MeshCopyPlace,
 * work row W-1066): the race of a ballot, the legislature of a member, the vote of a cast. A person this node does not know arrives as a record with no
 * sign-in: the name only, no email address and no password. An election key is wrapped under
 * this node's own key by the existing re-wrap, which fails closed.
 *
 * THE ETL PARADIGM. Rows are read in chunks by the store's id. Each chunk is one committed step,
 * and each row inside it has its own savepoint, so one row that cannot be written costs one row.
 * A stop costs one chunk. A row that failed is tried once more after the others, because the row
 * it points to may have arrived later. What still fails keeps its reason in the store.
 *
 * A HANDOVER IN PARTS (work row W-1082). applyPart opens the rows of a handover for a number of
 * seconds and returns. Each chunk is committed, so the next message of the handover continues
 * where this one stopped. Each row this node's tables got or lost is written to
 * handover_intake_undo in the same step as the row. undo reads those rows newest first, in
 * committed chunks, and puts this node's tables and the store back as they were before the
 * handover. The election keys are not taken in a part: HandoverWire takes them with the flip in
 * one last transaction, when every row is open.
 */
class MeshCopyRestore
{
    private const CHUNK = 200;

    /** The mark of a row that names a place outside the place being opened. It stays in the store. */
    private const OUTSIDE = 'outside the place';

    /** Work row W-1092: the record that a person voted in a ballot batch whose key never arrived. It is not opened, so the person can vote again. */
    public const NO_KEY = 'The key of this ballot batch did not arrive. The person can vote again.';

    /** The reason of a row whose parent row is not open on this box. The row stays in the store and is tried again. */
    private const NO_PARENT = 'The record this row belongs to is not open on this box.';

    /** The mark of an election row that is open and waits for its key (a handover in parts). */
    private const WAITS = 'The election key of this row is taken in the last step of the handover.';

    /** Per table: the columns this node's table has. */
    private array $columns = [];

    /** The places of the rows of one run. */
    private MeshCopyPlace $places;

    /** Work row W-1082: the handover whose rows are written to the undo table, or null. */
    private ?string $undoFor = null;

    /** Work row W-1082: the time at which a part stops, or null. */
    private ?float $stopAt = null;

    public function __construct(
        private readonly MeshCopyCapture $capture,
        private readonly MeshCopyStore $store,
        private readonly BallotBox $ballots,
        private readonly InstanceIdentityService $identity,
        private readonly PartitionExportService $partition,
    ) {}

    /**
     * Opens the rows kept for one node, at most $chunks chunks.
     *
     * @return array{applied: int, kept: int, failed: int, left: int, key_failures: int, done: bool}
     */
    public function applyFrom(string $serverId, ?string $rootId, ?int $chunks = null): array
    {
        // done: the run read every table to its end. False when the time of a part ran out.
        $out = ['applied' => 0, 'kept' => 0, 'failed' => 0, 'left' => 0, 'key_failures' => 0, 'done' => true];
        if (! $this->store->ready() || ! Str::isUuid($serverId)) {
            return $out;
        }
        $budget = $chunks ?? max(1, (int) config('cga.mesh_copy.chunks_per_run', 40));
        $inside = $rootId !== null ? array_flip(array_map('strtolower', $this->partition->descendants($rootId))) : null;
        $tables = $this->capture->tables();
        $keys = []; // store row id => [election id, key sealed to this node]
        $this->places = new MeshCopyPlace;

        // A part of a handover reads each row once. The rows that failed and the election rows that
        // wait for their key are read again in the last step of the handover, which is a full run.
        foreach ($this->undoFor !== null ? [false] : [false, true] as $again) {
            foreach ($tables as $table => $conf) {
                $after = 0;
                while ($budget > 0) {
                    // A part opens one chunk at least, so every message of a handover moves forward.
                    if ($this->stopAt !== null && $budget < PHP_INT_MAX && microtime(true) >= $this->stopAt) {
                        $out['done'] = false;
                        break 3;
                    }
                    $rows = DB::table('mesh_copy_rows')->where('source_server_id', $serverId)->whereNull('applied_at')->where('table_name', $table)
                        ->where('id', '>', $after)->when($again, fn ($q) => $q->whereNotNull('error')->whereNotIn('error', [self::OUTSIDE, self::NO_KEY]), fn ($q) => $q->where(fn ($w) => $w->whereNull('error')->orWhere('error', self::NO_KEY)))
                        ->orderBy('id')->limit($this->chunk())->get();
                    if ($rows->isEmpty()) {
                        break;
                    }
                    $budget--;
                    DB::transaction(function () use ($rows, $table, $conf, $inside, $serverId, &$out, &$keys) {
                        foreach ($rows as $row) {
                            try {
                                $result = DB::transaction(function () use ($table, $conf, $row, $inside, $serverId, &$keys) {
                                    return $this->applyRow($table, $conf, $row, $inside, $serverId, $keys);
                                });
                            } catch (\Throwable $e) {
                                DB::table('mesh_copy_rows')->where('id', $row->id)->update(['error' => mb_substr($e->getMessage(), 0, 300)]);

                                continue;
                            }
                            if ($result === 'wait') {
                                // An election row: it is marked after its key is taken. In a part of a
                                // handover it gets a mark, so the next part does not read it again.
                                if ($this->undoFor !== null) {
                                    DB::table('mesh_copy_rows')->where('id', $row->id)->update(['error' => self::WAITS]);
                                }

                                continue;
                            }
                            if ($result === 'no_key') {
                                DB::table('mesh_copy_rows')->where('id', $row->id)->update(['error' => self::NO_KEY]);
                                $out['kept']++;

                                continue;
                            }
                            if ($result === 'outside') {
                                // The row stays in the store for the place it belongs to.
                                DB::table('mesh_copy_rows')->where('id', $row->id)->update(['error' => self::OUTSIDE]);
                                $out['kept']++;

                                continue;
                            }
                            DB::table('mesh_copy_rows')->where('id', $row->id)->update(['applied_at' => now(), 'error' => null]);
                            $out[$result]++;
                        }
                    });
                    $after = (int) $rows->last()->id;
                }
            }
        }

        // The election keys, after the ballots are in: wrapped under this node's key, proven against the ballots.
        // In a part of a handover no key is taken: the ballots may not all be in yet.
        foreach ($this->undoFor !== null ? [] : $keys as $storeId => [$electionId, $raw]) {
            if ($this->takeKey($electionId, $raw, $serverId)) {
                DB::table('mesh_copy_rows')->where('id', $storeId)->update(['applied_at' => now(), 'error' => null]);
                $out['applied']++;
            } else {
                DB::table('mesh_copy_rows')->where('id', $storeId)->update(['error' => __('The election key did not open the ballots of this election.')]);
                $out['key_failures']++;
            }
        }
        $out['failed'] = (int) DB::table('mesh_copy_rows')->where('source_server_id', $serverId)->whereNull('applied_at')->whereNotNull('error')
            ->whereNotIn('error', [self::OUTSIDE, self::NO_KEY])->count();
        $out['left'] = (int) DB::table('mesh_copy_rows')->where('source_server_id', $serverId)->whereNull('applied_at')->whereNull('error')->count();

        return $out;
    }

    /** One row. Returns applied | kept | outside | wait. */
    private function applyRow(string $table, array $conf, object $row, ?array $inside, string $serverId, array &$keys): string
    {
        $pk = (string) $row->row_pk;
        if ($row->op === 'D') {
            return $this->deleteRow($table, $pk, $inside, $row);
        }
        $json = $row->sealed ? $this->identity->openSealed((string) $row->payload) : (string) $row->payload;
        $data = json_decode($json, true);
        if (! is_array($data) || strtolower((string) ($data['id'] ?? '')) !== $pk) {
            throw new \RuntimeException(__('The copied row does not match its id.'));
        }
        if ($inside !== null && $table !== 'users' && $this->outside($table, $data, $inside, (string) $row->source_server_id)) {
            return 'outside';
        }
        if (! empty($conf['held'])) {
            if (($row->batch_id ?? null) !== null && ! app(MeshCopyBatches::class)->hasKey($serverId, (string) $row->batch_id)) {
                return 'no_key';
            }
            if ($this->ballots->meshCopyRestore($table, [$data]) > 0) {
                $this->note($row, $table, $pk, 'I');
            }

            return 'applied';
        }
        $sealedKey = $table === 'elections' && is_string($data['_k_s'] ?? null) ? $data['_k_s'] : null;
        $clean = array_intersect_key(MeshCopy::copied($conf, $data), array_flip($this->columnsOf($table)));
        unset($clean['_k_s']);
        if ($table === 'users') {
            $result = $this->person($clean, $serverId);
            if ($result === 'applied') {
                $this->note($row, $table, $pk, 'I');
            }

            return $result;
        }

        $timed = in_array('updated_at', $this->columnsOf($table), true);
        $known = DB::table($table)->where('id', $pk)->first($this->undoFor !== null ? ['*'] : ($timed ? ['id', 'updated_at'] : ['id']));
        $result = 'applied';
        if ($known === null) {
            DB::table($table)->insert($clean);
            $this->note($row, $table, $pk, 'I');
        } elseif (! $timed || ($known->updated_at !== null && isset($clean['updated_at']) && Carbon::parse($known->updated_at)->gt(Carbon::parse($clean['updated_at'])))) {
            $result = 'kept'; // this node's row is newer, or the row has no time of change
        } else {
            unset($clean['id']);
            // Only the earlier values of the columns the copy writes are kept for the undo.
            $this->note($row, $table, $pk, 'U', array_intersect_key((array) $known, $clean));
            DB::table($table)->where('id', $pk)->update($clean);
        }
        if ($sealedKey !== null) {
            $keys[(int) $row->id] = [$pk, $sealedKey];

            return 'wait';
        }

        return $result;
    }

    /** A row the other node deleted. Only a table with no soft delete loses the row here. */
    private function deleteRow(string $table, string $pk, ?array $inside, object $row): string
    {
        $columns = $this->columnsOf($table);
        if (in_array('deleted_at', $columns, true) || in_array($table, BallotBox::MESH_COPY_TABLES, true) || $table === 'users') {
            return 'kept';
        }
        if ($inside !== null) {
            // The row this node holds names the place, by its own column or by its parent row.
            $held = DB::table($table)->where('id', $pk)->first();
            $place = $held !== null ? $this->places->of($table, (array) $held) : null;
            if ($place !== null && $place !== MeshCopyPlace::MISSING && ! isset($inside[$place])) {
                return 'outside';
            }
        }
        if ($this->undoFor !== null) {
            $gone = DB::table($table)->where('id', $pk)->first();
            if ($gone !== null) {
                $this->note($row, $table, $pk, 'D', (array) $gone);
            }
        }
        DB::table($table)->where('id', $pk)->delete();

        return 'applied';
    }

    // ── A handover in parts (work row W-1082) ────────────────────────────────────────────────

    /**
     * Opens the rows of one handover for at most $seconds seconds. Every chunk is committed and
     * every written row has its undo row. No election key is taken. `done` is true when every
     * table was read to its end: the caller then takes the keys and the place.
     *
     * @return array{applied: int, kept: int, failed: int, left: int, key_failures: int, done: bool}
     */
    public function applyPart(string $serverId, string $rootId, string $handoverId, float $seconds): array
    {
        $this->undoFor = $handoverId;
        $this->stopAt = microtime(true) + max(0.0, $seconds);
        try {
            return $this->applyFrom($serverId, $rootId, PHP_INT_MAX);
        } finally {
            $this->undoFor = null;
            $this->stopAt = null;
        }
    }

    /** The rows of one committed chunk. cga.mesh_copy.chunk_rows sets it. */
    private function chunk(): int
    {
        return max(1, (int) config('cga.mesh_copy.chunk_rows', self::CHUNK));
    }

    /** True when this node has the undo table of a handover in parts. */
    public function undoReady(): bool
    {
        try {
            return $this->store->ready() && Schema::hasTable('handover_intake_undo');
        } catch (\Throwable) {
            return false;
        }
    }

    /** True when rows of this handover are open in this node's tables and can be taken back. */
    public function hasUndo(string $handoverId): bool
    {
        return DB::table('handover_intake_undo')->where('handover_id', $handoverId)->exists();
    }

    /** Handovers that ended with no place taken and still have rows to take back (a stop in the middle of an undo). */
    public function undoLeft(int $limit = 20): array
    {
        return DB::table('handover_intake_undo as u')->join(AuthorityHandovers::TABLE.' as h', 'h.id', '=', 'u.handover_id')
            ->whereNotIn('h.status', array_merge(AuthorityHandovers::OPEN_SEEKER, ['held']))
            ->select('h.id', 'h.peer_server_id')->distinct()->limit($limit)->get()->all();
    }

    /**
     * Takes back every row a handover opened: newest first, in committed chunks. A row this node
     * got is deleted, a changed row gets its earlier values, a deleted row comes back, and the
     * row of the copy is closed in the store again. A stop costs one chunk: the next call
     * continues. Returns the number of rows taken back.
     */
    public function undo(string $handoverId, string $serverId): int
    {
        $count = 0;
        do {
            $rows = DB::table('handover_intake_undo')->where('handover_id', $handoverId)->orderByDesc('id')->limit($this->chunk())->get();
            if ($rows->isEmpty()) {
                break;
            }
            DB::transaction(function () use ($rows) {
                foreach ($rows as $u) {
                    try {
                        DB::transaction(fn () => $this->undoRow($u));
                    } catch (\Throwable $e) {
                        report($e); // the row stays as it is; the others are still taken back
                    }
                }
                $store = $rows->pluck('store_row_id')->filter()->all();
                if ($store !== []) {
                    DB::table('mesh_copy_rows')->whereIn('id', $store)->update(['applied_at' => null, 'error' => null]);
                }
                DB::table('handover_intake_undo')->whereIn('id', $rows->pluck('id')->all())->delete();
            });
            $count += $rows->count();
        } while (true);

        // The marks the parts left on rows they did not open are cleared, in bounded steps by the store's id.
        $after = 0;
        do {
            $ids = DB::table('mesh_copy_rows')->where('source_server_id', $serverId)->whereNull('applied_at')->whereNotNull('error')
                ->where('id', '>', $after)->orderBy('id')->limit($this->chunk() * 5)->pluck('id');
            if ($ids->isEmpty()) {
                break;
            }
            DB::table('mesh_copy_rows')->whereIn('id', $ids->all())->update(['error' => null]);
            $after = (int) $ids->last();
        } while (true);

        return $count;
    }

    /** The place is taken: the undo rows of the handover are not needed. Deleted in bounded steps. */
    public function forgetUndo(string $handoverId): void
    {
        do {
            $ids = DB::table('handover_intake_undo')->where('handover_id', $handoverId)->orderBy('id')->limit($this->chunk() * 5)->pluck('id');
            if ($ids->isNotEmpty()) {
                DB::table('handover_intake_undo')->whereIn('id', $ids->all())->delete();
            }
        } while ($ids->isNotEmpty());
    }

    private function undoRow(object $u): void
    {
        $table = (string) $u->table_name;
        $pk = (string) $u->row_pk;
        if (! isset($this->capture->tables()[$table])) {
            return;
        }
        if ($u->op === 'I') {
            if (in_array($table, BallotBox::MESH_COPY_TABLES, true)) {
                $this->ballots->meshCopyUndo($table, [$pk]);
            } elseif ($table === 'users') {
                // Only the record with no sign-in that the copy made. A person this node knows is never deleted.
                DB::table('users')->where('id', $pk)->where('email', $pk.'@copied.invalid')->delete();
            } else {
                DB::table($table)->where('id', $pk)->delete();
            }

            return;
        }
        $before = json_decode((string) $u->before, true);
        if (! is_array($before)) {
            return;
        }
        if ($u->op === 'U') {
            unset($before['id']);
            if ($before !== []) {
                DB::table($table)->where('id', $pk)->update($before);
            }
        } elseif (! DB::table($table)->where('id', $pk)->exists()) {
            DB::table($table)->insert($before);
        }
    }

    /** Writes the undo row of one written row, in the same step as the row. Nothing outside a part of a handover. */
    private function note(object $row, string $table, string $pk, string $op, ?array $before = null): void
    {
        if ($this->undoFor === null) {
            return;
        }
        DB::table('handover_intake_undo')->insert([
            'handover_id' => $this->undoFor, 'store_row_id' => (int) $row->id, 'table_name' => $table, 'row_pk' => $pk, 'op' => $op,
            'before' => $before !== null ? json_encode($before, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) : null, 'created_at' => now(),
        ]);
    }

    /**
     * True when a row belongs to a place outside the place being opened (work row W-1066). The
     * place is the row's own place column, or the place of its parent row on this node. A parent
     * row that was left in the store for another place keeps its child rows there too. A parent
     * row that is not on this node for another reason is a fault of this row: it is tried again
     * after the others.
     */
    private function outside(string $table, array $data, array $inside, string $serverId): bool
    {
        $parent = null;
        $place = $this->places->of($table, $data, $parent);
        if ($place === null) {
            return false; // the row names no place and no parent
        }
        if ($place !== MeshCopyPlace::MISSING) {
            return ! isset($inside[$place]);
        }
        [$parentTable, $parentId] = $parent;
        $kept = DB::table('mesh_copy_rows')->where('source_server_id', $serverId)->where('table_name', $parentTable)->where('row_pk', $parentId)
            ->whereNull('applied_at')->value('error');
        if ($kept === self::OUTSIDE) {
            return true;
        }
        throw new \RuntimeException(__(self::NO_PARENT));
    }

    /**
     * Rows left aside for another place are looked at again. The caller opens a place of the
     * same node next (a handover, a return, or the operator opens the copy).
     */
    public function lookAgain(string $serverId): void
    {
        DB::table('mesh_copy_rows')->where('source_server_id', $serverId)->whereNull('applied_at')->where('error', self::OUTSIDE)->update(['error' => null]);
    }

    /** A person of the other node. A person this node knows is never changed. */
    private function person(array $clean, string $serverId): string
    {
        $id = (string) $clean['id'];
        if (DB::table('users')->where('id', $id)->exists()) {
            return 'kept';
        }
        $columns = array_flip($this->columnsOf('users'));
        $row = $clean + array_intersect_key([
            // No sign-in travels with the copy. The address cannot receive mail and the password matches nothing.
            'email' => $id.'@copied.invalid', 'password' => Hash::make(Str::random(48)), 'status' => 'registered',
            'terms_accepted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ], $columns);
        if (isset($columns['home_server_id']) && ($row['home_server_id'] ?? null) === null) {
            $row['home_server_id'] = $serverId;
        }
        unset($row['is_operator']);
        DB::table('users')->insert($row);

        return 'applied';
    }

    /**
     * Hands one sealed election key to the holder of the keys (BallotKeyRewrapService), which
     * wraps it under this node's key and proves it against the ballots. True when the key stands.
     * This class never holds the raw key.
     */
    private function takeKey(string $electionId, string $sealedKey, string $serverId): bool
    {
        try {
            $election = Election::query()->find($electionId);

            return $election !== null && app(BallotKeyRewrapService::class)->adoptSealed($election, $sealedKey, $serverId);
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    private function columnsOf(string $table): array
    {
        return $this->columns[DB::getDefaultConnection().':'.$table] ??= Schema::getColumnListing($table);
    }

    // ── The other node is gone ───────────────────────────────────────────────────────────────

    /**
     * Why this node cannot open a place from the copy now, in one plain sentence, or null.
     */
    public function openRefusal(string $serverId, string $rootId): ?string
    {
        $handovers = app(AuthorityHandovers::class);
        $place = $handovers->place($rootId);
        if ($place === null) {
            return __('This place was not found.');
        }
        if ($place->authoritative_server_id === null) {
            return __('This box already holds this place.');
        }
        if (strtolower((string) $place->authoritative_server_id) !== strtolower($serverId)) {
            return __('Another box holds this place. Choose the box that holds it.');
        }
        if (! $this->store->ready() || ! DB::table('mesh_copy_sources')->where('source_server_id', $serverId)->exists()) {
            return __('This box keeps no copy of the records of that box.');
        }
        $settings = app(MeshSettings::class);
        $days = $settings->daysFor($rootId);
        $last = $settings->lastAnswer($serverId);
        $name = $handovers->holderOf($place)['name'];
        if ($days > 0 && $last === null) {
            return __('This box has no record of when :node last answered. Press Retry for :node first.', ['node' => $name]);
        }
        if ($days > 0 && $last->gt(now()->subDays($days))) {
            return trans_choice('{1} :node answered on :date. This box can open :place from the copy when :node has not answered for :days day.|[2,*] :node answered on :date. This box can open :place from the copy when :node has not answered for :days days.', (int) $days,
                ['node' => $name, 'date' => $last->toDateString(), 'place' => $place->name, 'days' => $days]);
        }

        return null;
    }

    /**
     * The operator of this node opens a place from the copy. The node that held it does not answer.
     *
     * @return array{0: ?string, 1: ?string} why nothing changed; or the result in words
     */
    public function open(User $by, string $serverId, string $rootId): array
    {
        if (! (bool) ($by->is_operator ?? false)) {
            return [__('Only the operator of this box can open a place from the copy.'), null];
        }
        $refusal = $this->openRefusal($serverId, $rootId);
        if ($refusal !== null) {
            return [$refusal, null];
        }

        // Rows left aside for another place are looked at again for this one.
        $this->lookAgain($serverId);

        return [null, $this->finishOpen($serverId, $rootId, (string) $by->id)];
    }

    /** Opens the rows, then takes the place. When rows are left after this run, the queue continues. */
    public function finishOpen(string $serverId, string $rootId, ?string $userId): string
    {
        $handovers = app(AuthorityHandovers::class);
        $place = $handovers->place($rootId);
        $name = $place !== null ? $handovers->holderOf($place)['name'] : $serverId;
        $result = $this->applyFrom($serverId, $rootId);
        if ($result['left'] > 0) {
            MeshCopyApplyJob::dispatch($serverId, $rootId, $userId);

            return trans_choice('{1} This box opened :done record of :place. :left records are being opened now. This box holds :place when all are open.|[2,*] This box opened :done records of :place. :left records are being opened now. This box holds :place when all are open.', (int) $result['applied'],
                ['done' => $result['applied'], 'left' => $result['left'], 'place' => $place->name ?? '']);
        }
        if ($place === null || $place->authoritative_server_id === null) {
            return __('This box holds :place.', ['place' => $place->name ?? '']);
        }

        $ids = $this->partition->descendants($rootId);
        DB::transaction(function () use ($ids, $serverId, $rootId, $userId, $result, $place, $name, $handovers) {
            foreach (array_chunk($ids, 1000) as $chunk) {
                DB::table('jurisdictions')->whereIn('id', $chunk)->where('authoritative_server_id', $serverId)
                    ->update(['authoritative_server_id' => null, 'authoritative_server_url' => null, 'last_synced_at' => now()]);
            }
            if ($handovers->ready()) {
                DB::table(AuthorityHandovers::TABLE)->where('side', 'holder')->where('status', 'confirmed')->where('peer_server_id', $serverId)
                    ->where('jurisdiction_id', $rootId)->update(['status' => 'returned', 'updated_at' => now(),
                        'reason' => mb_substr(__(':node did not answer. This box opened the place from the copy of its records.', ['node' => $name]), 0, 500)]);
            }
            DB::table('mesh_copy_sources')->where('source_server_id', $serverId)->update(['opened_at' => now(), 'opened_by_user_id' => $userId, 'updated_at' => now()]);
            app(AuditService::class)->append('federation', 'authority.taken_from_copy', [
                'root_jurisdiction_id' => $rootId, 'from_server_id' => $serverId, 'descendant_count' => count($ids),
                'rows_opened' => $result['applied'], 'rows_failed' => $result['failed'], 'election_keys_failed' => $result['key_failures'],
            ], 'WF-JUR-08', $userId, $rootId);
        });
        $handovers->publish($rootId, $rootId, __('Place opened from the copy'),
            __(':node did not answer. This node opened :place from the copy of its records and holds write authority over :place now. Records opened: :done. Records that could not be opened: :failed.',
                ['node' => $name, 'place' => $place->name, 'done' => $result['applied'], 'failed' => $result['failed'] + $result['key_failures']]), 'act');

        return $result['failed'] + $result['key_failures'] > 0
            ? trans_choice('{1} This box holds :place now. It opened :done record. :failed records could not be opened. Their reasons are kept with the copy.|[2,*] This box holds :place now. It opened :done records. :failed records could not be opened. Their reasons are kept with the copy.', (int) $result['applied'],
                ['place' => $place->name, 'done' => $result['applied'], 'failed' => $result['failed'] + $result['key_failures']])
            : trans_choice('{1} This box holds :place now. It opened :done record. These are all the records that :node copied.|[2,*] This box holds :place now. It opened :done records. These are all the records that :node copied.', (int) $result['applied'], ['place' => $place->name, 'done' => $result['applied'], 'node' => $name]);
    }
}
