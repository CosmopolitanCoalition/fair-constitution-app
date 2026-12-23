<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Models\ChamberVote;
use App\Models\ChamberVoteProposal;
use App\Models\InstitutionMap;
use App\Models\Judiciary;
use App\Models\Law;
use App\Models\User;
use App\Services\EnactmentService;
use App\Services\InstitutionStubService;
use App\Services\Judiciary\ConstitutionalChallengeService;
use App\Services\Maps\InstitutionMaps;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\Feature\Concerns\ChamberFixture;
use Tests\Feature\Flows\Concerns\CivicFlowFixture;
use Tests\TestCase;

/**
 * Work row W-0711 (operator ruling subject-courts = A): a place may have a second court for one subject,
 * and a map is a general feature with a purpose, held by a legislature, a court, a municipal area or an
 * organization.
 *
 * Runs on the sqlite fixture connection with the tables of the baseline. The engine, the forms F-LEG-017,
 * F-LEG-044, F-LEG-054, F-ORG-015 and F-LEG-004, the chamber vote and the adoption run for real. The act
 * number of a law is given under a Postgres lock, so the enactment service is stood in: it writes a law row.
 */
class SubjectCourtAndMapsTest extends TestCase
{
    use ChamberFixture;
    use CivicFlowFixture;

    private const MAP_TABLES = ['institution_map_places', 'institution_map_areas', 'institution_maps'];

    private string $legislature;

    private string $place;

    /** @var array<string, \App\Models\LegislatureMember> */
    private array $members;

    private string $general;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCivic(['legislature_sessions', 'session_attendance', 'bills', 'bill_versions', 'motions', 'chamber_votes', 'chamber_vote_tallies',
            'vote_casts', 'chamber_vote_proposals', 'laws', 'law_versions']);
        foreach (self::MAP_TABLES as $table) {
            Schema::dropIfExists($table);
        }
        (require base_path('database/migrations/2027_01_29_100000_subject_courts_and_institution_maps.php'))->up();
        $this->mock(EnactmentService::class, fn (MockInterface $m) => $m->shouldReceive('enactDirect')->andReturnUsing(function ($legislature, $kind, $title, $text) {
            $id = (string) Str::uuid();
            DB::table('laws')->insert(['id' => $id, 'jurisdiction_id' => $legislature->jurisdiction_id, 'legislature_id' => $legislature->id,
                'act_number' => 'Act '.Str::random(6), 'title' => $title, 'kind' => $kind, 'scale' => json_encode([(string) $legislature->jurisdiction_id]),
                'origin' => 'founding', 'status' => 'in_force', 'enacted_at' => now(), 'effective_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

            return Law::query()->findOrFail($id);
        }));

        [$floor, $this->members] = $this->chamber(present: ['ann', 'bo', 'cy', 'di', 'eve']);
        $this->legislature = (string) $floor->legislature_id;
        $this->place = (string) $floor->jurisdiction_id;
        $this->general = $this->court($this->place, 'Riverton Court');
    }

    protected function tearDown(): void
    {
        foreach (self::MAP_TABLES as $table) {
            Schema::dropIfExists($table);
        }
        $this->dropCivic();
        parent::tearDown();
    }

    private function court(string $place, string $name, array $more = []): string
    {
        $id = (string) Str::uuid();
        DB::table('judiciaries')->insert($more + ['id' => $id, 'jurisdiction_id' => $place, 'court_name' => $name, 'status' => 'appointed',
            'source_legislature_id' => $this->legislature, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function placeIn(string $name, ?string $parent): string
    {
        $id = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $id, 'name' => $name, 'slug' => Str::slug($name).'-'.Str::random(6), 'parent_id' => $parent]);

        return $id;
    }

    private function file(string $form, User $actor, array $payload): array
    {
        return app(ConstitutionalEngine::class)->file($form, $actor->fresh(), $payload)->recorded;
    }

    private function refused(callable $file): string
    {
        try {
            $file();
        } catch (ConstitutionalViolation $e) {
            return $e->getMessage();
        }
        $this->fail('The filing was not refused.');
    }

    /** Every member casts the same vote. */
    private function decide(string $voteId, string $value = 'yes'): void
    {
        foreach ($this->members as $member) {
            if (ChamberVote::query()->findOrFail($voteId)->status !== 'open') {
                break;
            }
            $this->file('F-LEG-004', $this->userOf($member), ['vote_id' => $voteId, 'value' => $value]);
        }
    }

    private function subjectCourt(string $subject, string $name): array
    {
        return $this->file('F-LEG-017', $this->userOf($this->members['ann']), ['legislature_id' => $this->legislature, 'subject' => $subject,
            'court_name' => $name, 'function_text' => 'It hears the cases of one subject.', 'committee_judge_count' => 5]);
    }

    public function test_a_place_creates_a_second_court_for_one_subject_and_keeps_its_general_court(): void
    {
        $filed = $this->subjectCourt('  Water   rights ', 'Riverton Water Court');
        $this->assertSame(1, Judiciary::query()->count(), 'nothing is made before the vote is adopted');
        $this->decide($filed['vote_id']);

        $this->assertSame(ChamberVoteProposal::STATUS_ADOPTED, ChamberVoteProposal::query()->findOrFail($filed['proposal_id'])->status);
        $water = Judiciary::query()->where('subject', 'Water rights')->sole();
        $this->assertSame([$this->place, 'Riverton Water Court', 'creating', 5], [(string) $water->jurisdiction_id, $water->court_name, $water->status, $water->judge_count]);
        $this->assertSame(5, DB::table('judicial_seats')->where('judiciary_id', $water->id)->count());
        $general = Judiciary::query()->findOrFail($this->general);
        $this->assertSame(['appointed', 'Riverton Court', null], [$general->status, $general->court_name, $general->subject]);

        // Every reader of "the court of the place" still reads the general court, also when the other court is seated.
        DB::table('judiciaries')->where('id', $water->id)->update(['status' => 'appointed', 'created_at' => now()->subYear()]);
        $this->assertSame([$this->general], Judiciary::query()->general()->where('jurisdiction_id', $this->place)->pluck('id')->map(fn ($v) => (string) $v)->all());
        $law = Law::query()->findOrFail($water->creation_law_id);
        $this->assertSame($this->general, (string) app(ConstitutionalChallengeService::class)->courtFor($law, $this->place)->id, 'the general court hears a challenge to the charter of the other court');

        // The same subject twice is refused, whatever the capital letters. Another subject is accepted.
        $this->assertStringContainsString('A court for this subject exists already', $this->refused(fn () => $this->subjectCourt('WATER RIGHTS', 'Second Water Court')));
        $this->assertNotEmpty($this->subjectCourt('Family', 'Riverton Family Court')['vote_id']);
    }

    public function test_the_database_allows_one_general_court_and_one_court_for_each_subject(): void
    {
        $this->court($this->place, 'Water Court', ['subject' => 'Water']);
        $this->court($this->place, 'Family Court', ['subject' => 'Family']);
        foreach ([[], ['subject' => 'WATER']] as $more) {
            try {
                $this->court($this->place, 'One too many', $more);
                $this->fail('The database took a second court of the same kind.');
            } catch (UniqueConstraintViolationException) {
                $this->assertSame(3, DB::table('judiciaries')->where('jurisdiction_id', $this->place)->count());
            }
        }
        // A dissolved court for a subject leaves room for a new one.
        DB::table('judiciaries')->where('subject', 'Water')->update(['status' => 'dissolved']);
        $this->court($this->place, 'New Water Court', ['subject' => 'Water']);

        // A place that has only a court for one subject still gets its general court.
        $other = $this->placeIn('Lakeside', null);
        $this->court($other, 'Lakeside Water Court', ['subject' => 'Water']);
        $this->assertNull(Judiciary::query()->general()->where('jurisdiction_id', $other)->first());
    }

    /**
     * The pin of JudiciaryCreationConversionTest holds: the creation, the conversion and the certification of the
     * general court evolve one row. Only SubjectCourts makes a court row beside it, and only with a subject.
     */
    public function test_only_the_owner_of_subject_courts_makes_a_second_court_row_and_never_without_a_subject(): void
    {
        $makers = [];
        foreach (\Illuminate\Support\Facades\File::allFiles(app_path()) as $file) {
            if ($file->getExtension() === 'php' && preg_match('/Judiciary::(query\(\)->)?(create|firstOrCreate|updateOrCreate|forceCreate)\s*\(|new Judiciary\b/', $file->getContents())) {
                $makers[] = str_replace('\\', '/', $file->getRelativePathname());
            }
        }
        $this->assertSame(['Services/Judiciary/SubjectCourts.php'], $makers);
        foreach (['', '   '] as $blank) {
            $this->assertSame('A second court of a place names its subject.', $this->refused(fn () => \App\Services\Judiciary\SubjectCourts::open($this->place, $blank, 'Second Court', 5, 10)));
        }
        $this->assertSame(1, Judiciary::query()->count());
    }

    public function test_two_acts_for_the_same_subject_may_stand_and_the_second_is_not_applied(): void
    {
        $first = $this->subjectCourt('Water', 'Water Court');
        $second = $this->subjectCourt('water', 'Other Water Court');
        $this->decide($first['vote_id']);
        $this->decide($second['vote_id']);
        $this->assertSame(ChamberVoteProposal::STATUS_NOT_APPLIED, ChamberVoteProposal::query()->findOrFail($second['proposal_id'])->status);
        $this->assertSame(1, Judiciary::query()->whereNotNull('subject')->count());
    }

    public function test_the_legislature_dissolves_the_court_it_names_and_no_other(): void
    {
        Schema::table('judiciaries', function ($t) {
            foreach (['dissolved_at', 'dissolution_law_id'] as $column) {
                if (! Schema::hasColumn('judiciaries', $column)) {
                    $t->text($column)->nullable();
                }
            }
        });
        $water = $this->court($this->place, 'Water Court', ['subject' => 'Water']);
        $ann = $this->userOf($this->members['ann']);
        $elsewhere = $this->court($this->placeIn('Lakeside', null), 'Lakeside Court');
        foreach ([$elsewhere, 'water'] as $wrong) {
            $this->assertSame('Name a court of this place.', $this->refused(fn () => $this->file('F-LEG-044', $ann,
                ['legislature_id' => $this->legislature, 'reason_text' => 'Merged.', 'judiciary_id' => $wrong])));
        }
        $filed = $this->file('F-LEG-044', $ann, ['legislature_id' => $this->legislature, 'reason_text' => 'Merged.', 'judiciary_id' => $water]);
        $this->assertSame($water, (string) ChamberVoteProposal::query()->findOrFail($filed['proposal_id'])->payload['judiciary_id']);
    }

    public function test_the_court_for_a_subject_holds_its_own_map_with_a_purpose_by_a_vote(): void
    {
        $water = $this->court($this->place, 'Water Court', ['subject' => 'Water']);
        [$north, $south, $hill] = [$this->placeIn('North', $this->place), $this->placeIn('South', $this->place), $this->placeIn('Hill', $this->place)];
        $street = $this->placeIn('Mill Street', $north);
        $outside = $this->placeIn('Faraway', null);
        $bo = $this->userOf($this->members['bo']);
        $act = fn (array $areas, array $more = []) => $this->file('F-LEG-054', $bo, $more + ['legislature_id' => $this->legislature, 'holder_type' => 'judiciary',
            'holder_id' => $water, 'purpose' => 'Water cases', 'name' => 'Water districts', 'areas' => $areas]);

        // What a map may not hold.
        $one = fn (string ...$places) => [['name' => 'Upper river', 'places' => $places]];
        $this->assertStringContainsString('at or inside the place', $this->refused(fn () => $act($one($north, $outside))));
        $this->assertStringContainsString('a place inside it', $this->refused(fn () => $act($one($north, $street))));
        $this->assertStringContainsString('one area of a map only', $this->refused(fn () => $act([...$one($north), ['name' => 'Again', 'places' => [$north]]])));
        $this->assertStringContainsString('not on this box', $this->refused(fn () => $act($one((string) Str::uuid()))));
        $this->assertStringContainsString('at least one place', $this->refused(fn () => $act($one())));
        $this->assertStringContainsString('its name and its purpose', $this->refused(fn () => $act($one($north), ['purpose' => ' '])));
        $this->assertStringContainsString('maps of its own place', $this->refused(fn () => $act($one($north), ['holder_type' => 'place', 'holder_id' => $outside])));
        $this->assertSame(0, InstitutionMap::query()->count());

        // The vote decides. Before it the map is a proposal.
        $filed = $act([['name' => 'Upper river', 'places' => [$north, $hill]], ['name' => 'Lower river', 'places' => [$south]]]);
        $this->assertSame(InstitutionMap::STATUS_PROPOSED, InstitutionMap::query()->findOrFail($filed['map_id'])->status);
        $this->decide($filed['vote_id']);
        $shown = app(InstitutionMaps::class)->of('judiciary', $water);
        $this->assertCount(1, $shown);
        $this->assertSame(['active', 'Water cases', ['Upper river', 'Lower river']], [$shown[0]['status'], $shown[0]['purpose'], array_column($shown[0]['areas'], 'name')]);
        $this->assertSame(['Hill', 'North'], array_column($shown[0]['areas'][0]['places'], 'name'));
        $this->assertSame([], app(InstitutionMaps::class)->of('judiciary', $this->general), 'the general court has no map');

        // A new map of the same purpose takes its place. A map of another purpose stands beside it. A failed vote changes nothing.
        $again = $act($one($north, $south));
        $this->decide($again['vote_id']);
        $other = $act($one($hill), ['purpose' => 'Court houses']);
        $this->decide($other['vote_id']);
        $failed = $act($one($hill));
        $this->decide($failed['vote_id'], 'no');
        $status = InstitutionMap::query()->pluck('status', 'id');
        $this->assertSame(['archived', 'active', 'active', 'rejected'], [$status[$filed['map_id']], $status[$again['map_id']], $status[$other['map_id']], $status[$failed['map_id']]]);
    }

    /**
     * Operator ruling 2026-12-23 (court-map-votes): two thirds of all serving members in each chamber adopt
     * the map of a court's areas. The map of the legislature and of a municipal area keeps the ordinary
     * majority. Five members serve: two thirds is 4, the majority is 3.
     */
    public function test_a_court_map_takes_two_thirds_of_all_serving_members_and_other_maps_take_the_majority(): void
    {
        $water = $this->court($this->place, 'Water Court', ['subject' => 'Water']);
        $north = $this->placeIn('North', $this->place);
        $bo = $this->userOf($this->members['bo']);
        $act = fn (string $type, string $id) => $this->file('F-LEG-054', $bo, ['legislature_id' => $this->legislature, 'holder_type' => $type,
            'holder_id' => $id, 'purpose' => 'Water cases', 'name' => 'Water districts', 'areas' => [['name' => 'Upper river', 'places' => [$north]]]]);
        $cast = function (string $voteId, int $yes): void {
            foreach (array_values($this->members) as $i => $member) {
                if (ChamberVote::query()->findOrFail($voteId)->status !== 'open') {
                    break;
                }
                $this->file('F-LEG-004', $this->userOf($member), ['vote_id' => $voteId, 'value' => $i < $yes ? 'yes' : 'no']);
            }
        };
        $basis = fn (string $voteId) => ChamberVote::query()->findOrFail($voteId)->threshold_basis;
        $status = fn (array $filed) => InstitutionMap::query()->findOrFail($filed['map_id'])->status;

        // A court map: 3 of 5 is the majority and is not enough.
        $three = $act('judiciary', $water);
        $this->assertSame(ChamberVote::BASIS_SUPERMAJORITY, $basis($three['vote_id']));
        $cast($three['vote_id'], 3);
        $this->assertNotSame('open', ChamberVote::query()->findOrFail($three['vote_id'])->status);
        $this->assertSame(InstitutionMap::STATUS_REJECTED, $status($three));
        $this->assertSame(['rejected'], array_column(app(InstitutionMaps::class)->of('judiciary', $water), 'status'), 'no map of the court is in force');

        // A court map: 4 of 5 is two thirds of all serving members and adopts it.
        $four = $act('judiciary', $water);
        $this->assertSame(ChamberVote::BASIS_SUPERMAJORITY, $basis($four['vote_id']));
        $cast($four['vote_id'], 4);
        $this->assertSame('active', $status($four));

        // The general court of the place is a court too: the same two thirds.
        $general = $act('judiciary', $this->general);
        $this->assertSame(ChamberVote::BASIS_SUPERMAJORITY, $basis($general['vote_id']));

        // The map of the legislature and of a municipal area: the majority, 3 of 5, adopts it.
        foreach (['legislature' => $this->legislature, 'place' => $this->place] as $type => $id) {
            $filed = $act($type, $id);
            $this->assertSame(ChamberVote::BASIS_MAJORITY, $basis($filed['vote_id']));
            $cast($filed['vote_id'], 3);
            $this->assertSame('active', $status($filed), $type);
        }
    }

    public function test_a_legislature_a_municipal_area_and_an_organization_may_each_hold_a_map(): void
    {
        $north = $this->placeIn('North', $this->place);
        $far = $this->placeIn('Faraway', null);
        $cy = $this->userOf($this->members['cy']);
        foreach (['legislature' => $this->legislature, 'place' => $this->place] as $type => $id) {
            $filed = $this->file('F-LEG-054', $cy, ['legislature_id' => $this->legislature, 'holder_type' => $type, 'holder_id' => $id,
                'purpose' => 'Market days', 'name' => 'Old town', 'areas' => [['name' => 'Old town', 'places' => [$north]]]]);
            $this->decide($filed['vote_id']);
            $this->assertSame('active', app(InstitutionMaps::class)->of($type, $id)[0]['status']);
        }

        // An organization: its agent records where it works, in more than one place, with no vote.
        $agent = $this->person('Gil');
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'River Mill', 'slug' => 'river-mill', 'type' => 'business', 'jurisdiction_id' => $this->place,
            'status' => 'active', 'agent_user_id' => $agent->id, 'created_at' => now(), 'updated_at' => now()]);
        $map = ['organization_id' => $org, 'purpose' => 'Deliveries', 'name' => 'Delivery areas', 'areas' => [['name' => 'All', 'places' => [$north, $far]]]];
        $this->assertNotSame('', $this->refused(fn () => $this->file('F-ORG-015', $this->person('Hal'), $map)));
        $this->file('F-ORG-015', $agent, $map);
        $this->assertSame([['active', 'Deliveries']], array_map(fn ($m) => [$m['status'], $m['purpose']], app(InstitutionMaps::class)->of('organization', $org)));

        // Anyone reads the page. The form shows only to a person who may file.
        $page = fn (?User $user) => ($user ? $this->actingAs($user) : $this)->get('/institution-maps/organization/'.$org)->assertOk();
        $page(null)->assertInertia(fn ($p) => $p->component('Maps/InstitutionMaps')->where('canFile', false)->where('maps.0.name', 'Delivery areas'));
        $page($agent)->assertInertia(fn ($p) => $p->where('canFile', true));
        $this->get('/institution-maps/judiciary/'.Str::uuid())->assertNotFound();
    }
}
