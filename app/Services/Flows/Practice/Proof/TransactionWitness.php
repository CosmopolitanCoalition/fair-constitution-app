<?php

namespace App\Services\Flows\Practice\Proof;

use Illuminate\Database\ConnectionInterface;

/**
 * Lane GF10: what the database says about the transaction a rehearsal opened on one connection.
 * Every method reads the database's own bookkeeping of this session; none reads a table.
 * The PostgreSQL witness is PgTransactionWitness; the tests use a fake.
 */
interface TransactionWitness
{
    /** True when this witness can read the transaction of this connection. */
    public function supports(ConnectionInterface $c): bool;

    /**
     * Right after the rehearsal opened its transaction: the session, the transaction id (made now)
     * and the start time of the transaction.
     *
     * @return array{pid: string, xid: string, began: string}
     */
    public function opened(ConnectionInterface $c): array;

    /**
     * Right before the rollback: the same three values as they stand now, and the rows this
     * transaction inserted, updated and deleted per table (rolled-back savepoints included).
     *
     * @return array{pid: string, xid: ?string, began: string, writes: array<string, array{0: int, 1: int, 2: int}>}
     */
    public function closing(ConnectionInterface $c): array;

    /** After the rollback: the status of a transaction id (committed, aborted, in progress), or null when unknown. */
    public function status(ConnectionInterface $c, string $xid): ?string;
}
