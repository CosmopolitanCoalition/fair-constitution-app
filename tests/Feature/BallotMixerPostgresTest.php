<?php

namespace Tests\Feature;

use App\Domain\Ballots\BallotBox;
use App\Models\Election;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Concerns\BallotStore;
use Tests\TestCase;

/**
 * W-0757 on PostgreSQL: during an open election no query pairs a voter record with a ballot by the
 * order of writing or by the position of a row. PostgreSQL shows the place (ctid) and the
 * transaction (xmin) of each row, so the proof needs the real server.
 *
 * It makes a private database with a random name (cga_ballots_...), loads the full schema, and drops
 * it at the end. It never touches the database of the box. Opt in with RUN_BALLOT_PG_TESTS=1.
 */
class BallotMixerPostgresTest extends TestCase
{
    use BallotStore;

    private static ?string $database = null;

    private static array $admin = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('RUN_BALLOT_PG_TESTS') !== '1') {
            $this->markTestSkipped('The private PostgreSQL database of this proof needs RUN_BALLOT_PG_TESTS=1.');
        }
        self::$admin = array_replace(config('database.connections.pgsql'), ['database' => 'postgres', 'url' => null]);
        $new = self::$database === null;
        if ($new) {
            $name = 'cga_ballots_'.bin2hex(random_bytes(8));
            self::adminPdo()->exec('CREATE DATABASE '.$name.' TEMPLATE template0');
            self::$database = $name;
        }
        $own = array_replace(self::$admin, ['database' => self::$database]);
        DB::purge('pgsql');
        config(['database.connections.pgsql' => $own]);
        DB::setDefaultConnection('pgsql');
        $this->assertSame(self::$database, DB::selectOne('SELECT current_database() AS n')->n);
        if ($new) {
            $load = new Process(['psql', '-X', '-q', '-v', 'ON_ERROR_STOP=1', '-h', $own['host'], '-p', (string) $own['port'], '-U', $own['username'],
                '-d', self::$database, '-f', base_path('database/schema/pgsql-schema.sql')], null, ['PGPASSWORD' => $own['password']]);
            $load->setTimeout(300)->run();
            $this->assertTrue($load->isSuccessful(), $load->getErrorOutput());
            Artisan::call('migrate', ['--database' => 'pgsql', '--force' => true]);
        }
    }

    private static function adminPdo(): \PDO
    {
        $c = self::$admin;

        return new \PDO('pgsql:host='.$c['host'].';port='.$c['port'].';dbname=postgres', $c['username'], $c['password'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$database !== null) {
            if (! preg_match('/^cga_ballots_[a-f0-9]{16}$/D', self::$database)) {
                throw new \LogicException('Unsafe name of a private database.');
            }
            self::adminPdo()->exec('DROP DATABASE '.self::$database.' WITH (FORCE)');
            self::$database = null;
        }
        parent::tearDownAfterClass();
    }

    /** The pairs a query gives that name the right ballot of the voter. */
    private function right(string $sql, array $truth): int
    {
        return count(array_filter(DB::select($sql), fn ($r) => ($truth[$r->user_id] ?? null) === $r->ballot_hash));
    }

    public function test_no_query_pairs_a_voter_with_a_ballot_by_position_transaction_id_order_or_time(): void
    {
        [$election, $race, $ids] = $this->openRace(4);
        $box = app(BallotBox::class);
        $truth = [];
        $moved = [];
        for ($i = 0; $i < 95; $i++) {
            $voter = $this->ballotVoter();
            $truth[$voter->id] = $box->commit($voter, $race, array_slice([$ids[$i % 4], $ids[($i + 1) % 4], $ids[($i + 2) % 4]], 0, 1 + $i % 3))->ballotHash;
            // The mixer runs after each cast here, more often than on a box.
            if (($n = $box->mix()['mixed']) > 0) {
                $moved[] = $n;
            }
        }
        $this->assertSame([20, 20, 20], $moved);
        $this->assertSame([95, 60, 35], [DB::table('ballot_envelopes')->count(), DB::table('ballots')->count(), DB::table('ballot_pool')->count()]);

        // 1. The transaction. No ballot row was written in the transaction of a voter record.
        $byTransaction = 'SELECT e.user_id, b.ballot_hash FROM ballot_envelopes e JOIN ballots b ON b.xmin = e.xmin';
        $this->assertSame([], DB::select($byTransaction));
        // The ballots of one transaction are a group of twenty or more, with one hour.
        foreach (DB::select('SELECT xmin::text AS x, count(*) AS n, count(DISTINCT cast_bucket) AS hours FROM ballots GROUP BY xmin::text') as $group) {
            $this->assertGreaterThanOrEqual(BallotBox::SMALLEST_CROWD, (int) $group->n);
            $this->assertSame(1, (int) $group->hours);
        }

        // 2. The order: position, transaction then position, and id. A chance pairing gives about one right
        //    pair. Twelve or more by chance has a probability below one in a hundred million.
        $byOrder = fn (string $ballots) => "SELECT e.user_id, b.ballot_hash FROM (SELECT user_id, row_number() OVER (ORDER BY committed_at, ctid) AS n FROM ballot_envelopes) e
            JOIN (SELECT ballot_hash, row_number() OVER (ORDER BY {$ballots}) AS n FROM ballots) b ON b.n = e.n";
        foreach (['ctid', 'xmin::text::bigint, ctid', 'id', 'cast_bucket, ctid'] as $order) {
            $this->assertLessThan(12, $this->right($byOrder($order), $truth), 'The order '.$order.' pairs voters with ballots.');
        }
        // Inside a group the ballots lie in the order of their fingerprints, which the cast does not choose.
        $rows = DB::select('SELECT xmin::text AS x, ballot_hash FROM ballots ORDER BY xmin::text::bigint, ctid');
        foreach (collect($rows)->groupBy('x') as $group) {
            $lie = $group->pluck('ballot_hash')->all();
            $sorted = $lie;
            sort($sorted, SORT_STRING);
            $this->assertSame($sorted, $lie);
        }

        // 3. The waiting row is written with the voter record. It shows no fingerprint, no salt and no size.
        $waits = DB::select('SELECT e.user_id, p.* FROM ballot_envelopes e JOIN ballot_pool p ON p.xmin = e.xmin');
        $this->assertCount(35, $waits, 'The control: the pairing by transaction works where rows share one.');
        $text = (string) json_encode(array_map(fn ($w) => [$w->id, $w->sealed, $w->seek], $waits));
        foreach ($truth as $hash) {
            $this->assertStringNotContainsString($hash, $text);
        }
        foreach ($ids as $id) {
            $this->assertStringNotContainsString($id, $text);
        }
        $this->assertCount(1, array_unique(array_map(fn ($w) => strlen($w->sealed), $waits)));

        // 4. The close: every ballot is in the ballot table in hash order, and the count holds them all.
        $election->forceFill(['status' => Election::STATUS_VOTING_CLOSED])->save();
        $this->assertSame(35, $box->drain($race->fresh()));
        $this->assertSame([], DB::select($byTransaction));
        $all = array_values($truth);
        sort($all, SORT_STRING);
        $this->assertSame($all, $box->hashesForCount($race));

        // The control: a ballot row written at the cast, as before this change, is paired at once.
        DB::transaction(function () use ($race, $truth) {
            $user = $this->ballotVoter();
            DB::table('ballot_envelopes')->insert(['id' => (string) Str::uuid(), 'race_id' => $race->id, 'user_id' => $user->id, 'kind' => 'ranked', 'committed_at' => now()]);
            $row = (array) DB::table('ballots')->first();
            DB::table('ballots')->insert(['id' => (string) Str::uuid(), 'ballot_hash' => str_repeat('e', 64)] + $row);
        });
        $this->assertCount(1, DB::select($byTransaction));
    }

    public function test_two_mixers_at_once_never_move_a_ballot_twice(): void
    {
        [, $race, $ids] = $this->openRace();
        for ($i = 0; $i < 40; $i++) {
            app(BallotBox::class)->commit($this->ballotVoter(), $race, [$ids[$i % 3]]);
        }
        $env = ['DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => self::$database, 'APP_KEY' => (string) config('app.key'), 'CACHE_STORE' => 'array'];
        $runs = [];
        foreach ([1, 2] as $n) {
            $p = new Process(['php', 'artisan', 'ballots:mix'], base_path(), $env);
            $p->start();
            $runs[] = $p;
        }
        foreach ($runs as $p) {
            $p->wait();
            $this->assertTrue($p->isSuccessful(), $p->getErrorOutput().$p->getOutput());
        }
        $this->assertSame([20, 20], [DB::table('ballots')->where('race_id', $race->id)->count(), DB::table('ballot_pool')->where('race_id', $race->id)->count()]);
    }
}
