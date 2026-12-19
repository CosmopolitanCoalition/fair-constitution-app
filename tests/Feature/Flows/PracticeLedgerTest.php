<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\Practice\PracticeProver;
use App\Services\Flows\Practice\Proof\RehearsalLedger;
use App\Services\Flows\Practice\Proof\TransactionWitness;
use App\Services\Flows\Practice\Rehearsal;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Lane GF10: the proof of `flows:prove-practice` without a table scan (Practice/Proof).
 *
 * The PostgreSQL bookkeeping it reads (PgTransactionWitness) does not exist on the sqlite bench, so
 * the ledger is proven here with a fake witness that answers as PostgreSQL would:
 *   - a rehearsal transaction that stays one transaction and ends aborted passes, and its writes add up;
 *   - each fault is caught: a transaction that changed before the rollback, one not aborted, one
 *     inside an outer transaction, a COMMIT inside a rehearsal, a write outside one, one never closed;
 *   - a failed statement inside the transaction (its rows cannot be read) is no fault on its own;
 *   - Rehearsal tells the ledger of each transaction it opens and rolls back, in order;
 *   - the audit read by transaction id finds an entry with a rehearsal id and reads in pages.
 */
class PracticeLedgerTest extends TestCase
{
    private function fakeWitness(): TransactionWitness
    {
        return new class implements TransactionWitness
        {
            public string $xid = '4294967401'; // above 2^32: the xmin is its low 32 bits (105)

            public ?string $closingXid = null;

            public string $status = 'aborted';

            public bool $failed = false;

            public array $writes = ['bills' => [2, 1, 0], 'audit_log' => [1, 0, 0]];

            public array $calls = [];

            public function supports(ConnectionInterface $c): bool
            {
                return true;
            }

            public function opened(ConnectionInterface $c): array
            {
                $this->calls[] = 'opened';

                return ['pid' => '7', 'xid' => $this->xid, 'began' => 't0'];
            }

            public function closing(ConnectionInterface $c): array
            {
                $this->calls[] = 'closing';
                if ($this->failed) {
                    throw new \RuntimeException('current transaction is aborted, commands ignored until end of transaction block');
                }

                return ['pid' => '7', 'xid' => $this->closingXid ?? $this->xid, 'began' => 't0', 'writes' => $this->writes];
            }

            public function status(ConnectionInterface $c, string $xid): ?string
            {
                $this->calls[] = 'status';

                return $this->status;
            }
        };
    }

    private function walkOnce(RehearsalLedger $l, int $level = 0): void
    {
        $c = DB::connection();
        $l->opened('pgsql', $c, $level);
        $l->closing('pgsql', $c);
        $l->closed('pgsql', $c);
    }

    public function test_an_aborted_rehearsal_that_stays_one_transaction_passes_and_its_writes_add_up(): void
    {
        $w = $this->fakeWitness();
        $l = new RehearsalLedger($w);
        $this->walkOnce($l);
        $this->walkOnce($l);
        $l->statement('select * from bills where id = ?', false);
        $l->statement('insert into bills (id) values (?)', true);
        $r = $l->report();
        $this->assertSame([], $r['faults']);
        $this->assertSame([2, 2], [$r['witnessed'], $r['aborted']]);
        $this->assertSame(['audit_log' => [2, 0, 0], 'bills' => [4, 2, 0]], $r['writes']);
        $this->assertSame([105 => true], $l->xmins());
    }

    public function test_each_fault_is_caught(): void
    {
        $w = $this->fakeWitness();
        $w->closingXid = '999';
        $l = new RehearsalLedger($w);
        $this->walkOnce($l);
        $this->assertStringContainsString('changed before its rollback', $l->report()['faults'][0]);

        $w = $this->fakeWitness();
        $w->status = 'committed';
        $l = new RehearsalLedger($w);
        $this->walkOnce($l);
        $this->assertStringContainsString('ended committed, not aborted', $l->report()['faults'][0]);

        $l = new RehearsalLedger($this->fakeWitness());
        $this->walkOnce($l, 1);
        $this->assertStringContainsString('did not open', $l->report()['faults'][0]);
        $this->assertSame(0, $l->report()['witnessed']);

        $l = new RehearsalLedger($this->fakeWitness());
        $l->statement('COMMIT', true);
        $l->statement('  update users set name = ? where id = ?', false);
        $l->statement('with x as (delete from bills returning id) select * from x', false);
        $l->statement('select 1', true);
        $l->statement('show statement_timeout', false);
        $this->assertCount(3, $l->report()['faults']);

        $l = new RehearsalLedger($this->fakeWitness());
        $l->opened('pgsql', DB::connection(), 0);
        $this->assertFalse($l->settled());
        $this->assertStringContainsString('never closed', $l->report()['faults'][0]);
    }

    public function test_a_failed_statement_inside_the_rehearsal_is_covered_by_the_aborted_status(): void
    {
        $w = $this->fakeWitness();
        $w->failed = true;
        $l = new RehearsalLedger($w);
        $this->walkOnce($l);
        $r = $l->report();
        $this->assertSame([], $r['faults']);
        $this->assertSame([1, 1, 1], [$r['witnessed'], $r['aborted'], $r['unread']]);
        $this->assertSame([], $r['writes']);
    }

    public function test_the_rehearsal_tells_the_ledger_of_each_transaction_in_order(): void
    {
        $w = $this->fakeWitness();
        $l = new RehearsalLedger($w);
        $level = DB::connection()->transactionLevel();
        Rehearsal::witness($l);
        try {
            app(Rehearsal::class)->run(fn () => DB::select('select 1'));
        } finally {
            Rehearsal::witness(null);
        }
        $this->assertSame(['opened', 'closing', 'status'], $w->calls);
        $r = $l->report();
        if ($level === 0) {
            $this->assertSame([], $r['faults']);
            $this->assertSame(1, $r['aborted']);
        } else {
            $this->assertStringContainsString('did not open', $r['faults'][0]);
        }
        $this->assertTrue($l->settled());
    }

    public function test_the_audit_read_by_transaction_id_reads_in_pages_and_finds_a_rehearsal_entry(): void
    {
        // sqlite has no xmin: a stand-in table with the same two columns the read takes.
        Schema::dropIfExists('audit_log');
        Schema::create('audit_log', function ($t) {
            $t->integer('seq')->primary();
            $t->string('xmin');
        });
        foreach (range(1, 9) as $seq) {
            DB::table('audit_log')->insert(['seq' => $seq, 'xmin' => (string) ($seq === 7 ? 105 : 1000 + $seq)]);
        }
        try {
            $seen = app(PracticeProver::class)->auditBetween(3, 9, [105 => true], 2);
            $this->assertSame(['read' => 6, 'rehearsal' => [7]], $seen);
            $this->assertSame(['read' => 0, 'rehearsal' => []], app(PracticeProver::class)->auditBetween(9, 9, [105 => true]));
        } finally {
            Schema::dropIfExists('audit_log');
        }
    }
}
