<?php

namespace Tests\Feature\Schema;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Handlers\OrganizationProfileManagement;
use App\Models\AuditEntry;
use App\Models\Election;
use App\Models\JudicialSeat;
use App\Models\Jurisdiction;
use App\Models\JurisdictionActivation;
use App\Models\Legislature;
use App\Models\MeshOperatorKey;
use App\Models\MeshOperatorLocalLink;
use App\Models\OperatorAccount;
use App\Models\Organization;
use App\Models\Vacancy;
use App\Services\ActivationService;
use App\Services\AuditService;
use App\Services\ChamberVoteService;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Identity\MeshOperatorService;
use App\Services\Legislature\OversightService;
use App\Services\PublicRecordService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\Feature\Flows\Concerns\BaselineTables;
use Tests\TestCase;

/**
 * Lane R2: the rules of PostgreSQL that are about a VALUE, seen by the tests.
 *
 * The first lane (SchemaRulesTest) covered the value lists of a CHECK and the partial unique
 * indexes. This class covers what was still invisible on the sqlite bench:
 *
 *   - an explicit null in a NOT NULL column (the candidacy of a board race, 2026-12-19);
 *   - a text longer than its varchar(n) column (the route of a setting amendment: the CHECK listed
 *     two values of 25 characters for a column of 24);
 *   - a number outside the range of a CHECK.
 *
 * The fixture tables of Concerns/BaselineTables hold these rules now. The first tests are the
 * standing guards over the whole baseline; the others pin the defects this lane closed. The wider
 * comparison (every write of app/) is scripts/audit/schema_audit.py, classes D2, FK, LEN and RNG.
 */
class SchemaRulesValuesTest extends TestCase
{
    use BaselineTables;

    /** Columns a later migration renamed or dropped, which the bench table still holds as the baseline wrote them. */
    private const KEPT = ['achievements' => ['journey_id'], 'invites' => ['token_hash']];

    /** @return array<string, array<string, mixed>> table => the rules of scripts/audit/schema_rules.json */
    private static function jsonTables(): array
    {
        return json_decode((string) file_get_contents(base_path('scripts/audit/schema_rules.json')), true, 512, JSON_THROW_ON_ERROR)['tables'];
    }

    private function refused(callable $write): bool
    {
        try {
            $write();
        } catch (QueryException) {
            return true;
        }

        return false;
    }

    public function test_every_value_of_a_check_list_fits_the_length_of_its_column(): void
    {
        $read = 0;
        $tooLong = [];
        foreach (self::baselineTableNames() as $table) {
            $lengths = self::columnLengths($table);
            foreach (self::closedLists($table) as $rule => $list) {
                $limit = $lengths[$list['column']] ?? null;
                if ($limit === null) {
                    continue;
                }
                foreach ($list['values'] as $value) {
                    $read++;
                    if (mb_strlen($value) > $limit) {
                        $tooLong[] = "{$table}.{$list['column']} is varchar({$limit}); {$rule} lists '{$value}' (".mb_strlen($value).' characters)';
                    }
                }
            }
        }

        $this->assertSame([], $tooLong, "A CHECK lists a value its own column cannot hold. Add a migration that makes the column longer:\n".implode("\n", $tooLong));
        $this->assertGreaterThan(800, $read, 'Too few values were compared to be a real check.');
    }

    public function test_the_two_readings_of_the_required_columns_agree(): void
    {
        $json = self::jsonTables();
        $read = 0;
        $differ = [];
        foreach (self::baselineTableNames() as $table) {
            if (! isset($json[$table])) {
                continue; // a table a later migration dropped
            }
            $bench = self::requiredColumns($table);
            sort($bench);
            // The bench reading holds the columns of the baseline and the plain later ones; the other
            // reading holds every column. They must agree on each column the bench knows. A column a
            // later migration renamed or dropped is still on the bench (KEPT): the bench is not narrower
            // than a box there, only wider.
            $known = self::readTable($table)['columns'];
            $box = array_values(array_intersect($json[$table]['required'], $known));
            $bench = array_values(array_diff($bench, self::KEPT[$table] ?? []));
            sort($box);
            $read += count($bench);
            if ($bench !== $box) {
                $differ[] = $table.': bench only ['.implode(', ', array_diff($bench, $box)).'], box only ['.implode(', ', array_diff($box, $bench)).']';
            }
        }

        $this->assertSame([], $differ, "The NOT NULL columns of the bench differ from scripts/audit/schema_rules.json:\n".implode("\n", $differ));
        $this->assertGreaterThan(500, $read, 'Too few columns were compared to be a real check.');
    }

    public function test_the_fixture_refuses_an_explicit_null_where_a_box_does(): void
    {
        $this->pgTable('candidacies');
        $row = fn (array $with) => ['election_id' => (string) Str::uuid(), 'user_id' => (string) Str::uuid(), 'status' => 'registered',
            'residency_attested_at' => now(), ...$with];

        // The baseline held residency_attested_at NOT NULL; migration 2027_01_14_150000 opened it for a board race.
        $this->assertNotContains('residency_attested_at', self::notNullColumns('candidacies'));
        $this->assertFalse($this->refused(fn () => DB::table('candidacies')->insert($row(['id' => (string) Str::uuid(), 'residency_attested_at' => null]))));

        // A column that is NOT NULL on a box refuses an explicit null here too.
        $this->assertContains('election_id', self::notNullColumns('candidacies'));
        $this->assertTrue($this->refused(fn () => DB::table('candidacies')->insert($row(['id' => (string) Str::uuid(), 'election_id' => null]))));

        // The id has a default on a box (a new uuid). A row with no id gets one; an explicit null is refused.
        $this->assertContains('id', self::notNullColumns('candidacies'));
        $this->assertTrue($this->refused(fn () => DB::table('candidacies')->insert($row(['id' => null]))));
        $voter = (string) Str::uuid();
        DB::table('candidacies')->insert($row(['user_id' => $voter]));
        $this->assertTrue(Str::isUuid((string) DB::table('candidacies')->where('user_id', $voter)->value('id')));
    }

    public function test_the_fixture_refuses_a_text_longer_than_its_column(): void
    {
        $this->pgTable('org_document_packages');
        $this->assertSame(64, self::columnLengths('org_document_packages')['key']);
        $row = fn (string $key) => ['id' => (string) Str::uuid(), 'organization_id' => (string) Str::uuid(), 'key' => $key, 'name' => 'Rules', 'kind' => 'other'];

        $this->assertFalse($this->refused(fn () => DB::table('org_document_packages')->insert($row(str_repeat('k', 64)))));
        $this->assertTrue($this->refused(fn () => DB::table('org_document_packages')->insert($row(str_repeat('k', 65)))));
        // PostgreSQL counts characters, not bytes.
        $this->assertFalse($this->refused(fn () => DB::table('org_document_packages')->insert($row(str_repeat('é', 64)))));
    }

    public function test_a_law_link_of_an_opinion_takes_each_relation_of_its_list(): void
    {
        // opinion_law_links.relation was varchar(12); the list holds 'distinguishes' (13 characters),
        // which the opinion form passes through from the judge (OpinionRulingFiling).
        $this->pgTable('opinion_law_links');
        foreach (self::closedLists('opinion_law_links')['opinion_law_links_relation_check']['values'] as $relation) {
            $this->assertFalse($this->refused(fn () => DB::table('opinion_law_links')->insert(['id' => (string) Str::uuid(),
                'opinion_id' => (string) Str::uuid(), 'law_id' => (string) Str::uuid(), 'relation' => $relation])), $relation);
        }
        $this->assertSame(32, self::columnLengths('judicial_seats')['status']);
    }

    public function test_the_route_of_a_setting_amendment_fits_its_column(): void
    {
        // The column was varchar(24); two of the three routes its CHECK lists are 25 characters long.
        $this->assertSame(32, self::columnLengths('constitutional_settings')['last_amendment_route']);
        $routes = self::closedLists('constitutional_settings')['constitutional_settings_amendment_route_check']['values'];
        $this->assertContains('constituent_supermajority', $routes);
        foreach ($routes as $route) {
            $this->assertLessThanOrEqual(32, strlen($route));
        }
    }

    public function test_a_document_package_with_a_key_longer_than_its_column_is_refused_by_the_handler(): void
    {
        $handler = app(OrganizationProfileManagement::class);
        $manage = new \ReflectionMethod($handler, 'manageDocumentPackage');
        $org = (new Organization)->forceFill(['id' => (string) Str::uuid()]);

        try {
            $manage->invoke($handler, $org, ['key' => str_repeat('k', 65), 'content' => 'Text of the package.'], null);
            $this->fail('A key of 65 characters was accepted.');
        } catch (ConstitutionalViolation $refusal) {
            $this->assertStringContainsString('64', $refusal->getMessage());
        }

        try {
            $manage->invoke($handler, $org, ['key' => 'bylaws', 'name' => str_repeat('n', 256), 'content' => 'Text of the package.'], null);
            $this->fail('A name of 256 characters was accepted.');
        } catch (ConstitutionalViolation $refusal) {
            $this->assertStringContainsString('255', $refusal->getMessage());
        }
    }

    public function test_the_headline_of_a_public_record_is_cut_to_the_length_of_its_column(): void
    {
        $this->assertSame(255, self::columnLengths('public_records')['title']);
        $this->assertSame(255, PublicRecordService::MAX_TITLE_CHARS);

        $short = 'Verdict: a case (case-1): upheld';
        $this->assertSame($short, PublicRecordService::fitTitle($short));

        // A verdict headline names the case title (up to 255 characters), the docket number and the outcome.
        $long = sprintf('Verdict — %s (%s): %s', str_repeat('é', 255), 'case-2027-000001', 'upheld');
        $fitted = PublicRecordService::fitTitle($long);
        $this->assertSame(255, mb_strlen($fitted));
        $this->assertStringEndsWith('...', $fitted);
        $this->assertStringStartsWith('Verdict — ', $fitted);
    }

    public function test_a_second_device_of_a_linked_operator_keeps_the_one_link_and_another_identity_is_refused(): void
    {
        $this->pgTables(['operator_accounts', 'mesh_operator_identities', 'mesh_operator_keys', 'mesh_operator_local_links']);
        $server = (string) Str::uuid();
        $this->mock(InstanceIdentityService::class, function (MockInterface $m) use ($server) {
            $m->shouldReceive('serverId')->andReturn($server);
            $m->shouldReceive('sign')->andReturn('signed-by-this-node');
        });
        $this->mock(AuditService::class, fn (MockInterface $m) => $m->shouldReceive('append')->andReturn(new AuditEntry));
        $mesh = app(MeshOperatorService::class);
        $b64 = fn (string $bin): string => sodium_bin2base64($bin, SODIUM_BASE64_VARIANT_ORIGINAL);

        // An identity with one bound device, whose secret key the person holds; and a second identity of another person.
        $identity = fn (string $handle): array => (function () use ($handle, $server, $b64) {
            $id = (string) Str::uuid();
            $pair = sodium_crypto_sign_keypair();
            DB::table('mesh_operator_identities')->insert(['id' => $id, 'display_handle' => $handle, 'genesis_server_id' => $server]);
            DB::table('mesh_operator_keys')->insert(['id' => (string) Str::uuid(), 'mesh_operator_id' => $id,
                'device_public_key' => $b64(sodium_crypto_sign_publickey($pair)), 'bound_by_server_id' => $server,
                'binding_signature' => 'genesis', 'status' => MeshOperatorKey::STATUS_ACTIVE, 'bound_at' => now()]);

            return [$id, sodium_crypto_sign_secretkey($pair)];
        })();
        [$mine, $mySecret] = $identity('operator-a');
        [$other, $otherSecret] = $identity('operator-b');
        $account = OperatorAccount::create(['server_id' => $server, 'username' => 'traveler', 'password' => 'not-used-here']);

        $link = function (string $identityId, string $secret) use ($mesh, $account, $b64): array {
            $device = $b64(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()));
            $at = time();
            $proof = $b64(sodium_crypto_sign_detached($mesh->linkProofString($identityId, $device, $at), $secret));

            return [$mesh->linkByProof($account, $identityId, $device, $at, $proof), $device];
        };
        $live = fn () => MeshOperatorLocalLink::query()->where('operator_account_id', $account->id)->whereNull('unlinked_at')->get();

        // The first device links the account.
        [$first, $deviceOne] = $link($mine, $mySecret);
        $this->assertSame($mine, (string) $account->fresh()->mesh_operator_id);
        $this->assertCount(1, $live());

        // A second device of the SAME identity: its key is bound, and the one live link is kept. Before
        // lane R1 this wrote a second live link row, which the unique index of a box refuses.
        [$second, $deviceTwo] = $link($mine, $mySecret);
        $this->assertSame((string) $first->id, (string) $second->id);
        $this->assertCount(1, $live());
        $this->assertSame(3, MeshOperatorKey::query()->where('mesh_operator_id', $mine)->where('status', MeshOperatorKey::STATUS_ACTIVE)->count());
        $this->assertTrue(MeshOperatorKey::query()->where('mesh_operator_id', $mine)->where('device_public_key', $deviceTwo)->exists());
        $this->assertNotSame($deviceOne, $deviceTwo);

        // ANOTHER identity, with a valid proof of its own device: refused, and nothing is written.
        try {
            $link($other, $otherSecret);
            $this->fail('An account linked to one mesh identity was linked to another.');
        } catch (\RuntimeException $refusal) {
            $this->assertStringContainsString('another mesh identity', $refusal->getMessage());
        }
        $this->assertCount(1, $live());
        $this->assertSame($mine, (string) $live()->first()->mesh_operator_id);
        $this->assertSame($mine, (string) $account->fresh()->mesh_operator_id);
        $this->assertSame(1, MeshOperatorKey::query()->where('mesh_operator_id', $other)->count(), 'The device of the refused link is not bound.');

        // The rule itself: a second live link of one account is refused by the fixture as by a box.
        $this->assertContains('mesh_operator_local_links_account_unique', self::$carried['mesh_operator_local_links']['unique']);
        $this->assertTrue($this->refused(fn () => DB::table('mesh_operator_local_links')->insert(['id' => (string) Str::uuid(),
            'operator_account_id' => $account->id, 'mesh_operator_id' => $other, 'linked_at' => now()])));
    }

    public function test_the_removal_of_an_elected_judge_opens_a_vacancy_that_names_a_legislature(): void
    {
        $this->pgTables(['judiciaries', 'judicial_seats', 'vacancies', 'legislatures']);
        $this->mock(ChamberVoteService::class);
        $this->mock(PublicRecordService::class);
        $this->mock(AuditService::class);
        $chamberOfPlace = (string) Str::uuid();
        $removing = (string) Str::uuid();

        // One court per place (judiciaries_jurisdiction_id_unique).
        $court = function (?string $source, string $jurisdiction): string {
            $court = (string) Str::uuid();
            DB::table('judiciaries')->insert(['id' => $court, 'jurisdiction_id' => $jurisdiction, 'type' => 'elected', 'status' => 'elected', 'source_legislature_id' => $source]);
            $seat = (string) Str::uuid();
            DB::table('judicial_seats')->insert(['id' => $seat, 'judiciary_id' => $court, 'seat_number' => 1,
                'status' => JudicialSeat::STATUS_SEATED, 'seat_class' => JudicialSeat::CLASS_ELECTED]);

            return $seat;
        };
        $service = app(OversightService::class);
        $remove = new \ReflectionMethod($service, 'removeJudge');
        $vacancyOf = fn (string $seat) => Vacancy::query()->where('seat_type', 'judicial_seats')->where('seat_id', $seat)->sole();

        // vacancies.legislature_id is NOT NULL on a box, and on the bench.
        $this->assertContains('legislature_id', self::notNullColumns('vacancies'));

        // A court with a recorded source chamber: the vacancy names it.
        $source = (string) Str::uuid();
        $seat = $court($source, (string) Str::uuid());
        $remove->invoke($service, $seat, $removing);
        $this->assertSame($source, (string) $vacancyOf($seat)->legislature_id);

        // A court with no recorded source chamber (the demo courts): the chamber of its place.
        $place = (string) Str::uuid();
        DB::table('legislatures')->insert(['id' => $chamberOfPlace, 'jurisdiction_id' => $place, 'status' => Legislature::STATUS_ACTIVE]);
        $seat = $court(null, $place);
        $remove->invoke($service, $seat, $removing);
        $this->assertSame($chamberOfPlace, (string) $vacancyOf($seat)->legislature_id);
        $this->assertSame(JudicialSeat::STATUS_REMOVED, DB::table('judicial_seats')->where('id', $seat)->value('status'));

        // No source chamber and no chamber of the place: the chamber that removed the judge. Before lane
        // R2 this wrote null, and PostgreSQL refused the removal.
        $seat = $court(null, (string) Str::uuid());
        $remove->invoke($service, $seat, $removing);
        $this->assertSame($removing, (string) $vacancyOf($seat)->legislature_id);
    }

    public function test_a_replan_adopts_the_founding_election_at_every_open_stage(): void
    {
        $this->pgTables(['elections', 'jurisdiction_activations']);
        $this->assertContains('elections_bootstrap_general_uq', self::$carried['elections']['unique']);
        $this->mock(AuditService::class);
        // A second filing of the founding election would be a call of the engine: none is made.
        $this->mock(ConstitutionalEngine::class, fn (MockInterface $m) => $m->shouldNotReceive('file'));
        $service = app(ActivationService::class);
        $schedule = new \ReflectionMethod($service, 'scheduleBootstrapElection');

        foreach ([Election::STATUS_SCHEDULED, Election::STATUS_APPROVAL_OPEN, Election::STATUS_FINALIST_CUTOFF, Election::STATUS_RANKED_OPEN,
            Election::STATUS_VOTING_CLOSED, Election::STATUS_TABULATING, Election::STATUS_AUDIT_RERUN] as $status) {
            $place = (string) Str::uuid();
            $legislature = (string) Str::uuid();
            $election = (string) Str::uuid();
            DB::table('elections')->insert(['id' => $election, 'jurisdiction_id' => $place, 'legislature_id' => $legislature,
                'kind' => Election::KIND_GENERAL, 'trigger' => 'bootstrap', 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
            $activation = JurisdictionActivation::create(['jurisdiction_id' => $place, 'state' => JurisdictionActivation::STATE_BOOTSTRAPPING]);
            $jurisdiction = (new Jurisdiction)->forceFill(['id' => $place, 'slug' => 'sample']);

            $schedule->invoke($service, $jurisdiction, $activation, (object) ['id' => $legislature]);

            $this->assertSame(1, DB::table('elections')->where('jurisdiction_id', $place)->count(), "A founding election at {$status} is adopted.");
            $this->assertSame($election, $activation->refresh()->notes['bootstrap_election_id'] ?? null, "The election at {$status} is noted.");
            // What the service did before for a stage past approval: a second founding election. A box refuses it, and so does the fixture.
            $this->assertTrue($this->refused(fn () => DB::table('elections')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $place,
                'kind' => Election::KIND_GENERAL, 'trigger' => 'bootstrap', 'status' => Election::STATUS_SCHEDULED])));
        }
    }
}
