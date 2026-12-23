<?php

namespace Tests\Feature;

use App\Domain\Ballots\BallotBox;
use App\Domain\Ballots\BallotCrypto;
use App\Domain\Engine\ConstitutionalViolation;
use App\Jobs\Clocks\AdvanceElectionPhaseJob;
use App\Models\Election;
use App\Models\ElectionRace;
use App\Services\ElectionLifecycleService;
use App\Services\Federation\BallotKeyRewrapService;
use App\Services\Federation\BallotRewrapFailed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Concerns\BallotStore;
use Tests\TestCase;

/**
 * W-0762 (operator ruling 2026-12-23: the box alone holds the ballot key). A cast closes a ballot
 * with the public half of the election key. That half opens nothing. Only the count, the daily
 * preview and the mixer open a ballot, with the half that stays wrapped on the box.
 */
class BallotKeyHalvesTest extends TestCase
{
    use BallotStore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ballotStore(['election_ballot_key_rewraps']);
    }

    private function box(): BallotBox
    {
        return app(BallotBox::class);
    }

    private function read(ElectionRace $race): array
    {
        return iterator_to_array($this->box()->decryptForCount($race), false);
    }

    public function test_a_cast_works_with_no_key_that_opens_a_ballot(): void
    {
        [$election, $race, $ids] = $this->openRace();
        $wrapped = (string) $election->ballot_key_wrapped;
        $public = (string) $election->ballot_public_key;
        $appKey = (string) config('app.key');
        $this->assertNotSame('', $wrapped);
        $this->assertNotSame('', $public);

        // The wrapped half is gone from the database and the application key is another one: nothing here can open a ballot.
        DB::table('elections')->update(['ballot_key_wrapped' => null]);
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $receipt = $this->box()->commit($this->ballotVoter(), $race->fresh(), [$ids[1], $ids[0]]);
        $this->assertTrue($receipt->verifies([$ids[1], $ids[0]]));
        $this->assertNull(DB::table('elections')->value('ballot_key_wrapped'), 'A cast makes no key.');
        try {
            $this->read($race->fresh());
            $this->fail('Without the wrapped half no ballot opens.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('no wrapped ballot key', $e->getMessage());
        }

        // The public half does not open what it closed.
        $sealed = (string) DB::table('ballot_pool')->value('sealed');
        $this->assertStringStartsWith('pk1:', $sealed);
        try {
            BallotCrypto::openWaiting($sealed, base64_decode($public));
            $this->fail('The public half must not open a ballot.');
        } catch (RuntimeException) {
        }

        // The box puts its half back: the count reads the ballot.
        config(['app.key' => $appKey]);
        DB::table('elections')->update(['ballot_key_wrapped' => $wrapped]);
        $this->assertSame([[$ids[1], $ids[0]]], $this->read($race->fresh()));
        DB::table('elections')->update(['status' => Election::STATUS_VOTING_CLOSED]);
        $this->assertSame(1, $this->box()->drain($race->fresh()));
        $this->assertStringStartsWith('pk1:', (string) DB::table('ballots')->value('payload_encrypted'), 'The ballot row is closed with the public half too.');
        $this->assertSame([[$ids[1], $ids[0]]], $this->read($race->fresh()));
    }

    public function test_the_code_of_a_cast_names_no_opening_key(): void
    {
        $lines = file((new \ReflectionClass(BallotBox::class))->getFileName());
        foreach (['commit', 'commitForEngine', 'write', 'commitReferendumForEngine', 'putInPool', 'closingKey'] as $method) {
            $m = new \ReflectionMethod(BallotBox::class, $method);
            $code = implode('', array_slice($lines, $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1));
            foreach (['ballot_key_wrapped', 'unwrapDataKey', 'openingKey', 'ensureElectionKey', 'generateDataKey', 'kek(', 'opened(', 'decrypt'] as $word) {
                $this->assertStringNotContainsString($word, $code, "BallotBox::{$method} names {$word}.");
            }
        }
    }

    public function test_an_open_election_with_no_public_half_takes_no_ballot_until_the_minute_run_makes_it(): void
    {
        [, $race, $ids] = $this->openRace();
        DB::table('elections')->update(['ballot_public_key' => null, 'ballot_key_wrapped' => null]);
        DB::table('audit_log')->delete();
        try {
            $this->box()->commit($this->ballotVoter(), $race->fresh(), [$ids[0]]);
            $this->fail('No ballot is taken before the key is there.');
        } catch (ConstitutionalViolation $e) {
            $this->assertStringContainsString('Try again in one minute', $e->getMessage());
        }
        $this->assertSame([0, 0, 0], [DB::table('ballot_envelopes')->count(), DB::table('ballot_pool')->count(), DB::table('audit_log')->count()], 'Nothing is written: the person can vote a minute later.');

        $this->artisan('ballots:mix')->assertSuccessful();
        $this->assertSame(1, DB::table('audit_log')->where('event', 'election.ballot_key_generated')->count());
        $this->box()->commit($this->ballotVoter(), $race->fresh(), [$ids[0]]);
        $this->assertSame([[$ids[0]]], $this->read($race->fresh()));
        $before = DB::table('elections')->first(['ballot_key_wrapped', 'ballot_public_key']);
        $this->artisan('ballots:mix')->assertSuccessful();
        $this->assertEquals($before, DB::table('elections')->first(['ballot_key_wrapped', 'ballot_public_key']), 'A key pair is made once.');
    }

    public function test_an_election_that_was_open_before_the_change_keeps_its_key_and_its_ballots(): void
    {
        [$election, $race, $ids] = $this->openRace();
        // A ballot row as the box wrote it before: a secretbox under the key itself.
        $key = BallotCrypto::unwrapDataKey((string) $election->ballot_key_wrapped, BallotCrypto::kekFromAppKey((string) config('app.key')));
        $canonical = BallotCrypto::canonicalRankings([$ids[2]]);
        $salt = BallotCrypto::newSaltHex();
        DB::table('ballots')->insert(['id' => (string) Str::uuid(), 'race_id' => $race->id, 'kind' => 'ranked', 'payload_encrypted' => BallotCrypto::encryptCanonical($canonical, $key),
            'salt' => $salt, 'ballot_hash' => BallotCrypto::commitmentHash($salt, $canonical), 'cast_bucket' => now()->startOfHour(), 'counted' => false]);
        DB::table('elections')->update(['ballot_public_key' => null]);

        $this->assertSame(1, $this->box()->openVotes());
        $this->assertSame((string) $election->ballot_key_wrapped, (string) DB::table('elections')->value('ballot_key_wrapped'), 'The key stays the same.');
        $this->box()->commit($this->ballotVoter(), $race->fresh(), [$ids[0], $ids[1]]);
        $this->assertEqualsCanonicalizing([[$ids[2]], [$ids[0], $ids[1]]], $this->read($race->fresh()));
    }

    public function test_the_step_that_opens_the_vote_makes_the_key_pair(): void
    {
        [$election] = $this->openRace();
        DB::table('elections')->update(['status' => Election::STATUS_FINALIST_CUTOFF, 'ballot_public_key' => null, 'ballot_key_wrapped' => null]);
        (new AdvanceElectionPhaseJob(electionId: (string) $election->id, step: 'ranked_open'))->handle(app(ElectionLifecycleService::class));
        $row = DB::table('elections')->first();
        $this->assertSame(Election::STATUS_RANKED_OPEN, $row->status);
        $key = BallotCrypto::unwrapDataKey((string) $row->ballot_key_wrapped, BallotCrypto::kekFromAppKey((string) config('app.key')));
        $this->assertSame(BallotCrypto::publicKeyOf($key), $row->ballot_public_key);
    }

    public function test_a_changed_public_half_stops_the_count(): void
    {
        [, $race, $ids] = $this->openRace();
        $this->box()->commit($this->ballotVoter(), $race, [$ids[0]]);
        DB::table('elections')->update(['ballot_public_key' => BallotCrypto::publicKeyOf(BallotCrypto::generateDataKey())]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('do not match');
        $this->read($race->fresh());
    }

    public function test_a_key_with_any_one_bit_changed_is_another_key(): void
    {
        [$election, $race, $ids] = $this->openRace();
        $this->box()->commit($this->ballotVoter(), $race, [$ids[0]]);
        $key = BallotCrypto::unwrapDataKey((string) $election->ballot_key_wrapped, BallotCrypto::kekFromAppKey((string) config('app.key')));
        $sealed = (string) DB::table('ballot_pool')->value('sealed');
        BallotCrypto::openWaiting($sealed, $key);
        for ($bit = 0; $bit < 256; $bit++) {
            $other = $key;
            $other[$bit >> 3] = chr(ord($other[$bit >> 3]) ^ (1 << ($bit & 7)));
            $this->assertNotSame(BallotCrypto::publicKeyOf($key), BallotCrypto::publicKeyOf($other), "Bit {$bit} of the key does not count.");
            try {
                BallotCrypto::openWaiting($sealed, $other);
                $this->fail("A key with bit {$bit} changed opened a ballot.");
            } catch (RuntimeException) {
            }
        }
    }

    public function test_a_box_that_takes_over_an_election_makes_the_public_half_from_the_proven_key(): void
    {
        [$election, $race, $ids] = $this->openRace();
        $this->box()->commit($this->ballotVoter(), $race, [$ids[0]]);
        $key = BallotCrypto::unwrapDataKey((string) $election->ballot_key_wrapped, BallotCrypto::kekFromAppKey((string) config('app.key')));
        // The copied election row carries neither half (config cga.mesh_copy).
        $this->assertSame(['ballot_key_wrapped', 'ballot_public_key'], config('cga.mesh_copy.tables.elections.except'));
        DB::table('elections')->update(['ballot_key_wrapped' => null, 'ballot_public_key' => null]);

        try {
            app(BallotKeyRewrapService::class)->adopt($election->fresh(), BallotCrypto::generateDataKey());
            $this->fail('A key that opens no ballot is refused.');
        } catch (BallotRewrapFailed) {
        }
        $this->assertNull(DB::table('elections')->value('ballot_public_key'), 'A refused key leaves no public half, so no ballot is closed with it.');

        app(BallotKeyRewrapService::class)->adopt($election->fresh(), $key);
        $this->assertSame(BallotCrypto::publicKeyOf($key), DB::table('elections')->value('ballot_public_key'));
        $this->box()->commit($this->ballotVoter(), $race->fresh(), [$ids[1]]);
        $this->assertCount(2, $this->read($race->fresh()));
    }
}
