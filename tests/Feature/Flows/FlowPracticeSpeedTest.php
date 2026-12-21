<?php

namespace Tests\Feature\Flows;

use App\Domain\Forms\FormRegistry;
use App\Models\User;
use App\Services\Flows\Practice\RehearsalScan;
use App\Services\Flows\Practice\Scenarios;
use Illuminate\Hashing\BcryptHasher;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Flows\Concerns\CivicFlowFixture;
use Tests\TestCase;

/**
 * Lane GF2b: the speed of practice, and what it must never cost.
 *
 *   - a kept read answers exactly what a fresh read answers, with fewer sample worlds built: the
 *     chamber walk builds 2 worlds, not 5 (one for the three read screens before the vote, one
 *     for the vote, which also answers the result screen);
 *   - an act is never answered from a kept value: every act builds its world and runs the engine;
 *   - a kept read belongs to one run and one world: another person, another answer the read uses,
 *     or an emptied cache reads fresh;
 *   - nothing stays in any table and the audit chain head does not move;
 *   - the scan of a form's code is kept while no file it read has changed;
 *   - the timings of the bench are printed (relative numbers: the bench is sqlite with a cheap hash).
 *
 * Runs on the sqlite fixture connection (Concerns/CivicFlowFixture).
 */
class FlowPracticeSpeedTest extends TestCase
{
    use CivicFlowFixture;

    private const C = '/api/flows/chamber-vote';

    private const P = '?mode=practice';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCivic(['matrix_identities', 'social_profiles', 'legislature_sessions', 'session_attendance', 'bills', 'bill_versions', 'motions',
            'chamber_votes', 'chamber_vote_tallies', 'vote_casts', 'cases', 'case_parties', 'case_filings', 'panels', 'panel_judges', 'verdicts']);
        $this->publishTraining('F-LEG-004');
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    private static function say(string $line): void
    {
        fwrite(STDERR, "\n[practice speed] ".$line);
    }

    /** A value with every id and time replaced, so two builds of the same sample world compare equal. */
    private static function plain(mixed $v): mixed
    {
        return json_decode((string) preg_replace(['/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/', '/\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}[^"]*/'],
            ['ID', 'TIME'], (string) json_encode($v)), true);
    }

    /**
     * The chamber walk to the result screen.
     *
     * @return array{reads: array<string, array>, act: array, ms: array<string, int>, builds: int}
     */
    private function chamberWalk(User $who): array
    {
        $this->actingAs($who);
        $builds = Scenarios::$builds;
        $ms = [];
        $timed = function (string $name, \Closure $fn) use (&$ms) {
            $t = microtime(true);
            $out = $fn();
            $ms[$name] = (int) round((microtime(true) - $t) * 1000);

            return $out;
        };
        $read = fn (string $step) => $timed('read '.$step, fn () => $this->getJson(self::C.'/steps/'.$step.self::P)->assertOk()->json());
        $next = fn (string $from) => $this->postJson(self::C.'/next'.self::P, ['from' => $from])->assertOk();
        $reads = [];
        foreach (['floor', 'quorum', 'threshold'] as $step) {
            $reads[$step] = $read($step);
            $next($step);
        }
        $this->putJson(self::C.'/answer'.self::P, ['step' => 'branch', 'answer' => ['value' => 'pass']])->assertOk();
        $next('branch');
        $this->putJson(self::C.'/answer'.self::P, ['step' => 'value', 'answer' => ['value' => 'yes']])->assertOk();
        $next('value');
        $next('why');
        $act = $timed('act cast', fn () => $this->postJson(self::C.'/acts/cast'.self::P)->assertOk()->json('act'));
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $next('cast');
        $reads['result'] = $read('result');

        return ['reads' => $reads, 'act' => $act, 'ms' => $ms, 'builds' => Scenarios::$builds - $builds];
    }

    public function test_kept_reads_answer_what_fresh_reads_answer_with_fewer_worlds_built_and_nothing_stays(): void
    {
        // The two walks show the closing time of the vote to the minute. The clock holds, so a
        // walk that starts in the next minute does not differ (seen on the bench: 03:05 and 03:06).
        $this->freezeTime();
        $head = $this->chainHead();
        $ann = $this->person('Ann');
        $bo = $this->person('Ann');
        $before = $this->everything();

        config(['flows.practice.keep_reads' => false]);
        $fresh = $this->chamberWalk($ann);
        config(['flows.practice.keep_reads' => true]);
        $kept = $this->chamberWalk($bo);

        $this->assertSame(5, $fresh['builds'], 'Without kept reads every read and the act build the world.');
        $this->assertSame(2, $kept['builds'], 'With kept reads: one world for the read screens before the vote, one for the vote.');
        $this->assertSame(self::plain($fresh['reads']), self::plain($kept['reads']), 'A kept read answers what a fresh read answers.');
        $this->assertSame(self::plain(array_diff_key($fresh['act'], ['at' => 1])), self::plain(array_diff_key($kept['act'], ['at' => 1])));
        foreach ($kept['reads'] as $step => $r) {
            $this->assertTrue($r['practice'], $step);
        }
        $this->assertSame('adopted', $kept['reads']['result']['outcome'], json_encode($kept['reads']['result']));
        $this->assertSame(['yes' => 3, 'no' => 1, 'abstain' => 0], $this->line($kept['reads']['result'], 'leg_r_tally')['args']);

        $this->assertSame($before, $this->everything(), 'Kept reads leave no row.');
        $this->assertSame($head, $this->chainHead(), 'Kept reads leave no audit entry.');
        $this->assertSame([], $this->reported);

        self::say('chamber walk, every read fresh: '.json_encode($fresh['ms']).' total '.array_sum($fresh['ms']).' ms, '.$fresh['builds'].' worlds');
        self::say('chamber walk, kept reads:       '.json_encode($kept['ms']).' total '.array_sum($kept['ms']).' ms, '.$kept['builds'].' worlds');
    }

    public function test_an_act_always_runs_and_a_kept_read_belongs_to_one_run_and_one_world(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $floor = fn () => $this->getJson(self::C.'/steps/floor'.self::P)->assertOk()->json();
        $n = Scenarios::$builds;
        $first = $floor();
        $this->assertSame(1, Scenarios::$builds - $n);
        $this->assertSame($first, $floor(), 'The same world: the kept answer.');
        $this->assertSame(1, Scenarios::$builds - $n);

        // An answer the read uses changes the key: the other bill is read fresh.
        $this->putJson(self::C.'/answer'.self::P, ['step' => 'branch', 'answer' => ['value' => 'quorum']])->assertOk();
        $short = $floor();
        $this->assertSame(2, Scenarios::$builds - $n);
        $this->assertSame('Sample bill on the town clock', $this->line($short, 'leg_floor_bill')['args']['title']);
        $this->putJson(self::C.'/answer'.self::P, ['step' => 'branch', 'answer' => ['value' => 'pass']])->assertOk();
        $this->assertSame('Sample bill on the town garden', $this->line($floor(), 'leg_floor_bill')['args']['title']);
        $this->assertSame(3, Scenarios::$builds - $n, 'An answer the read uses is part of the key, also when it names the first bill again.');
        $floor();
        $this->assertSame(3, Scenarios::$builds - $n);

        // An act is never answered from a kept value: each one builds its world and files through the engine.
        $this->putJson(self::C.'/answer'.self::P, ['step' => 'value', 'answer' => ['value' => 'yes']])->assertOk();
        $chain = DB::table('audit_log')->count();
        foreach ([4, 5] as $want) {
            $act = $this->postJson(self::C.'/acts/cast'.self::P)->assertOk()->json('act');
            $this->assertSame('accepted', $act['status'], $this->told($act));
            $this->assertSame($want, Scenarios::$builds - $n);
        }
        $this->assertSame($chain, DB::table('audit_log')->count());
        // The result screen was answered by the act's own rehearsal.
        $result = $this->getJson(self::C.'/steps/result'.self::P)->assertOk()->json();
        $this->assertSame(5, Scenarios::$builds - $n);
        $this->assertSame('adopted', $result['outcome'], json_encode($result));
        // A screen before the act still reads the world before the act: the vote is open there.
        $this->assertSame(self::plain($first), self::plain($floor()));
        $this->assertSame(5, Scenarios::$builds - $n);

        // Another person has another run: nothing kept is theirs.
        $this->actingAs($this->person('Bo'));
        $floor();
        $this->assertSame(6, Scenarios::$builds - $n);

        // The kept answers live in the cache only: emptied, the read builds again.
        Cache::flush();
        $floor();
        $this->assertSame(7, Scenarios::$builds - $n);
    }

    public function test_the_scan_of_a_form_is_kept_while_its_files_are_unchanged(): void
    {
        $class = FormRegistry::handlerFor(FormRegistry::canonical('F-LEG-004'));
        $key = 'flow-practice-scan:'.md5($class.'|'.RehearsalScan::DEPTH.'|'.app_path());
        $t = microtime(true);
        $scanned = (new RehearsalScan)->form('F-LEG-004');
        $cold = (microtime(true) - $t) * 1000;
        $kept = Cache::get($key);
        $this->assertIsArray($kept);
        $this->assertSame($scanned, $kept['hits']);
        $this->assertGreaterThan(5, count($kept['files']), 'The kept result names every file the scan read.');
        $t = microtime(true);
        $this->assertSame($scanned, (new RehearsalScan)->form('F-LEG-004'));
        $warm = (microtime(true) - $t) * 1000;

        // The kept result is what a later scan answers ...
        Cache::put($key, ['hits' => ['marker'], 'files' => $kept['files']], 60);
        $this->assertSame(['marker'], (new RehearsalScan)->form('F-LEG-004'));
        // ... until one file it read has changed: then the code is read again.
        $files = $kept['files'];
        $files[array_key_first($files)] = '0:0';
        Cache::put($key, ['hits' => ['marker'], 'files' => $files], 60);
        $this->assertSame($scanned, (new RehearsalScan)->form('F-LEG-004'));

        self::say(sprintf('scan of F-LEG-004: %.1f ms read from the code (%d files), %.1f ms from the kept result', $cold, count($kept['files']), $warm));
    }

    public function test_the_bench_prints_what_one_sample_person_cost_before(): void
    {
        // Before this lane each sample person was given a hash of a random password. The bench
        // hashes with 4 rounds; a box hashes with its own setting (12 unless it was changed).
        $cost = [];
        foreach ([4, 12] as $rounds) {
            $t = microtime(true);
            (new BcryptHasher(['rounds' => $rounds]))->make('sample');
            $cost[$rounds] = (microtime(true) - $t) * 1000;
        }
        self::say(sprintf('one password hash: %.1f ms at 4 rounds (bench), %.1f ms at 12 rounds (a box default); the sample worlds have 1, 3, 4, 4 and 10 sample people', $cost[4], $cost[12]));
        $this->assertSame(Scenarios::NO_SIGN_IN, '!practice: a sample person does not sign in');
        $this->assertFalse(password_get_info(Scenarios::NO_SIGN_IN)['algo'] !== null, 'The password text of a sample person is no hash.');
    }
}
