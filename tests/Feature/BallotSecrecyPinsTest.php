<?php

namespace Tests\Feature;

use App\Domain\Ballots\BallotBox;
use App\Domain\Ballots\BallotCrypto;
use App\Domain\Ballots\BallotReceipt;
use App\Domain\Ballots\ReceiptFlash;
use App\Domain\Counting\BallotSet;
use App\Domain\Counting\CountInput;
use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Jobs\PublishBallotHashesJob;
use App\Models\AuditEntry;
use App\Models\Ballot;
use App\Models\Election;
use App\Models\ElectionRace;
use App\Models\ReferendumQuestion;
use App\Models\User;
use App\Services\AuditService;
use App\Services\TabulationRecorder;
use App\Services\VoteCountingService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0689, lane ballot-review: the pins of the ballot scheme that hold today.
 *
 * This file prepares the review of the ballot scheme by a named reviewer. Each test pins one
 * property that the code keeps today, on the sqlite fixture connection. The properties that
 * do not hold are not pinned here. They travel to the desk as findings, one work row each.
 *
 * ENTRY_POINTS below is the list of every door of the ballot scheme: the routes, the commands,
 * the jobs and the services that write, read, count or move a ballot or its key. The first test
 * checks that each door still exists, so a renamed or new door is seen.
 *
 * The election tables are made by hand with the columns the ballot path reads. The form engine,
 * the ballot handler, the ballot box, the tabulation recorder and the counting core are the real
 * ones. The audit chain needs PostgreSQL, so its append writes one plain row here, and the role
 * derivation reads the residency rows of the fixture.
 */
class BallotSecrecyPinsTest extends TestCase
{
    /**
     * Every door of the ballot scheme. kind: route (name, method, auth), command (name) or
     * class (a job or service that touches ballots or the ballot key without a route of its own).
     * 'holds' says what passes through the door.
     */
    private const ENTRY_POINTS = [
        ['kind' => 'route', 'name' => 'elections.ballots.store', 'method' => 'POST', 'auth' => true, 'holds' => 'a ranked ballot (F-IND-007), receipt hash flashed closed'],
        ['kind' => 'route', 'name' => 'elections.referendum-ballots.store', 'method' => 'POST', 'auth' => true, 'holds' => 'a referendum ballot (F-IND-008), receipt hash flashed closed'],
        ['kind' => 'route', 'name' => 'elections.ranked-ballot', 'method' => 'GET', 'auth' => true, 'holds' => 'the ballot page, the daily first-preference projection, the one-shot receipt hash'],
        ['kind' => 'route', 'name' => 'receipt-check', 'method' => 'POST', 'auth' => false, 'holds' => 'a hash lookup: found, hour bucket, counted'],
        ['kind' => 'route', 'name' => 'elections.approvals.store', 'method' => 'POST', 'auth' => true, 'holds' => 'an approval on the open ballot (voter-linked row, owner-scoped)'],
        ['kind' => 'route', 'name' => 'elections.approvals.destroy', 'method' => 'DELETE', 'auth' => true, 'holds' => 'revoking an approval on the open ballot'],
        ['kind' => 'route', 'name' => 'assistant-ballot-cards.open', 'method' => 'POST', 'auth' => true, 'holds' => 'the ballot cards of the person, with the sealed ranking opened for the owner'],
        ['kind' => 'route', 'name' => 'assistant-ballot-cards.approve', 'method' => 'POST', 'auth' => true, 'holds' => 'a ballot cast by the assistant for the person, receipt hash alone in the answer'],
        ['kind' => 'route', 'name' => 'assistant-ballot-cards.refuse', 'method' => 'POST', 'auth' => true, 'holds' => 'a refused ballot card, the seal destroyed'],
        ['kind' => 'route', 'name' => 'workspace.overlay.decide', 'method' => 'POST', 'auth' => true, 'holds' => 'the general approval card, which destroys a ballot seal and casts nothing'],
        ['kind' => 'route', 'name' => 'workspace.overlay.decide.passkey', 'method' => 'POST', 'auth' => true, 'holds' => 'the general approval card approved with a passkey (work row W-1080), which destroys a ballot seal and casts nothing'],
        ['kind' => 'route', 'name' => 'node.assistant.chat', 'method' => 'POST', 'auth' => true, 'holds' => 'a ranking stated in words, kept only under the card seal'],
        ['kind' => 'route', 'name' => 'system.audit-chain', 'method' => 'GET', 'auth' => true, 'holds' => 'the chain viewer: time, event and refusal text of every entry, how an act was confirmed (never for a ballot), no actor, no other payload'],
        ['kind' => 'command', 'name' => 'engine:file', 'holds' => 'any form, ballots included, filed as any person named by a shell holder; the participation record of a ballot says the command line made it'],
        ['kind' => 'command', 'name' => 'ballot:receipt', 'holds' => 'a local commitment or a receipt check, no database'],
        ['kind' => 'command', 'name' => 'elections:receipt-check', 'holds' => 'the console twin of the hash lookup'],
        ['kind' => 'command', 'name' => 'ballots:mix', 'holds' => 'moves waiting ballots into the ballot table in groups of twenty or more; prints counts only'],
        ['kind' => 'command', 'name' => 'assistant:ballot-cards-sweep', 'holds' => 'destroys the seals of late ballot cards'],
        ['kind' => 'class', 'name' => \App\Domain\Ballots\BallotBox::class, 'holds' => 'the only writer of ballots and envelopes, the only decrypter'],
        ['kind' => 'class', 'name' => \App\Jobs\PublishBallotHashesJob::class, 'holds' => 'reorders the ballot heap at close and publishes the sorted hash list'],
        ['kind' => 'class', 'name' => \App\Jobs\Elections\TabulateElectionJob::class, 'holds' => 'starts publication and the count per race, tallies referendums'],
        ['kind' => 'class', 'name' => \App\Jobs\Elections\TabulateRaceJob::class, 'holds' => 'decrypts and counts one race'],
        ['kind' => 'class', 'name' => \App\Jobs\Elections\RunCountbackJob::class, 'holds' => 'recounts a race to fill a vacancy'],
        ['kind' => 'class', 'name' => \App\Jobs\Elections\RankedStandingsRollupJob::class, 'holds' => 'decrypts open ballots once a day for the first-preference projection'],
        ['kind' => 'class', 'name' => \App\Services\Federation\BallotKeyRewrapService::class, 'holds' => 'adopts an election key on a new node, proves the count first'],
        ['kind' => 'class', 'name' => \App\Services\Federation\OperationalBundleService::class, 'holds' => 'moves raw election keys to a gaining node in a sealed box'],
        ['kind' => 'class', 'name' => \App\Services\Federation\FederationSyncService::class, 'holds' => 'ships the audit tail to peers: participation entries and published hashes, never ballots'],
    ];

    /** The log file of this test class. Every log line of a test lands here. */
    private string $log;

    protected function setUp(): void
    {
        parent::setUp();
        $this->log = sys_get_temp_dir().'/fc-ballot-pins-'.getmypid().'.log';
        @unlink($this->log);
        config(['logging.channels.testing.path' => $this->log, 'assistant.endpoint' => null, 'assistant.model' => null]);
        Log::forgetChannel('testing');
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }

        foreach (['approvals', 'ballots', 'ballot_envelopes', 'referendum_questions', 'candidacies', 'election_races', 'elections', 'legislature_district_jurisdictions',
            'legislature_type_b_panel_jurisdictions', 'residency_confirmations', 'jurisdictions', 'instance_settings', 'audit_log', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->boolean('is_operator')->default(false);
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_13_100000_conversation_role_usage_summary', '2026_12_12_140000_owned_credentials',
            '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_16_100000_create_assistant_memories',
            '2026_12_16_110000_create_assistant_refusals_table', '2026_12_22_100000_one_conversation_turns', '2026_12_22_110000_create_continue_records',
            '2026_12_22_120000_create_person_change_feed', '2026_12_22_140000_create_personal_drafts', '2026_12_23_160000_assistant_approvals_carry_a_seal'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->electionTables();

        // The audit chain is a PostgreSQL statement. Here an append writes one plain row, so a test can read what was recorded.
        $this->app->instance(AuditService::class, new class extends AuditService
        {
            public function append(string $module, string $event, array $payload, ?string $ref = null, ?string $actorId = null, ?string $jurisdictionId = null, bool $rejected = false, ?string $blockedReason = null): AuditEntry
            {
                $id = (string) Str::uuid();
                DB::table('audit_log')->insert(['id' => $id, 'module' => $module, 'event' => $event, 'payload' => json_encode($payload), 'ref' => $ref,
                    'actor_user_id' => $actorId, 'rejected' => $rejected, 'blocked_reason' => $blockedReason]);

                return (new AuditEntry)->forceFill(['id' => $id, 'module' => $module, 'event' => $event, 'rejected' => $rejected]);
            }
        });
        // Roles are derived from facts. Here a person with an active residency row is a resident and a voter.
        $this->app->bind(ResolvesRoles::class, fn () => new class implements ResolvesRoles
        {
            public function rolesFor(?User $user): array
            {
                if ($user === null) {
                    return [];
                }

                return DB::table('residency_confirmations')->where('user_id', $user->getKey())->where('is_active', true)->exists() ? ['R-01', 'R-03', 'R-04'] : ['R-01'];
            }
        });
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function tearDown(): void
    {
        @unlink($this->log);
        parent::tearDown();
    }

    /** The election tables, with the columns the ballot path, the count and the referendum box read. */
    private function electionTables(): void
    {
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->string('instance_class')->nullable();
            $t->text('hosted_node_types')->nullable();
            $t->text('node_scopes')->nullable();
            $t->uuid('mirror_of_server_id')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Test node', 'created_at' => now(), 'updated_at' => now()]);
        Schema::create('audit_log', function ($t) {
            $t->increments('seq');
            $t->uuid('id');
            $t->string('module');
            $t->string('event');
            $t->text('payload')->nullable();
            $t->string('ref')->nullable();
            $t->uuid('actor_user_id')->nullable();
            $t->boolean('rejected')->default(false);
            $t->text('blocked_reason')->nullable();
        });
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('slug')->nullable();
            $t->uuid('parent_id')->nullable();
            $t->integer('adm_level')->default(2);
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('residency_confirmations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id')->index();
            $t->uuid('jurisdiction_id');
            $t->boolean('is_active')->default(true);
            $t->integer('depth')->nullable();
            $t->timestampTz('confirmed_at')->nullable();
        });
        Schema::create('legislature_district_jurisdictions', function ($t) {
            $t->uuid('district_id');
            $t->uuid('jurisdiction_id');
        });
        Schema::create('legislature_type_b_panel_jurisdictions', function ($t) {
            $t->uuid('panel_id');
            $t->uuid('jurisdiction_id');
        });
        Schema::create('elections', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->index();
            $t->uuid('legislature_id')->nullable();
            $t->string('kind')->default('general');
            $t->string('status')->default('scheduled');
            $t->text('ballot_key_wrapped')->nullable();
            $t->string('ballot_public_key', 64)->nullable();
            $t->string('constitutional_version')->nullable();
            $t->timestampTz('ranked_closes_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('election_races', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('election_id')->index();
            $t->uuid('district_id')->nullable();
            $t->uuid('type_b_panel_id')->nullable();
            $t->uuid('jurisdiction_id');
            $t->string('seat_kind')->default('type_a');
            $t->integer('seats')->default(5);
            $t->integer('finalist_count')->default(15);
            $t->string('electorate_type')->default('residents');
            $t->integer('quota')->nullable();
            $t->integer('total_valid_ballots')->nullable();
            $t->string('status')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('candidacies', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('election_id');
            $t->uuid('race_id')->nullable()->index();
            $t->uuid('user_id');
            $t->string('status');
            $t->timestampTz('validated_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('referendum_questions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('election_id')->nullable();
            $t->uuid('jurisdiction_id')->nullable();
            $t->string('status')->default('scheduled');
            $t->text('question')->nullable();
            $t->integer('yes_count')->nullable();
            $t->integer('no_count')->nullable();
            $t->integer('eligible_population')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('ballot_envelopes', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('race_id')->nullable();
            $t->uuid('user_id');
            $t->string('kind');
            $t->uuid('referendum_question_id')->nullable();
            $t->timestampTz('committed_at')->nullable();
            $t->timestampTz('created_at')->nullable();
            $t->unique(['race_id', 'user_id', 'kind']);
        });
        Schema::create('ballots', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('race_id')->nullable();
            $t->string('kind');
            $t->uuid('referendum_question_id')->nullable();
            $t->text('payload_encrypted');
            $t->string('salt');
            $t->string('ballot_hash');
            $t->timestampTz('cast_bucket')->nullable();
            $t->boolean('counted')->default(false);
        });
        Schema::dropIfExists('ballot_pool');
        (require base_path('database/migrations/2027_01_30_132000_ballot_pool.php'))->up();
        Schema::create('approvals', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('election_id');
            $t->uuid('candidacy_id');
            $t->uuid('user_id');
            $t->timestampTz('created_at')->nullable();
            $t->timestampTz('revoked_at')->nullable();
        });
    }

    private function person(string $name): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => Str::lower(Str::random(10)).'@example.test', 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A place. Returns its id. */
    private function place(string $name): string
    {
        $id = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $id, 'name' => $name, 'slug' => Str::slug($name), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** A person who lives in the place and may vote there. */
    private function voter(string $name, string $place): User
    {
        $who = $this->person($name);
        DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $who->id, 'jurisdiction_id' => $place, 'is_active' => true, 'depth' => 0, 'confirmed_at' => now()]);

        return $who;
    }

    /**
     * One election in a place with one at-large race and some finalists.
     *
     * @return array{place: string, election: string, race: string, ids: list<string>}
     */
    private function election(int $candidates = 3, int $seats = 5): array
    {
        $place = $this->place('Pinville');
        $election = (string) Str::uuid();
        $race = (string) Str::uuid();
        DB::table('elections')->insert(['id' => $election, 'jurisdiction_id' => $place, 'status' => Election::STATUS_RANKED_OPEN, 'created_at' => now(), 'updated_at' => now()]);
        app(\App\Domain\Ballots\BallotBox::class)->ensureElectionKey(\App\Models\Election::query()->findOrFail($election)); // the opening step makes the key pair (W-0762)
        DB::table('election_races')->insert(['id' => $race, 'election_id' => $election, 'jurisdiction_id' => $place, 'seats' => $seats, 'created_at' => now(), 'updated_at' => now()]);
        $ids = [];
        for ($i = 0; $i < $candidates; $i++) {
            $id = (string) Str::uuid();
            DB::table('candidacies')->insert(['id' => $id, 'election_id' => $election, 'race_id' => $race, 'user_id' => $this->person('Standing '.$i)->id,
                'status' => 'finalist', 'validated_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            $ids[] = $id;
        }

        return ['place' => $place, 'election' => $election, 'race' => $race, 'ids' => $ids];
    }

    /** Cast a ranked ballot on the ballot page. Returns the receipt hash the page would show. */
    private function castOnPage(User $who, array $e, array $rankings): string
    {
        $this->actingAs($who)->post("/elections/{$e['election']}/races/{$e['race']}/ballots", ['rankings' => $rankings])->assertRedirect()->assertSessionHasNoErrors();
        $hash = ReceiptFlash::open(session()->get(ReceiptFlash::KEY));
        $this->assertNotNull($hash, 'The ballot page receives its one-shot receipt hash.');

        return (string) $hash;
    }

    /** The vote closes, the waiting ballots go into the ballot table, and the vote is open again for the rest of the test. */
    private function closeAndDrain(array $e, ElectionRace|ReferendumQuestion|null $of = null): void
    {
        DB::table('elections')->where('id', $e['election'])->update(['status' => Election::STATUS_VOTING_CLOSED]);
        app(BallotBox::class)->drain($of ?? ElectionRace::query()->findOrFail($e['race']));
        DB::table('elections')->where('id', $e['election'])->update(['status' => Election::STATUS_RANKED_OPEN]);
    }

    /** Every row of every table of the fixture, as table name => list of JSON rows. */
    private function allRows(): array
    {
        $out = [];
        foreach (DB::select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'") as $table) {
            $out[$table->name] = array_map(fn ($row) => (string) json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), DB::table($table->name)->get()->all());
        }

        return $out;
    }

    private function logText(): string
    {
        return is_file($this->log) ? (string) file_get_contents($this->log) : '';
    }

    public function test_every_door_of_the_ballot_scheme_is_listed_and_still_exists(): void
    {
        $routes = app('router')->getRoutes();
        $commands = array_keys(Artisan::all());
        foreach (self::ENTRY_POINTS as $door) {
            $this->assertNotSame('', $door['holds']);
            if ($door['kind'] === 'route') {
                $route = $routes->getByName($door['name']);
                $this->assertNotNull($route, "The route {$door['name']} exists.");
                $this->assertContains($door['method'], $route->methods(), "The route {$door['name']} answers {$door['method']}.");
                $this->assertSame($door['auth'], in_array('auth', $route->gatherMiddleware(), true), "The route {$door['name']} asks for a sign-in exactly when listed.");
            } elseif ($door['kind'] === 'command') {
                $this->assertContains($door['name'], $commands, "The command {$door['name']} exists.");
            } else {
                $this->assertTrue(class_exists($door['name']), "The class {$door['name']} exists.");
            }
        }
    }

    public function test_no_row_log_line_job_or_session_value_written_at_cast_time_joins_a_voter_and_a_ballot(): void
    {
        Queue::fake();
        $e = $this->election();
        $ann = $this->voter('Ann', $e['place']);
        $bo = $this->voter('Bo', $e['place']);
        Log::info('ballot pins: this line shows the log file is the one searched');

        $hashes = [
            $this->castOnPage($ann, $e, [$e['ids'][2], $e['ids'][0]]),
            $this->castOnPage($bo, $e, [$e['ids'][1], $e['ids'][2], $e['ids'][0]]),
        ];
        $session = (string) json_encode(session()->all(), JSON_UNESCAPED_SLASHES);

        // W-0757: during the vote no ballot row exists. Two closed rows wait, and no table holds a fingerprint.
        $this->assertSame([0, 2], [DB::table('ballots')->count(), DB::table('ballot_pool')->count()]);
        $during = $this->allRows();
        $this->closeAndDrain($e);
        $this->assertSame([2, 0], [DB::table('ballots')->count(), DB::table('ballot_pool')->count()]);

        // The per-ballot values: id, hash, salt and sealed payload of each ballot row.
        $ballotMarks = [];
        foreach (DB::table('ballots')->get() as $b) {
            array_push($ballotMarks, $b->id, $b->ballot_hash, $b->salt, $b->payload_encrypted);
        }
        $this->assertCount(8, $ballotMarks);
        $this->assertEqualsCanonicalizing($hashes, DB::table('ballots')->pluck('ballot_hash')->all(), 'The receipt hashes are the stored commitments.');

        // The per-voter values: the voter ids and the ids of their envelopes.
        $voterMarks = array_merge([$ann->id, $bo->id], DB::table('ballot_envelopes')->pluck('id')->all());
        $this->assertCount(4, $voterMarks);

        foreach ($during as $table => $rows) {
            foreach ($rows as $row) {
                foreach ($ballotMarks as $mark) {
                    $this->assertStringNotContainsString($mark, $row, "During the vote the table {$table} holds a value of a ballot.");
                }
                foreach ($table === 'ballot_pool' ? $voterMarks : [] as $mark) {
                    $this->assertStringNotContainsString($mark, $row, 'A waiting ballot holds a value of a voter.');
                }
            }
        }
        foreach ($this->allRows() as $table => $rows) {
            foreach ($rows as $row) {
                foreach ($ballotMarks as $mark) {
                    if ($table !== 'ballots') {
                        $this->assertStringNotContainsString($mark, $row, "The table {$table} holds a value of a ballot row.");
                    }
                }
                if ($table === 'ballots') {
                    foreach ($voterMarks as $mark) {
                        $this->assertStringNotContainsString($mark, $row, 'A ballot row holds a value of a voter.');
                    }
                }
                $holdsVoter = array_filter([$ann->id, $bo->id], fn ($id) => str_contains($row, $id)) !== [];
                if ($holdsVoter) {
                    foreach ($e['ids'] as $candidacy) {
                        $this->assertStringNotContainsString($candidacy, $row, "A row of {$table} that names a voter also names a person ranked.");
                    }
                }
            }
        }

        // The audit entry of each ballot names the person and records participation only.
        foreach ([$ann, $bo] as $who) {
            $payload = json_decode((string) DB::table('audit_log')->where('actor_user_id', $who->id)->where('event', 'ballot.committed')->value('payload'), true);
            $this->assertSame(['race_id', 'envelope_id'], array_keys($payload));
        }
        // Ruling voice-mark-public: how a ballot was confirmed is never kept and never shown. The engine writes no
        // mark for a ballot at any level, and the read gives nothing for a ballot record that holds one.
        foreach (\App\Domain\Engine\ConfirmedBy::BALLOT_FORMS as $form) {
            foreach (['screen', 'voice', 'voice_print', 'biometric'] as $level) {
                $this->assertNull(\App\Domain\Engine\ConfirmedBy::by($level, fn () => \App\Domain\Engine\ConfirmedBy::forFiling($form, true, true)), $form.' '.$level);
                $this->assertNull(\App\Domain\Engine\ConfirmedBy::of($level, $form, true), $form.' '.$level);
            }
        }
        $this->assertSame(['F-IND-007', 'F-IND-008'], \App\Domain\Engine\ConfirmedBy::BALLOT_FORMS);
        $this->assertSame(0, DB::table('audit_log')->where('payload', 'like', '%_confirmed_by%')->whereIn('ref', \App\Domain\Engine\ConfirmedBy::BALLOT_FORMS)->count());

        // No log line, no queued job and no session value holds a ballot value or a person ranked.
        $log = $this->logText();
        $this->assertStringContainsString('this line shows the log file is the one searched', $log);
        $jobs = '';
        foreach (Queue::pushedJobs() as $pushed) {
            foreach ($pushed as $entry) {
                $jobs .= (string) rescue(fn () => serialize($entry['job']), '', false);
            }
        }
        foreach (array_merge($ballotMarks, $e['ids']) as $mark) {
            $this->assertStringNotContainsString($mark, $log, 'A log line holds a part of a ballot.');
            $this->assertStringNotContainsString($mark, $jobs, 'A queued job holds a part of a ballot.');
            $this->assertStringNotContainsString($mark, $session, 'The session store holds a part of a ballot in clear.');
        }
    }

    public function test_a_ballot_row_carries_only_the_hour_and_a_random_id_and_hides_its_content(): void
    {
        $e = $this->election();
        $ann = $this->voter('Ann', $e['place']);
        $this->travelTo(now('UTC')->setTime(14, 37, 52));
        $this->castOnPage($ann, $e, [$e['ids'][0]]);

        // The waiting row has the hour, a random id and one size for every ranking. It has no other column.
        $this->castOnPage($this->voter('Bo', $e['place']), $e, [$e['ids'][0], $e['ids'][1], $e['ids'][2]]);
        $waits = DB::table('ballot_pool')->get();
        $this->assertCount(2, $waits);
        $this->assertSame(['id', 'race_id', 'referendum_question_id', 'sealed', 'seek', 'cast_bucket'], array_keys((array) $waits[0]));
        $this->assertSame(strlen($waits[0]->sealed), strlen($waits[1]->sealed), 'The size of a waiting ballot does not show how many people it ranks.');
        foreach ($waits as $w) {
            $this->assertSame('14:00:00', \Carbon\CarbonImmutable::parse($w->cast_bucket, 'UTC')->format('H:i:s'));
            $this->assertSame('4', $w->id[14]);
        }
        $this->closeAndDrain($e);

        $row = DB::table('ballots')->first();
        $bucket = \Carbon\CarbonImmutable::parse($row->cast_bucket, 'UTC');
        $this->assertSame('14:00:00', $bucket->format('H:i:s'), 'The only time on a ballot is the hour.');
        $this->assertSame('4', $row->id[14], 'The ballot id is a random version 4 id. An ordered id would encode the time.');
        $this->assertNotNull(DB::table('ballot_envelopes')->value('committed_at'), 'The exact time stays on the envelope, the voter side.');

        // The model keeps no time of its own and never serializes the content or the salt.
        $ballot = Ballot::query()->firstOrFail();
        $this->assertFalse($ballot->usesTimestamps());
        $this->assertSame(['id', 'race_id', 'kind', 'referendum_question_id', 'ballot_hash', 'cast_bucket', 'counted'], array_keys($ballot->toArray()));
        foreach ($ballot->getFillable() as $column) {
            $this->assertDoesNotMatchRegularExpression('/user|voter|envelope|session|ip_|created_at|updated_at/i', $column);
        }
        $this->travelBack();
    }

    public function test_reads_of_the_ballot_store_follow_the_hash_order_not_the_cast_order(): void
    {
        $e = $this->election(4);
        $box = app(BallotBox::class);
        $byHash = [];
        $orders = [[0, 1], [1, 2], [2, 3], [3, 0], [0, 2], [1, 3]];
        foreach ($orders as $i => [$a, $b]) {
            $ranking = [$e['ids'][$a], $e['ids'][$b]];
            $receipt = $box->commit($this->voter('Voter '.$i, $e['place']), ElectionRace::query()->findOrFail($e['race']), $ranking);
            $byHash[$receipt->ballotHash] = $ranking;
        }
        ksort($byHash, SORT_STRING);

        $read = iterator_to_array($box->decryptForCount(ElectionRace::query()->findOrFail($e['race'])), false);
        $this->assertSame(array_values($byHash), $read, 'The count reads ballots in hash order, whatever the order they were cast in.');

        // The published list and its root are over the sorted hashes, so the cast order never reaches them.
        $hashes = array_keys($byHash);
        $this->assertSame(PublishBallotHashesJob::rootHash($hashes), PublishBallotHashesJob::rootHash(array_reverse($hashes)));
    }

    public function test_the_hash_that_is_published_does_not_reveal_the_ranking_and_the_public_check_answers_three_facts(): void
    {
        $e = $this->election();
        $ann = $this->voter('Ann', $e['place']);
        $hash = $this->castOnPage($ann, $e, [$e['ids'][1], $e['ids'][0]]);

        // Without the salt no ranking can be tested against the hash: every ranking of the race,
        // hashed without a salt, misses.
        $ids = $e['ids'];
        $rankings = [];
        foreach ($ids as $a) {
            $rankings[] = [$a];
            foreach ($ids as $b) {
                if ($b !== $a) {
                    $rankings[] = [$a, $b];
                    foreach ($ids as $c) {
                        if ($c !== $a && $c !== $b) {
                            $rankings[] = [$a, $b, $c];
                        }
                    }
                }
            }
        }
        foreach ($rankings as $ranking) {
            $this->assertNotSame($hash, hash('sha256', BallotCrypto::canonicalRankings($ranking)));
        }

        // The public check, with no sign-in, answers found, the hour and counted. Nothing else.
        $this->app['auth']->forgetGuards();
        $answer = $this->postJson('/receipt-check', ['hash' => $hash])->assertOk()->json();
        $this->assertSame(['found', 'cast_bucket', 'counted'], array_keys($answer));
        $this->assertTrue($answer['found']);
        $this->assertSame(['found', 'invalid', 'message'], array_keys($this->postJson('/receipt-check', ['hash' => str_repeat('0', 64)])->json()));

        // The ballot page receives the hash and never the salt.
        $this->assertNull(session()->get('receipt_salt'));
        $this->assertNull(session()->get('receipt_hash'), 'The hash is never flashed in clear.');
    }

    public function test_a_refused_ranking_leaves_no_part_of_itself_in_the_record_the_log_or_the_session(): void
    {
        $e = $this->election();
        $other = $this->election();
        $ann = $this->voter('Ann', $e['place']);

        // A ranking that names a person standing in another race is refused by the handler.
        $tried = [$e['ids'][0], $other['ids'][1]];
        $this->actingAs($ann)->post("/elections/{$e['election']}/races/{$e['race']}/ballots", ['rankings' => $tried])->assertRedirect()->assertSessionHasErrors('constitution');
        $refusal = DB::table('audit_log')->where('actor_user_id', $ann->id)->where('event', 'ballot.committed.rejected')->first();
        $this->assertNotNull($refusal, 'The refusal is recorded.');
        $this->assertTrue((bool) $refusal->rejected);
        $this->assertStringContainsString('1 entry does not', (string) $refusal->blocked_reason);
        $this->assertNull(session()->get('_old_input'));

        // A ranking with an entry that is not an id is refused by validation, and its input is not kept as old input.
        $this->actingAs($ann)->post("/elections/{$e['election']}/races/{$e['race']}/ballots", ['rankings' => ['not-an-id', $e['ids'][2]]])->assertRedirect()->assertSessionHasErrors('rankings.0');
        $this->assertNull(session()->get('_old_input'), 'A refused ranking is not kept in the session.');
        $this->actingAs($ann)->postJson("/elections/{$e['election']}/races/{$e['race']}/ballots", ['rankings' => ['not-an-id']])->assertStatus(422);

        $this->assertSame(0, DB::table('ballots')->count());
        $this->assertSame(0, DB::table('ballot_envelopes')->count());
        $kept = (string) json_encode(DB::table('audit_log')->get()->all()).$this->logText().(string) json_encode(session()->all());
        foreach (array_merge($e['ids'], $other['ids']) as $candidacy) {
            $this->assertStringNotContainsString($candidacy, $kept, 'A refused ranking left a person ranked in the record, the log or the session.');
        }
    }

    public function test_the_count_is_a_function_of_the_ballots_alone_and_recomputes_from_the_published_hashes(): void
    {
        $e = $this->election(4, 2);
        $box = app(BallotBox::class);
        $race = ElectionRace::query()->findOrFail($e['race']);
        $ids = $e['ids'];
        $cast = [[$ids[0], $ids[1]], [$ids[0], $ids[2]], [$ids[1], $ids[0]], [$ids[2], $ids[3]], [$ids[3], $ids[2]], [$ids[0], $ids[3]], [$ids[2], $ids[1]]];
        $receipts = [];
        foreach ($cast as $i => $ranking) {
            $receipts[] = $box->commit($this->voter('Voter '.$i, $e['place']), $race, $ranking);
        }

        $input = app(TabulationRecorder::class)->countInput($race);
        $first = (new VoteCountingService)->countStv($input);

        // The tie seed is computed from the sorted hash list alone, so anyone holding the published list derives it.
        $published = array_map(fn (BallotReceipt $r) => $r->ballotHash, $receipts);
        sort($published, SORT_STRING);
        $this->assertSame(hash('sha256', PublishBallotHashesJob::rootHash($published).':'.$race->id), $input->tieSeedBase);

        // A second counter that holds the same ballots in another order gets the same certified record.
        $shuffled = $cast;
        shuffle($shuffled);
        $again = (new VoteCountingService)->countStv(new CountInput($input->candidacyIds, (int) $race->seats, BallotSet::fromRankings($shuffled), [], $input->tieSeedBase));
        $this->assertSame($first->recordHash(), $again->recordHash());
        $this->assertSame(count($cast), $first->totalValid);

        // Every receipt verifies its own ranking and is in the list that is published.
        foreach ($receipts as $i => $receipt) {
            $this->assertTrue($receipt->verifies($cast[$i]));
            $this->assertContains($receipt->ballotHash, $published);
        }
    }

    public function test_the_wrap_key_is_held_by_the_ballot_box_alone_and_no_page_reads_it(): void
    {
        $e = $this->election();
        $ann = $this->voter('Ann', $e['place']);
        $this->castOnPage($ann, $e, [$e['ids'][0]]);

        // The election key is stored wrapped, never raw, and opens only under this node's application key.
        $wrapped = (string) DB::table('elections')->where('id', $e['election'])->value('ballot_key_wrapped');
        $this->assertNotSame('', $wrapped);
        $raw = BallotCrypto::unwrapDataKey($wrapped, BallotCrypto::kekFromAppKey((string) config('app.key')));
        $this->assertSame(SODIUM_CRYPTO_SECRETBOX_KEYBYTES, strlen($raw));
        $this->assertStringNotContainsString(base64_encode($raw), $wrapped);
        try {
            BallotCrypto::unwrapDataKey($wrapped, BallotCrypto::kekFromAppKey('base64:'.base64_encode(random_bytes(32))));
            $this->fail('A foreign application key must not open the election key.');
        } catch (\RuntimeException) {
        }

        // The model never serializes the wrapped key, and the record of its making carries the election id only.
        $this->assertArrayNotHasKey('ballot_key_wrapped', Election::query()->findOrFail($e['election'])->toArray());
        $made = DB::table('audit_log')->where('event', 'election.ballot_key_generated')->get();
        $this->assertCount(1, $made);
        $this->assertSame(['election_id'], array_keys(json_decode((string) $made[0]->payload, true)));
        $this->assertStringNotContainsString($wrapped, (string) json_encode($this->allRows()['audit_log']));

        // Only these files open an election key or decrypt ballots. A new holder is a change the reviewer must see.
        $holders = [];
        $readers = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen(app_path()) + 1));
            $source = (string) file_get_contents($file->getPathname());
            if (str_contains($source, 'unwrapDataKey(') || str_contains($source, 'kekFromAppKey(')) {
                $holders[] = $path;
            }
            if (str_contains($source, 'decryptForCount(') || str_contains($source, 'decryptReferendumForCount(')) {
                $readers[] = $path;
            }
            if (str_starts_with($path, 'Http/')) {
                foreach (['ballot_key_wrapped', 'unwrapDataKey(', 'kekFromAppKey(', 'decryptForCount(', 'decryptReferendumForCount(', 'payload_encrypted', 'ballot_pool'] as $word) {
                    $this->assertStringNotContainsString($word, $source, "The web file {$path} reaches the ballot key or the ballot content.");
                }
            }
        }
        sort($holders);
        sort($readers);
        $this->assertSame(['Domain/Ballots/BallotBox.php', 'Domain/Ballots/BallotCrypto.php', 'Services/Federation/BallotKeyRewrapService.php', 'Services/Federation/OperationalBundleService.php'], $holders);
        $this->assertSame(['Domain/Ballots/BallotBox.php', 'Services/Elections/RankedProjectionService.php', 'Services/ReferendumService.php', 'Services/TabulationRecorder.php'], $readers);
        foreach (['resources/js', 'routes'] as $dir) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($dir), \FilesystemIterator::SKIP_DOTS)) as $file) {
                if (in_array($file->getExtension(), ['php', 'js', 'vue', 'mjs'], true)) {
                    $this->assertStringNotContainsString('ballot_key_wrapped', (string) file_get_contents($file->getPathname()), $file->getPathname());
                }
            }
        }
    }

    public function test_a_referendum_ballot_keeps_the_same_separation(): void
    {
        $e = $this->election();
        $ann = $this->voter('Ann', $e['place']);
        $question = (string) Str::uuid();
        DB::table('referendum_questions')->insert(['id' => $question, 'election_id' => $e['election'], 'jurisdiction_id' => $e['place'], 'status' => 'scheduled',
            'question' => 'Shall the park open later?', 'created_at' => now(), 'updated_at' => now()]);

        [$receipt, $payload] = app(BallotBox::class)->commitReferendumForEngine($ann, ReferendumQuestion::query()->findOrFail($question), 'yes');

        $this->assertSame(['referendum_question_id', 'envelope_id'], array_keys($payload), 'The chain payload is participation only.');
        $this->assertTrue($receipt->verifiesReferendum($question, 'yes'));
        $this->assertFalse($receipt->verifiesReferendum($question, 'no'));
        $this->assertNull(DB::table('ballots')->where('referendum_question_id', $question)->first(), 'The ballot waits, closed, during the vote.');
        $this->closeAndDrain($e, ReferendumQuestion::query()->findOrFail($question));
        $row = DB::table('ballots')->where('referendum_question_id', $question)->first();
        $this->assertNull($row->race_id);
        $this->assertStringNotContainsString('"choice"', (string) base64_decode((string) $row->payload_encrypted), 'The choice is sealed, never stored in clear.');
        $this->assertSame('00:00', \Carbon\CarbonImmutable::parse($row->cast_bucket, 'UTC')->format('i:s'));
        $this->assertStringNotContainsString($ann->id, (string) json_encode($row));
        $this->assertSame(['yes'], iterator_to_array(app(BallotBox::class)->decryptReferendumForCount(ReferendumQuestion::query()->findOrFail($question)), false));
    }
    /**
     * W-0761: each referendum question publishes its sorted fingerprint list and root before
     * the tally, and a receipt checks against that public entry alone.
     */
    public function test_a_referendum_question_publishes_its_sorted_fingerprints_before_the_tally(): void
    {
        $e = $this->election();
        $questions = [];
        foreach (['Shall the park open later?', 'Shall the library open on Sunday?'] as $text) {
            $id = (string) Str::uuid();
            DB::table('referendum_questions')->insert(['id' => $id, 'election_id' => $e['election'], 'jurisdiction_id' => $e['place'], 'status' => 'scheduled',
                'question' => $text, 'created_at' => now(), 'updated_at' => now()]);
            $questions[] = $id;
        }
        $box = app(BallotBox::class);
        $receipts = [];
        foreach (['yes', 'no', 'yes'] as $i => $choice) {
            $voter = $this->voter('Voter '.$i, $e['place']);
            foreach ($questions as $q) {
                [$receipt] = $box->commitReferendumForEngine($voter, ReferendumQuestion::query()->findOrFail($q), $choice);
                $receipts[$q][] = $receipt;
            }
        }

        $this->assertSame(2, app(\App\Services\ReferendumService::class)->tallyForElection(Election::query()->findOrFail($e['election'])));

        $rows = DB::table('audit_log')->whereIn('event', [PublishBallotHashesJob::EVENT, 'referendum.tallied'])->orderBy('seq')->get();
        foreach ($questions as $q) {
            $entries = $rows->filter(fn ($r) => (json_decode((string) $r->payload, true)['referendum_question_id'] ?? json_decode((string) $r->payload, true)['question_id'] ?? null) === $q)->values();
            $this->assertSame([PublishBallotHashesJob::EVENT, 'referendum.tallied'], $entries->pluck('event')->all(), 'The list is published before the question is counted.');
            $published = json_decode((string) $entries[0]->payload, true);

            $hashes = array_map(fn (BallotReceipt $r) => $r->ballotHash, $receipts[$q]);
            sort($hashes, SORT_STRING);
            $this->assertSame($hashes, $published['ballot_hashes'], 'The published list is the sorted fingerprints of this question alone.');
            $this->assertSame(3, $published['ballot_count']);
            $this->assertSame(PublishBallotHashesJob::rootHash($hashes), $published['root_hash']);
            $this->assertSame(['election_id', 'referendum_question_id', 'ballot_count', 'root_hash', 'ballot_hashes'], array_keys($published), 'No voter, no choice.');

            // A receipt checks against the public entry; a changed list or a foreign hash does not.
            foreach ($receipts[$q] as $receipt) {
                $this->assertTrue(PublishBallotHashesJob::checkReceipt($receipt->ballotHash, $published));
            }
            $other = $questions[0] === $q ? $questions[1] : $questions[0];
            $this->assertFalse(PublishBallotHashesJob::checkReceipt($receipts[$other][0]->ballotHash, $published));
            $tampered = $published;
            $tampered['ballot_hashes'][0] = str_repeat('0', 64);
            $this->assertFalse(PublishBallotHashesJob::checkReceipt($published['ballot_hashes'][1], $tampered));
        }

        // A second tally run publishes nothing twice.
        DB::table('referendum_questions')->update(['status' => 'scheduled']);
        app(\App\Services\ReferendumService::class)->tallyForElection(Election::query()->findOrFail($e['election']));
        $this->assertSame(2, DB::table('audit_log')->where('event', PublishBallotHashesJob::EVENT)->count());
    }

    /**
     * W-0764, ruling console-casts-ballot (2026-12-23): the command line may cast a ballot in a person's
     * name, and the participation record of that person says so. A page cast keeps the plain record, and
     * no ballot row takes the mark.
     */
    public function test_a_ballot_cast_by_the_command_line_says_so_on_the_participation_record(): void
    {
        Queue::fake();
        $e = $this->election();
        $ann = $this->voter('Ann', $e['place']);
        $bo = $this->voter('Bo', $e['place']);
        $question = (string) Str::uuid();
        DB::table('referendum_questions')->insert(['id' => $question, 'election_id' => $e['election'], 'jurisdiction_id' => $e['place'], 'status' => 'scheduled',
            'question' => 'Shall the park open later?', 'created_at' => now(), 'updated_at' => now()]);

        $this->artisan('engine:file', ['form' => 'F-IND-007', '--actor' => $ann->id,
            '--payload' => json_encode(['race_id' => $e['race'], 'rankings' => [$e['ids'][1]], 'jurisdiction_id' => $e['place']])])->assertSuccessful();
        $this->artisan('engine:file', ['form' => 'F-IND-008', '--actor' => $ann->id,
            '--payload' => json_encode(['question_id' => $question, 'choice' => 'yes', 'jurisdiction_id' => $e['place']])])->assertSuccessful();
        $this->castOnPage($bo, $e, [$e['ids'][1]]);

        $payload = fn (User $who, string $event) => json_decode((string) DB::table('audit_log')->where('actor_user_id', $who->id)->where('event', $event)->value('payload'), true);
        $ranked = $payload($ann, 'ballot.committed');
        $this->assertSame(['race_id', 'envelope_id', '_made_by'], array_keys($ranked));
        $this->assertSame('command_line', $ranked['_made_by']);
        $this->assertSame(['referendum_question_id', 'envelope_id', '_made_by'], array_keys($payload($ann, 'referendum.ballot_committed')));
        $this->assertSame(['race_id', 'envelope_id'], array_keys($payload($bo, 'ballot.committed')), 'The mark ends with the command.');

        // A refused second ballot of the command line says it too, and holds nothing of the ranking.
        $this->artisan('engine:file', ['form' => 'F-IND-007', '--actor' => $ann->id,
            '--payload' => json_encode(['race_id' => $e['race'], 'rankings' => [$e['ids'][0]], 'jurisdiction_id' => $e['place']])])->assertFailed();
        $refused = $payload($ann, 'ballot.committed.rejected');
        $this->assertSame('command_line', $refused['_made_by']);
        $this->assertStringNotContainsString($e['ids'][0], (string) json_encode($refused));

        // The mark is on the voter side alone. No ballot row and no envelope row holds it.
        foreach ($this->allRows() as $table => $rows) {
            if ($table !== 'audit_log') {
                $this->assertStringNotContainsString('command_line', implode('', $rows), $table);
            }
        }
        // The person sees it on their own record page.
        $entry = AuditEntry::query()->where('actor_user_id', $ann->id)->where('event', 'ballot.committed')->firstOrFail();
        $row = \App\Http\Controllers\Civic\MyRecordController::entryRow($entry);
        $this->assertSame(['command_line', null], [$row['made_by'], $row['confirmed_by']]);
    }
}
