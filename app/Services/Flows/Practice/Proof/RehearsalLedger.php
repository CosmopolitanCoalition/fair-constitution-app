<?php

namespace App\Services\Flows\Practice\Proof;

use Illuminate\Database\ConnectionInterface;

/**
 * Lane GF10: the proof that a practice walk leaves no row, without reading any table.
 *
 * While `flows:prove-practice` walks, Rehearsal tells this ledger when it opens, is about to roll
 * back, and has rolled back its transaction on each connection, and the prover passes it every
 * statement the application runs. From the database's own bookkeeping (TransactionWitness) the
 * ledger holds, for every rehearsal transaction:
 *
 *   1. it was the outermost transaction of its session (a rollback to a savepoint inside some
 *      other open transaction proves nothing: that one could still commit);
 *   2. the session, the transaction id and the start time were the same at its end as at its
 *      start: no COMMIT ended it on the way and no second transaction took its place;
 *   3. after the rollback the database reports the transaction id as aborted. A row written by an
 *      aborted transaction, or by a savepoint inside it, is never visible to anyone again;
 *   4. what it wrote, per table (informative: inserted, updated, deleted rows, rolled-back
 *      savepoints included).
 *
 * And for the statements: no statement that ends or opens a transaction ran inside a rehearsal,
 * and no writing statement ran outside one. Together: every row the walk wrote was written by an
 * aborted transaction. What this does not cover: a write that does not go through the database
 * connection of this process (Rehearsal holds the queue, mail, notices, HTTP and processes; a
 * sequence number used up is not a row).
 */
final class RehearsalLedger
{
    /** @var array<string, array{pid: string, xid: string, began: string}> connection => its open mark */
    private array $open = [];

    /** @var list<string> the transaction ids of the rehearsals, as PostgreSQL numbers them (64-bit) */
    private array $xids = [];

    /** @var array<string, array{0: int, 1: int, 2: int}> */
    private array $writes = [];

    private int $witnessed = 0;

    private int $aborted = 0;

    private int $unread = 0;

    private int $unsupported = 0;

    /** @var list<string> */
    private array $faults = [];

    public function __construct(private readonly TransactionWitness $witness) {}

    public function opened(string $name, ConnectionInterface $c, int $levelBefore): void
    {
        try {
            if (! $this->witness->supports($c)) {
                $this->unsupported++;

                return;
            }
            if ($levelBefore > 0) {
                $this->fault('A rehearsal on connection '.$name.' ran inside a transaction it did not open; its rollback cannot be witnessed.');

                return;
            }
            $this->open[$name] = $this->witness->opened($c);
        } catch (\Throwable $e) {
            $this->fault('The start of a rehearsal on connection '.$name.' could not be read: '.self::short($e->getMessage()));
        }
    }

    public function closing(string $name, ConnectionInterface $c): void
    {
        if (! isset($this->open[$name])) {
            return;
        }
        $mark = $this->open[$name];
        try {
            $now = $this->witness->closing($c);
        } catch (\Throwable) {
            // A statement failed inside the transaction and PostgreSQL refuses every read until the
            // rollback. The transaction id was taken at the start; its status after the rollback still proves it.
            $this->unread++;

            return;
        }
        if ($now['pid'] !== $mark['pid'] || $now['xid'] !== $mark['xid'] || $now['began'] !== $mark['began']) {
            $this->fault('The transaction of a rehearsal on connection '.$name.' changed before its rollback (transaction '.$mark['xid'].' became '
                .($now['xid'] ?? 'none').'): something ended it on the way.');
        }
        foreach ($now['writes'] as $table => [$i, $u, $d]) {
            $w = $this->writes[$table] ?? [0, 0, 0];
            $this->writes[$table] = [$w[0] + $i, $w[1] + $u, $w[2] + $d];
        }
    }

    public function closed(string $name, ConnectionInterface $c): void
    {
        if (! isset($this->open[$name])) {
            return;
        }
        $xid = $this->open[$name]['xid'];
        unset($this->open[$name]);
        $this->witnessed++;
        $this->xids[] = $xid;
        try {
            $status = $this->witness->status($c, $xid);
        } catch (\Throwable $e) {
            $status = 'unknown ('.self::short($e->getMessage()).')';
        }
        if ($status === 'aborted') {
            $this->aborted++;
        } else {
            $this->fault('Rehearsal transaction '.$xid.' on connection '.$name.' ended '.($status ?? 'unknown').', not aborted.');
        }
    }

    /** Every statement the application ran while the walk was watched. */
    public function statement(string $sql, bool $inRehearsal): void
    {
        $head = strtolower(ltrim($sql, " \t\n\r("));
        if ($inRehearsal) {
            if (preg_match('/^(commit|end|abort|rollback|begin|start\s+transaction|prepare\s+transaction|set\s+transaction|release|savepoint)\b/', $head)) {
                $this->fault('A statement ran inside a rehearsal that ends or opens a transaction: '.self::short($sql, 80));
            }

            return;
        }
        if (! preg_match('/^(select|with|show|set|reset|explain|values|table|fetch|declare|close|listen|unlisten)\b/', $head)
            || preg_match('/^with\b.*\b(insert|update|delete|merge)\b/s', $head)) {
            $this->fault('A statement that may write ran outside a rehearsal: '.self::short($sql, 80));
        }
    }

    /** True when every rehearsal transaction is open no more (the walk ended cleanly). */
    public function settled(): bool
    {
        return $this->open === [];
    }

    /**
     * @return array{witnessed: int, aborted: int, unread: int, unsupported: int, faults: list<string>, writes: array<string, array{0: int, 1: int, 2: int}>}
     */
    public function report(): array
    {
        $faults = $this->faults;
        if ($this->open !== []) {
            $faults[] = 'A rehearsal transaction was never closed: '.implode(', ', array_keys($this->open)).'.';
        }
        ksort($this->writes);

        return ['witnessed' => $this->witnessed, 'aborted' => $this->aborted, 'unread' => $this->unread, 'unsupported' => $this->unsupported,
            'faults' => array_values(array_unique($faults)), 'writes' => $this->writes];
    }

    /**
     * The rehearsal transaction ids as a row's xmin shows them (the low 32 bits).
     *
     * @return array<int, true>
     */
    public function xmins(): array
    {
        $out = [];
        foreach ($this->xids as $x) {
            $out[((int) $x) & 0xFFFFFFFF] = true;
        }

        return $out;
    }

    private function fault(string $m): void
    {
        $this->faults[] = $m;
    }

    private static function short(string $m, int $n = 300): string
    {
        $m = trim((string) preg_replace('/\s+/', ' ', $m));

        return mb_strlen($m) > $n ? mb_substr($m, 0, $n).' ...' : $m;
    }
}
