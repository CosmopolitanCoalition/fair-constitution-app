<?php

namespace App\Services\Flows\Practice\Proof;

use Illuminate\Database\ConnectionInterface;

/**
 * Lane GF10: the PostgreSQL witness of a rehearsal transaction. No statement here reads a table:
 *
 *   txid_current()            gives the transaction its id now (one id per rehearsal while the
 *                             proof runs). Every row the transaction or one of its savepoints
 *                             writes carries this id or a child id of it.
 *   transaction_timestamp()   the start time of the transaction: the same value at the start and
 *                             at the end proves that no COMMIT ended it in between.
 *   pg_stat_xact_user_tables  the rows this transaction inserted, updated and deleted, per table,
 *                             counted by this session only (no other user of the box is in it).
 *                             Writes of a savepoint that was rolled back still count: it says what
 *                             was attempted, not what stays.
 *   txid_status(id)           after the rollback: 'aborted' means no row of the transaction or of
 *                             any savepoint in it can ever be seen by anyone.
 */
final class PgTransactionWitness implements TransactionWitness
{
    public function supports(ConnectionInterface $c): bool
    {
        return method_exists($c, 'getDriverName') && $c->getDriverName() === 'pgsql';
    }

    public function opened(ConnectionInterface $c): array
    {
        $r = $c->selectOne('SELECT pg_backend_pid()::text AS pid, txid_current()::text AS xid, transaction_timestamp()::text AS began');

        return ['pid' => (string) $r->pid, 'xid' => (string) $r->xid, 'began' => (string) $r->began];
    }

    public function closing(ConnectionInterface $c): array
    {
        $r = $c->selectOne('SELECT pg_backend_pid()::text AS pid, txid_current_if_assigned()::text AS xid, transaction_timestamp()::text AS began');
        $writes = [];
        foreach ($c->select('SELECT schemaname, relname, n_tup_ins, n_tup_upd, n_tup_del FROM pg_stat_xact_user_tables
                WHERE n_tup_ins + n_tup_upd + n_tup_del > 0') as $t) {
            $name = $t->schemaname === 'public' ? (string) $t->relname : $t->schemaname.'.'.$t->relname;
            $writes[$name] = [(int) $t->n_tup_ins, (int) $t->n_tup_upd, (int) $t->n_tup_del];
        }

        return ['pid' => (string) $r->pid, 'xid' => $r->xid !== null ? (string) $r->xid : null, 'began' => (string) $r->began, 'writes' => $writes];
    }

    public function status(ConnectionInterface $c, string $xid): ?string
    {
        $r = $c->selectOne('SELECT txid_status(?::bigint) AS s', [$xid]);

        return $r?->s !== null ? (string) $r->s : null;
    }
}
