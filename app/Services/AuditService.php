<?php

namespace App\Services;

use App\Models\AuditChainReconciliation;
use App\Models\AuditEntry;
use App\Support\SimTimer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Write/verify API for the append-only constitutional audit chain
 * (WF-SYS-04). The ONLY code path that inserts into `audit_log`.
 *
 * Chain construction:
 *   hash(n) = sha256( hash(n-1) || canonical_json(payload(n)) )
 * with the genesis row's prev_hash = 64 zeros (seeded by the
 * create_audit_log migration).
 *
 * canonical_json recursively sorts object keys (lists keep their order),
 * after a PHP-level encode/decode round trip so the hash computed at
 * append time matches the hash recomputed at verify time from the jsonb
 * column. Payload values should be JSON scalars, lists, and objects —
 * exotic float representations (e.g. 1e10) may render differently after
 * a Postgres jsonb round trip and are not supported payload values.
 *
 * Payloads must NEVER contain ballot content or raw locations —
 * commitments and counts only. Handlers are responsible for shaping
 * audit payloads accordingly; the engine additionally strips credential
 * material from rejection payloads.
 */
class AuditService
{
    public const GENESIS_PREV_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    /**
     * Transaction-scoped advisory-lock key that serializes EVERY append
     * (= the bytes of "AUDIT", 0x4155444954). One global appender at a time →
     * the head read is always current → the chain cannot fork.
     */
    public const APPEND_LOCK_KEY = 0x4155444954;

    /**
     * Append one entry to the chain.
     *
     * Runs inside the caller's DB transaction when one is open (the
     * ConstitutionalEngine wraps mutation + audit atomically: no mutation
     * without its entry, no entry without its mutation). When no
     * transaction is open, one is created so the head-row lock is held
     * for the duration of the insert.
     *
     * Every append is serialized on a transaction-scoped advisory lock
     * (pg_advisory_xact_lock) so the chain cannot fork under concurrency.
     * A FOR UPDATE on the head row is NOT sufficient: a second appender that
     * blocks on the old head re-reads that (now-stale) row after the first
     * commits and anchors a SIBLING — two rows sharing one parent, a fork
     * (observed on the live multi-worker stack: scheduler + Horizon racing).
     * The advisory lock serializes appends regardless of which row is head,
     * so the head read below is always the true latest head. Genuine breaks
     * that predate this fix are healed not by rewriting (the chain is
     * append-only + tamper-evident) but by a recorded constitutional
     * acknowledgement — see ChainReconciliationService + verifyChain.
     */
    /**
     * THE BATCH COLLECTOR (operator ruling 2026-09-06, "one entry per
     * legislature"). Mass provisioning files ~20 audited acts per legislature,
     * each grabbing the global append advisory lock — the serialization that
     * capped the unit phase at ~3/s. Between beginBatch() and commitBatch()
     * every append() is BUFFERED, not chained; commitBatch() writes ONE
     * hash-chained entry whose payload holds the buffered acts, taking the lock
     * once. Tamper-evidence is preserved at the granularity of the founding.
     *
     * The collector is per-process instance state on this singleton: a lane
     * processes one unit at a time, and the processor's finally always commits,
     * so no unit's acts leak into another. Public records that need their
     * chain seq synchronously defer it (deferRecordSeq); commitBatch backfills.
     *
     * @var list<array<string,mixed>>|null
     */
    private static ?array $batch = null;

    public function isBatching(): bool
    {
        return self::$batch !== null;
    }

    public function beginBatch(): void
    {
        self::$batch = [];
    }

    /** The current buffer length — a checkpoint a caller can truncate back to. */
    public function batchMark(): int
    {
        return self::$batch === null ? 0 : count(self::$batch);
    }

    /** Drop buffered acts after $mark (a filing rolled back — its acts did not happen). */
    public function batchTruncate(int $mark): void
    {
        if (self::$batch !== null && $mark >= 0 && $mark < count(self::$batch)) {
            self::$batch = array_slice(self::$batch, 0, $mark);
        }
    }

    /**
     * Write the buffered acts as ONE chained entry, taking the global append
     * lock once. Returns null when nothing was buffered. Always ends the batch.
     */
    public function commitBatch(
        string $module,
        string $event,
        ?string $ref = null,
        ?string $jurisdictionId = null,
    ): ?AuditEntry {
        $acts = self::$batch ?? [];
        self::$batch = null;

        if ($acts === []) {
            return null;
        }

        // The real append now (batching is off), taking the lock once. Each
        // buffered 'records/published' act carries its record_id, so a batched
        // record (audit_seq null, like a mirror record) is traceable from here.
        return $this->append($module, $event, [
            'batched'   => true,
            'act_count' => count($acts),
            'acts'      => $acts,
        ], $ref, null, $jurisdictionId);
    }

    /**
     * Flush the buffered acts as INDIVIDUAL chained rows in one bulk insert
     * (2026-09-07). Same discipline as commitBatch — the global append lock is
     * taken ONCE and the chain is computed in PHP — but instead of collapsing
     * every act into one entry's `acts` array, each act becomes its own
     * audit_log row, identical to what append() would have written unbatched.
     *
     * This exists because some acts MUST stay individually queryable: the
     * training gate reads per-user F-EDU-001 `education.training_completed`
     * rows, and collapsing them into a batch entry's JSON made every seated
     * official read as untrained, so the sim's committee/court acts were
     * refused (San Marino, 2026-09-07). Callers whose acts publish public
     * records must NOT use this path — it does not backfill deferred record
     * seqs; the training completions are audit-only, so they are safe.
     *
     * @return int the number of rows written
     */
    public function commitBatchIndividual(): int
    {
        $acts = self::$batch ?? [];
        self::$batch = null;

        if ($acts === []) {
            return 0;
        }

        // Normalize independent payloads before taking the global chain lock.
        // Only linking each prepared payload to the current head is serialized.
        foreach ($acts as &$act) {
            $act['payload'] = self::canonicalJson($act['payload']);
            $act['id'] = (string) Str::uuid7();
        }
        unset($act);

        $write = function () use ($acts): int {
            // One lock hold for the whole flush — the head read is current and
            // the chain cannot fork, exactly as append() guarantees per row.
            $this->acquireAppendLock();

            $head = DB::selectOne('SELECT hash FROM audit_log ORDER BY seq DESC LIMIT 1');

            if ($head === null) {
                throw new RuntimeException('audit_log genesis row missing: run migrations.');
            }

            $prevHash = $head->hash;
            $now = now();
            $rows = [];

            foreach ($acts as $act) {
                // Hash over the canonical payload, the same bytes append() and
                // verifyChain() use, so a bulk-written row verifies identically.
                $canonical = $act['payload'];
                $hash = self::chainHash($prevHash, $canonical);

                $rows[] = [
                    'id'             => $act['id'],
                    'occurred_at'     => $now,
                    'actor_user_id'   => $act['actor'] ?? null,
                    'module'          => $act['module'],
                    'event'           => $act['event'],
                    'ref'             => $act['ref'] ?? null,
                    'jurisdiction_id' => $act['jurisdiction'] ?? null,
                    'payload'         => $canonical,
                    'prev_hash'       => $prevHash,
                    'hash'            => $hash,
                    'rejected'        => $act['rejected'] ?? false,
                    'blocked_reason'  => $act['blocked'] ?? null,
                    'created_at'      => $now,
                ];

                $prevHash = $hash;
            }

            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('audit_log')->insert($chunk);
            }

            return count($rows);
        };

        return DB::transactionLevel() > 0 ? $write() : DB::transaction($write);
    }

    private function acquireAppendLock(): void
    {
        // Only the simulated item's final commit opts into these counters.
        // Includes the SQL round trip as well as the advisory-lock wait.
        $timed = SimTimer::isOpen('audit.commit');
        if ($timed) {
            SimTimer::open('audit.lock_wait');
        }
        try {
            DB::statement('SELECT pg_advisory_xact_lock(?)', [self::APPEND_LOCK_KEY]);
        } finally {
            if ($timed) {
                SimTimer::close('audit.lock_wait');
            }
        }
    }

    public function append(
        string $module,
        string $event,
        array $payload,
        ?string $ref = null,
        ?string $actorId = null,
        ?string $jurisdictionId = null,
        bool $rejected = false,
        ?string $blockedReason = null,
    ): AuditEntry {
        if (\App\Services\Demo\RepairChairAudit::active()) {
            return \App\Services\Demo\RepairChairAudit::append(compact('module', 'event', 'payload', 'ref', 'actorId', 'jurisdictionId', 'rejected', 'blockedReason'));
        }
        // BATCH MODE: buffer the act instead of chaining it now. The returned
        // entry is a placeholder (no seq); only PublicRecordService reads a
        // seq back, and it defers via deferRecordSeq() in batch mode.
        if (self::$batch !== null) {
            self::$batch[] = [
                'module'  => $module,
                'event'   => $event,
                'payload' => $payload,
                'ref'     => $ref,
                'actor'   => $actorId,
                'jurisdiction' => $jurisdictionId,
                'rejected'     => $rejected,
                'blocked'      => $blockedReason,
            ];

            return (new AuditEntry)->forceFill([
                'module'   => $module,
                'event'    => $event,
                'seq'      => null,
                'hash'     => '',
                'rejected' => $rejected,
            ]);
        }

        $canonical = self::canonicalJson($payload);
        $id = (string) Str::uuid7(); // Allocate before waiting for the global chain.
        $insert = function () use (
            $id, $module, $event, $canonical, $ref, $actorId, $jurisdictionId, $rejected, $blockedReason
        ): object {
            // Keep lock acquisition in its OWN statement. Under READ COMMITTED,
            // the following statement sees the head committed by the prior owner.
            // Putting the wait and head read in one CTE could use a stale snapshot.
            $this->acquireAppendLock();

            // One round trip while holding the lock, instead of fetching the
            // head into PHP and sending it back. Hash the original canonical
            // UTF-8 text, never PostgreSQL's differently formatted jsonb::text.
            $row = DB::selectOne(
                "INSERT INTO audit_log
                    (id, occurred_at, actor_user_id, module, event, ref, jurisdiction_id,
                     payload, prev_hash, hash, rejected, blocked_reason, created_at)
                 SELECT ?::uuid, now(), ?, ?, ?, ?, ?, input.canonical::jsonb, head.hash,
                        encode(sha256(convert_to(head.hash || input.canonical, 'UTF8')), 'hex'),
                        ?, ?, now()
                   FROM (SELECT hash FROM audit_log ORDER BY seq DESC LIMIT 1) head
                   CROSS JOIN (VALUES (?::text)) AS input(canonical)
                 RETURNING *",
                [$id, $actorId, $module, $event, $ref, $jurisdictionId, $rejected, $blockedReason, $canonical]
            );

            if ($row === null) {
                throw new RuntimeException('audit_log genesis row missing: run migrations.');
            }
            return $row;
        };

        $row = DB::transactionLevel() > 0 ? $insert() : DB::transaction($insert);
        // With an owned transaction, release the lock before model hydration.
        return (new AuditEntry)->newFromBuilder($row);
    }

    /**
     * Walk the full chain recomputing every link.
     *
     * Verifies, per row: prev_hash equals the preceding row's hash, and
     * hash recomputes from prev_hash + canonical payload. The genesis row
     * is verified against the all-zeros prev_hash.
     *
     * @param  int|null  $fromSeq  Optional starting seq (the preceding row
     *                             anchors the walk; it is trusted as-is).
     * @return true|int  true when intact, otherwise the seq of the first
     *                   broken link.
     */
    public function verifyChain(?int $fromSeq = null): true|int
    {
        $expectedPrev = self::GENESIS_PREV_HASH;

        // Constitutionally-acknowledged breaks re-ground the chain: at these seqs a
        // legitimate authority recorded WHY the link is broken (a government office,
        // or the de-facto operator collective — see ChainReconciliationService), so
        // the walk re-anchors instead of failing. An UNacknowledged break still
        // fails, and a row whose own hash is wrong fails regardless — the chain
        // stays tamper-evident; only a signed, reasoned acknowledgement grounds it.
        $blessed = AuditChainReconciliation::blessedMap();

        $query = DB::table('audit_log')
            ->select(['seq', 'payload', 'prev_hash', 'hash'])
            ->orderBy('seq');

        if ($fromSeq !== null && $fromSeq > 1) {
            $anchor = DB::table('audit_log')
                ->where('seq', '<', $fromSeq)
                ->orderByDesc('seq')
                ->value('hash');

            if ($anchor === null) {
                throw new RuntimeException(__('No audit entry precedes seq :from_seq: cannot anchor verification.', ['from_seq' => $fromSeq]));
            }

            $expectedPrev = $anchor;
            $query->where('seq', '>=', $fromSeq);
        }

        foreach ($query->cursor() as $row) {
            if ($row->prev_hash !== $expectedPrev
                && ($blessed[(int) $row->seq] ?? null) !== $row->prev_hash) {
                return (int) $row->seq; // an unacknowledged discontinuity
            }

            $canonical = self::canonicalJson(json_decode($row->payload, true) ?? []);

            if (self::chainHash($row->prev_hash, $canonical) !== $row->hash) {
                return (int) $row->seq; // the row's own hash is wrong — never blessable
            }

            $expectedPrev = $row->hash;
        }

        return true;
    }

    /** Highest seq currently in the chain. */
    public function latestSeq(): int
    {
        return (int) DB::table('audit_log')->max('seq');
    }

    /** Total number of chain entries (gaps in seq are possible and harmless). */
    public function count(): int
    {
        return (int) DB::table('audit_log')->count();
    }

    // -------------------------------------------------------------------------
    // Pure hashing helpers (unit-testable without a database)
    // -------------------------------------------------------------------------

    /**
     * Canonical JSON: recursively key-sorted objects, lists kept in order,
     * unescaped slashes/unicode. MUST stay byte-identical with the inlined
     * copy in the create_audit_log migration (genesis row).
     */
    public static function canonicalJson(array $payload): string
    {
        // PHP-level round trip so append-time values normalize the same way
        // they will after a jsonb round trip (objects → assoc arrays, etc.).
        $normalized = json_decode(
            json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            true
        ) ?? [];

        return json_encode(self::ksortRecursive($normalized), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** hash(n) = sha256(prev_hash || canonical_json(payload)). */
    public static function chainHash(string $prevHash, string $canonicalPayload): string
    {
        return hash('sha256', $prevHash . $canonicalPayload);
    }

    private static function ksortRecursive(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $isList = array_is_list($value);

        foreach ($value as $key => $item) {
            $value[$key] = self::ksortRecursive($item);
        }

        if (! $isList) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }
}
