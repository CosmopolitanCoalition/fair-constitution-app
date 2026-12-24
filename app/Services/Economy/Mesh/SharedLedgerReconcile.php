<?php

namespace App\Services\Economy\Mesh;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane shared-economy (W-0704) - compares the entries two nodes share in a time range and lists
 * every difference. It changes no money and no entry: it only writes its own progress row.
 *
 * Bounded: one page at a time, of at most SharedLedger::READ_LIMIT entries from each node.
 * Resumable: the cursor (sent_at, id) is saved after each page, so a stopped run goes on from
 * the last page it finished. Visible: each page reports how far the run is.
 *
 * One page: this node reads its next entries after the cursor, and the other node answers its
 * next entries after the same cursor (signed GET, SharedLedger::read). The page ends at the
 * smaller of the two last keys when a side was full, so both sides are compared over exactly
 * the same keys. A key past the end on one side waits for the next page.
 *
 * Differences:
 *   missing_there  this node holds the entry, the other node does not;
 *   missing_here   the other node holds the entry, this node does not;
 *   field          both hold it, and a field differs (amount, currency, time, addresses);
 *   outcome        both hold it, and it is settled on one side only;
 *   waiting        it waits for the answer of the other node on one side.
 * An entry that one node refused and the other never posted is the same on both: no money moved.
 */
class SharedLedgerReconcile
{
    public const TABLE = 'shared_ledger_reconciliations';

    /** The most differences one run keeps. The count counts all. */
    private const KEEP = 500;

    private const FIELDS = ['from', 'to', 'currency', 'amount', 'sent_at'];

    public function __construct(private readonly SharedLedger $ledger) {}

    public function ready(): bool
    {
        try {
            return Schema::hasTable(self::TABLE) && $this->ledger->ready();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Starts a run, or returns the unfinished run for the same node and range. A run that stopped
     * because the other node did not answer is unfinished too: it goes on from its saved cursor.
     */
    public function start(string $peerServerId, string $from, string $to): ?object
    {
        if (! $this->ready() || ! Str::isUuid($peerServerId)) {
            return null;
        }
        $peer = strtolower($peerServerId);
        $open = DB::table(self::TABLE)->where('peer_server_id', $peer)->where('from_at', $from)->where('to_at', $to)
            ->whereIn('status', ['running', 'failed'])->orderByDesc('created_at')->first();
        if ($open !== null) {
            return $open;
        }
        $id = (string) Str::uuid();
        DB::table(self::TABLE)->insert([
            'id' => $id, 'peer_server_id' => $peer, 'from_at' => $from, 'to_at' => $to, 'status' => 'running',
            'pages' => 0, 'compared' => 0, 'difference_count' => 0, 'differences' => json_encode([]),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table(self::TABLE)->where('id', $id)->first();
    }

    /**
     * Runs pages of one run until it is done, the other node does not answer, or $maxPages pages
     * ran. $progress is told after each page. Returns the run row as it stands.
     */
    public function work(string $runId, int $pageSize = SharedLedger::READ_LIMIT, int $maxPages = 1000, ?\Closure $progress = null): ?object
    {
        $run = Str::isUuid($runId) ? DB::table(self::TABLE)->where('id', $runId)->first() : null;
        if ($run === null) {
            return null;
        }
        if ($run->status === 'failed') {
            // A run that stopped on a page the other node did not answer goes on from its cursor.
            DB::table(self::TABLE)->where('id', $run->id)->where('status', 'failed')
                ->update(['status' => 'running', 'failure' => null, 'updated_at' => now()]);
            $run = DB::table(self::TABLE)->where('id', $runId)->first();
        }
        $pageSize = max(1, min(SharedLedger::READ_LIMIT, $pageSize));
        for ($page = 0; $page < $maxPages && $run->status === 'running'; $page++) {
            $this->page($run, $pageSize);
            $run = DB::table(self::TABLE)->where('id', $runId)->first();
            if ($progress !== null) {
                $progress($run);
            }
        }

        return $run;
    }

    /** The differences one run found, as kept. */
    public static function differences(object $run): array
    {
        $list = is_string($run->differences) ? json_decode($run->differences, true) : $run->differences;

        return is_array($list) ? $list : [];
    }

    /** One page: read both sides after the cursor, compare the same keys, save the cursor. */
    private function page(object $run, int $pageSize): void
    {
        $peer = (string) $run->peer_server_id;
        $afterAt = $run->cursor_at !== null ? (string) $run->cursor_at : null;
        $afterId = $run->cursor_id !== null ? strtolower((string) $run->cursor_id) : null;

        $here = $this->ledger->entryPage($peer, (string) $run->from_at, (string) $run->to_at, $afterAt, $afterId, $pageSize);
        $query = ['view' => 'entries', 'from' => (string) $run->from_at, 'to' => (string) $run->to_at, 'limit' => (string) $pageSize];
        if ($afterAt !== null) {
            $query['after_at'] = $afterAt;
            $query['after_id'] = (string) $afterId;
        }
        $answer = $this->ledger->remotePage($peer, $query);
        if ($answer === null || $answer[0] !== 200 || ($answer[1]['state'] ?? null) !== 'ok' || ! is_array($answer[1]['rows'] ?? null)) {
            $state = $answer === null ? __('not reached') : __('answer :code', ['code' => $answer[0]]).' '.(is_string($answer[1]['state'] ?? null) ? $answer[1]['state'] : '');
            DB::table(self::TABLE)->where('id', $run->id)->update(['status' => 'failed', 'failure' => mb_substr(__('The other node: :state', ['state' => $state]), 0, 190), 'updated_at' => now()]);

            return;
        }
        $there = [];
        foreach ($answer[1]['rows'] as $r) {
            if (is_array($r) && is_string($r['entry'] ?? null) && is_string($r['sent_at'] ?? null)) {
                $there[] = $r;
            }
        }
        $there = array_slice($there, 0, $pageSize);
        $moreThere = (bool) ($answer[1]['more'] ?? false) || count($there) >= $pageSize;
        $moreHere = count($here) >= $pageSize;

        // The page ends at the smaller last key of a side that was full.
        $end = null;
        foreach ([[$moreHere, $here], [$moreThere, $there]] as [$full, $rows]) {
            if ($full && $rows !== []) {
                $last = $rows[count($rows) - 1];
                $key = [(string) $last['sent_at'], strtolower((string) $last['entry'])];
                if ($end === null || $key < $end) {
                    $end = $key;
                }
            }
        }
        $within = fn (array $r) => $end === null || [(string) $r['sent_at'], strtolower((string) $r['entry'])] <= $end;
        $mine = [];
        foreach (array_filter($here, $within) as $r) {
            $mine[$r['entry']] = $r;
        }
        $theirs = [];
        foreach (array_filter($there, $within) as $r) {
            $theirs[strtolower((string) $r['entry'])] = $r;
        }

        $found = [];
        foreach ($mine as $entry => $r) {
            $o = $theirs[$entry] ?? null;
            if ($o === null) {
                if ($r['outcome'] !== 'not_posted') {
                    $found[] = ['entry' => $entry, 'kind' => $r['outcome'] === 'waiting' ? 'waiting' : 'missing_there', 'here' => $r, 'there' => null];
                }

                continue;
            }
            $fields = array_values(array_filter(self::FIELDS, fn ($f) => ! $this->same($f, $r[$f] ?? null, $o[$f] ?? null)));
            if ($fields !== []) {
                $found[] = ['entry' => $entry, 'kind' => 'field', 'fields' => $fields, 'here' => $r, 'there' => $this->clean($o)];
            } elseif (($r['outcome'] ?? null) !== ($o['outcome'] ?? null)) {
                $waiting = ($r['outcome'] ?? null) === 'waiting' || ($o['outcome'] ?? null) === 'waiting';
                $found[] = ['entry' => $entry, 'kind' => $waiting ? 'waiting' : 'outcome', 'here' => $r, 'there' => $this->clean($o)];
            }
        }
        foreach ($theirs as $entry => $o) {
            if (! isset($mine[$entry]) && ($o['outcome'] ?? null) !== 'not_posted') {
                $found[] = ['entry' => $entry, 'kind' => ($o['outcome'] ?? null) === 'waiting' ? 'waiting' : 'missing_here', 'here' => null, 'there' => $this->clean($o)];
            }
        }

        $kept = self::differences($run);
        foreach ($found as $d) {
            if (count($kept) < self::KEEP) {
                $kept[] = $d;
            }
        }
        $done = $end === null;
        DB::table(self::TABLE)->where('id', $run->id)->update([
            'cursor_at' => $done ? $run->cursor_at : $end[0],
            'cursor_id' => $done ? $run->cursor_id : $end[1],
            'pages' => (int) $run->pages + 1,
            'compared' => (int) $run->compared + count(array_unique(array_merge(array_keys($mine), array_keys($theirs)))),
            'difference_count' => (int) $run->difference_count + count($found),
            'differences' => json_encode($kept, JSON_UNESCAPED_SLASHES),
            'status' => $done ? 'done' : 'running',
            'finished_at' => $done ? now() : null,
            'updated_at' => now(),
        ]);
    }

    private function same(string $field, mixed $a, mixed $b): bool
    {
        if (! is_string($a) || ! is_string($b)) {
            return false;
        }
        if ($field === 'amount') {
            return SharedLedger::amount($a) !== null && SharedLedger::amount($b) !== null && bccomp($a, $b, 6) === 0;
        }

        return strtolower($a) === strtolower($b);
    }

    /** Only the fixed fields of a row the other node sent are kept. */
    private function clean(array $row): array
    {
        $out = [];
        foreach (['entry', 'from', 'to', 'currency', 'amount', 'sent_at', 'outcome'] as $f) {
            $out[$f] = is_string($row[$f] ?? null) ? mb_substr($row[$f], 0, 120) : null;
        }

        return $out;
    }
}
