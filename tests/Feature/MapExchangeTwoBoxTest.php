<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Atlas\AtlasPeople;
use App\Services\Atlas\AtlasPoints;
use App\Services\Atlas\MapChoiceMove;
use App\Services\Atlas\MapChoices;
use App\Services\Atlas\MapEntryClean;
use App\Services\Atlas\MapExchange;
use App\Services\Atlas\MapLayer;
use App\Services\Atlas\MapSquare;
use App\Services\Atlas\MapView;
use App\Services\Atlas\MapViewer;
use App\Services\Atlas\PlaceFacts;
use App\Services\Atlas\SpokenMapChoice;
use App\Services\Mesh\MeshHealth;
use App\Services\Mesh\WaitingDeliveries;
use App\Services\Node\ReachDocument;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\MeshBoxes;
use Tests\TestCase;

/**
 * W-1116, the map entries between two linked boxes and the read of the map (MeshBoxes).
 *
 * Ash box and Birch box are two sqlite databases, each with its own node identity. Every message
 * between them is the real signed request, answered by the real route on the other box. A resident of
 * Ash box chooses an area, a closer square and hidden in turn. A stranger and a signed-in person on
 * each box read the map after each choice. The entry leaves Birch box when it is hidden, also when
 * Birch box was switched off at that moment.
 */
class MapExchangeTwoBoxTest extends TestCase
{
    use MeshBoxes;

    /** @var array<string, string> name => id, the same places on both boxes */
    private array $place = [];

    private User $mara;

    private User $reader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, ThrottleRequests::class]);
        foreach (['planet', 'land', 'town', 'hamlet'] as $name) {
            $this->place[$name] = (string) Str::uuid();
        }
        app()->instance(PlaceFacts::class, new class($this->place) extends PlaceFacts
        {
            public function __construct(private readonly array $place) {}

            public function areaKm2(string $placeId): ?float
            {
                return [$this->place['town'] => 400.0, $this->place['hamlet'] => 90.0, $this->place['land'] => 90000.0][$placeId] ?? null;
            }

            public function touches(string $placeId, MapSquare $square): bool
            {
                return true;
            }

            public function bounds(array $ids): array
            {
                $known = [$this->place['town'] => ['south' => 48.0, 'west' => 16.0, 'north' => 48.4, 'east' => 16.6]];

                return array_intersect_key($known, array_flip($ids));
            }
        });
        $this->makeBoxes(['a' => ['Ash box', 'https://box-a.example.test'], 'b' => ['Birch box', 'https://box-b.example.test']]);
        $this->boxesKnowEachOther('a', 'b');
        $this->reader = $this->on('b', fn () => $this->person('Rolf'));
        $this->useBox('a');
        $this->mara = $this->person('Mara', 'hamlet');
    }

    protected function tearDown(): void
    {
        $this->endBoxes();
        parent::tearDown();
    }

    protected function boxServices(): array
    {
        return [MapChoices::class, MapExchange::class, MapLayer::class, AtlasPeople::class, AtlasPoints::class, MeshHealth::class, WaitingDeliveries::class, ReachDocument::class];
    }

    protected function boxTables(string $box): void
    {
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->json('languages')->nullable();
            $t->string('locale')->nullable();
            $t->boolean('is_operator')->default(false);
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('parent_id')->nullable();
            $t->string('name');
            $t->integer('adm_level');
            $t->bigInteger('population')->nullable();
            $t->softDeletesTz();
        });
        foreach ([['planet', null, 0, 8000000], ['land', 'planet', 1, 900000], ['town', 'land', 2, 40000], ['hamlet', 'town', 3, 900]] as [$name, $up, $level, $people]) {
            DB::table('jurisdictions')->insert(['id' => $this->place[$name], 'parent_id' => $up ? $this->place[$up] : null, 'name' => ucfirst($name), 'adm_level' => $level, 'population' => $people]);
        }
        Schema::create('residency_confirmations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('jurisdiction_id');
            $t->boolean('is_active')->default(true);
        });
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('type')->nullable();
            $t->uuid('jurisdiction_id')->nullable();
            $t->uuid('agent_user_id')->nullable();
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->string('tree_name')->nullable();
            $t->uuid('server_id')->nullable();
            $t->text('public_key')->nullable();
            $t->text('private_key_encrypted')->nullable();
            $t->timestampTz('signing_key_generated_at')->nullable();
            $t->boolean('federation_enabled')->default(false);
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('federation_peers', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('server_id');
            $t->string('name')->nullable();
            $t->string('url')->nullable();
            $t->text('public_key')->nullable();
            $t->string('status')->default('discovered');
            $t->string('relation')->nullable();
            $t->text('metadata')->nullable();
            $t->timestampTz('last_answer_at')->nullable();
            $t->timestampTz('last_received_at')->nullable();
            $t->string('last_error')->nullable();
            $t->timestampTz('last_error_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2027_01_04_210000_create_atlas_boot_tables', '2027_02_03_100000_create_map_choices', '2027_02_03_110000_create_map_entry_exchange'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
    }

    private function person(string $name, ?string $home = null, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name.' Legalname', 'display_name' => $name, 'email' => strtolower($name).'@example.test',
            'password' => Hash::make('sample'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);
        for ($at = $home; $at !== null; $at = ['hamlet' => 'town', 'town' => 'land', 'land' => 'planet', 'planet' => null][$at]) {
            DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $id, 'jurisdiction_id' => $this->place[$at], 'is_active' => true]);
        }

        return User::query()->findOrFail($id);
    }

    /** The choice of Mara, made on the page of Ash box. */
    private function choose(array $in): void
    {
        $this->actingAs($this->mara)->putJson('/settings/map/choice', ['type' => 'person', 'id' => (string) $this->mara->id] + $in)->assertOk();
        app('auth')->forgetGuards();
    }

    private function area(string $audience, array $more = []): void
    {
        $this->choose($more + ['level' => 'area', 'place_id' => $this->place['town'], 'audience' => $audience, 'fields' => ['name', 'note'], 'note' => 'I like maps', 'confirm_public' => true]);
    }

    private function squareIn(): array
    {
        $s = MapSquare::at(48.2101, 16.3702, 2);

        return ['km' => $s->km, 'row' => $s->row, 'col' => $s->col];
    }

    /** What a page of the box answers for a view, as a stranger or as a signed-in person. */
    private function seen(string $box, ?User $as = null, array $view = ['south' => 40, 'west' => 10, 'north' => 55, 'east' => 25]): array
    {
        return $this->on($box, function () use ($as, $view) {
            app('auth')->forgetGuards();
            if ($as !== null) {
                $this->actingAs($as);
            }
            $r = $this->getJson('/atlas/entries?'.http_build_query($view))->assertOk();
            $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
            app('auth')->forgetGuards();

            return $r->json('entries');
        });
    }

    private function held(): int
    {
        return $this->on('b', fn () => DB::table('map_entries_held')->whereNotNull('entry')->count());
    }

    public function test_area_square_and_hidden_in_turn_and_each_reader_sees_only_what_was_chosen(): void
    {
        // An area for linked boxes: signed-in people on both boxes, no stranger anywhere.
        $this->area('linked');
        $this->assertSame([], $this->seen('a'));
        $this->assertSame([], $this->seen('b'));
        $here = $this->seen('a', $this->person('Ida'))[0];
        $there = $this->seen('b', $this->reader)[0];
        $this->assertSame(['Mara', 'I like maps', 'Town'], [$here['name'], $here['note'], $here['place']['name']]);
        $this->assertSame(['Mara', 'I like maps', 'Town', 'Ash box'], [$there['name'], $there['note'], $there['place']['name'], $there['box']]);
        $this->assertArrayNotHasKey('box', $here);
        $this->assertArrayNotHasKey('audience', $there);

        // A closer square for everybody, with nothing ticked.
        $this->choose(['level' => 'square', 'square' => $this->squareIn(), 'audience' => 'public', 'fields' => [], 'confirm_public' => true]);
        foreach ([$this->seen('a'), $this->seen('b'), $this->seen('b', $this->reader)] as $list) {
            $this->assertCount(1, $list);
            $this->assertSame('square', $list[0]['level']);
            $this->assertGreaterThanOrEqual(MapSquare::MIN_KM, $list[0]['square']['km']);
            $this->assertArrayNotHasKey('place', $list[0]);
            $this->assertArrayNotHasKey('name', $list[0]);
            $this->assertArrayNotHasKey('note', $list[0]);
        }

        // Hidden: it left both boxes with the answer to the person.
        $this->choose(['level' => 'hidden']);
        $this->assertSame([], $this->seen('a', $this->person('Olga')));
        $this->assertSame([], $this->seen('b', $this->reader));
        $this->assertSame(0, $this->held());
        $this->assertSame(0, DB::table('map_entry_sends')->count());
        $row = $this->on('b', fn () => (array) DB::table('map_entries_held')->first());
        foreach (['entry', 'audience', 'south', 'west', 'north', 'east'] as $column) {
            $this->assertNull($row[$column], $column);
        }
    }

    public function test_what_is_opened_to_people_of_one_box_never_leaves_it(): void
    {
        $this->area('signed_in');
        $this->assertCount(1, $this->seen('a', $this->person('Ida')));
        $this->assertSame([], $this->carried);
        $this->assertSame(0, DB::table('map_entry_sends')->count());
        // Opened to linked boxes and then closed to them again.
        $this->area('linked');
        $this->assertSame(1, $this->held());
        $this->area('signed_in');
        $this->assertSame(0, $this->held());
        $this->assertCount(1, $this->seen('a', $this->mara));
    }

    public function test_a_box_that_was_away_gets_the_removal_when_it_is_back(): void
    {
        $this->area('linked');
        $this->assertSame(1, $this->held());
        $this->boxDown['b'] = true;
        $this->choose(['level' => 'hidden']);
        $this->assertSame(1, $this->held(), 'the box is off, so its copy is still there');
        $this->assertSame('remove', DB::table('map_entry_sends')->value('owed'));
        $this->assertSame([['kind' => 'map_entry', 'count' => 1]], array_map(fn ($w) => ['kind' => $w['kind'], 'count' => $w['count']], app(WaitingDeliveries::class)->byNode()[$this->boxIds['b']['server_id']]));
        $this->boxDown['b'] = false;
        // The pass of a minute leaves a box that just failed alone. The next pass after the rest reaches it.
        $this->assertSame(0, app(MapExchange::class)->deliver());
        $this->travel(6)->minutes();
        $this->artisan('atlas:map-entries')->assertSuccessful();
        $this->assertSame(0, $this->held());
        $this->assertSame(0, DB::table('map_entry_sends')->count());
    }

    public function test_an_entry_first_made_while_the_box_was_away_arrives_later_and_retry_does_not_wait(): void
    {
        $this->boxDown['b'] = true;
        $this->area('linked');
        $this->assertSame('put', DB::table('map_entry_sends')->value('owed'));
        $this->boxDown['b'] = false;
        app(MeshHealth::class)->retry($this->boxIds['b']['server_id']);
        $this->assertSame(1, $this->held());
        $this->assertNull(DB::table('map_entry_sends')->value('owed'));
    }

    public function test_a_move_of_the_home_takes_the_entry_back_on_the_other_box_too(): void
    {
        $this->area('linked');
        app(MapChoiceMove::class)->residenceChanged((string) $this->mara->id);
        $this->artisan('atlas:map-entries')->assertSuccessful();
        $this->assertSame(0, $this->held());
    }

    public function test_an_entry_ends_after_seven_days_unless_it_is_sent_again(): void
    {
        $this->area('linked');
        $sent = count($this->carried);
        $this->assertSame(0, app(MapExchange::class)->deliver(), 'nothing changed, so nothing goes');
        $this->assertCount($sent, $this->carried);
        $this->travel(4)->days();
        $this->assertSame(1, app(MapExchange::class)->deliver(), 'sent again before its end');
        $this->travel(6)->days();
        $this->assertCount(1, $this->seen('b', $this->reader));
        // Ash box is silent from here on. The copy ends by itself.
        $this->travel(2)->days();
        $this->assertSame([], $this->seen('b', $this->reader));
        $this->on('b', fn () => app(MapExchange::class)->prune());
        $this->assertSame(0, $this->on('b', fn () => DB::table('map_entries_held')->count()));
    }

    public function test_a_blocked_or_unlinked_box_shows_nothing_from_the_same_moment(): void
    {
        $this->area('linked');
        $this->assertCount(1, $this->seen('b', $this->reader));
        $this->on('b', fn () => DB::table('federation_peers')->update(['status' => 'departed']));
        $this->assertSame([], $this->seen('b', $this->reader));
    }

    public function test_an_older_message_never_brings_a_hidden_entry_back(): void
    {
        $this->area('linked');
        $id = (string) DB::table('map_choices')->value('id');
        $entry = app(MapChoices::class)->forBoxes([$id])['entries'][$id];
        $old = (int) DB::table('map_entry_sends')->value('seq');
        $this->choose(['level' => 'hidden']);
        $this->on('b', function () use ($id, $entry, $old) {
            [$status] = $this->receive([['op' => 'put', 'id' => $id, 'seq' => $old, 'until' => now()->addDay()->timestamp, 'entry' => $entry]]);
            $this->assertSame(200, $status);
        });
        $this->assertSame(0, $this->held());
    }

    public function test_a_removal_that_comes_before_its_entry_still_wins(): void
    {
        $this->useBox('b');
        $id = (string) Str::uuid();
        $put = fn (int $seq) => ['op' => 'put', 'id' => $id, 'seq' => $seq, 'until' => now()->addDays(3)->timestamp,
            'entry' => ['type' => 'person', 'level' => 'square', 'square' => $this->squareIn(), 'audience' => 'public']];
        // The first message took too long on its way. The word that the entry is gone overtook it.
        $this->receive([['op' => 'remove', 'id' => $id, 'seq' => 20]]);
        $this->receive([$put(10)]);
        $this->assertSame([], $this->seen('b'));
        $this->receive([$put(30)]);
        $this->assertCount(1, $this->seen('b'));
    }

    public function test_a_person_cannot_be_found_again_by_the_id_of_an_older_entry(): void
    {
        $this->area('public');
        $named = $this->seen('b')[0];
        $this->assertSame('Mara', $named['name']);
        $this->choose(['level' => 'square', 'square' => $this->squareIn(), 'audience' => 'public', 'fields' => [], 'confirm_public' => true]);
        foreach (['a', 'b'] as $box) {
            $this->assertCount(1, $this->seen($box));
            $this->assertNotSame($named['id'], $this->seen($box)[0]['id']);
        }
        $this->assertSame(1, $this->held(), 'the older entry left the other box');
        $this->assertSame(1, DB::table('map_choices')->count());
    }

    public function test_an_area_has_the_name_of_the_map_data_of_the_box_that_shows_it(): void
    {
        $this->useBox('b');
        $entry = ['type' => 'person', 'level' => 'area', 'audience' => 'public'];
        $this->receive([
            ['op' => 'put', 'id' => (string) Str::uuid(), 'seq' => 1, 'until' => now()->addDay()->timestamp, 'entry' => $entry + ['place' => ['id' => $this->place['town'], 'name' => 'Capital city']]],
            ['op' => 'put', 'id' => (string) Str::uuid(), 'seq' => 1, 'until' => now()->addDay()->timestamp, 'entry' => $entry + ['place' => ['id' => (string) Str::uuid(), 'name' => 'Far town']]],
        ]);
        $this->assertEqualsCanonicalizing(['Town', 'Far town'], array_column(array_column($this->seen('b'), 'place'), 'name'));
    }

    public function test_the_status_page_says_how_long_an_entry_waits(): void
    {
        $this->boxDown['b'] = true;
        $this->area('linked');
        $since = DB::table('map_entry_sends')->value('updated_at');
        $this->travel(20)->minutes();
        app(MapExchange::class)->deliver();
        $this->assertSame($since, DB::table('map_entry_sends')->value('updated_at'), 'a new try does not start the wait again');
    }

    /** A message as Ash box would send it, handed to the service of the box in place. */
    private function receive(array $ops): array
    {
        $peer = FederationPeer::query()->firstOrFail();
        $sealed = \App\Services\Federation\InstanceIdentityService::sealTo($this->boxIds['b']['public'], json_encode(['entries' => $ops]));

        return app(MapExchange::class)->receive($peer, ['version' => 1, 'sealed' => $sealed]);
    }

    public function test_nothing_a_box_sends_gets_a_finer_position_a_foreign_link_or_an_unknown_field_in(): void
    {
        $this->useBox('b');
        $id = (string) Str::uuid();
        $base = ['type' => 'person', 'audience' => 'public', 'name' => "Mal\u{202E}ice\nX", 'lat' => 48.21017, 'position' => [16.37021, 48.21017], 'picture' => 'https://box-a.example.test/p.png'];
        $put = fn (array $entry) => ['op' => 'put', 'id' => $id, 'seq' => random_int(1, 9) + (int) DB::table('map_entries_held')->max('seq'), 'until' => now()->addYear()->timestamp, 'entry' => $entry + $base];

        // A size the grid does not have, and an area this box knows as too small.
        $this->receive([$put(['level' => 'square', 'square' => ['km' => 1, 'row' => 5, 'col' => 5]])]);
        $this->assertSame(0, DB::table('map_entries_held')->count());
        $this->receive([$put(['level' => 'area', 'place' => ['id' => $this->place['hamlet'], 'name' => 'Hamlet']])]);
        $this->assertSame([], $this->seen('b'));

        $sq = $this->squareIn();
        $this->receive([$put(['level' => 'square', 'card' => 'https://elsewhere.example.test/x',
            'square' => $sq + ['bounds' => ['south' => 48.21017, 'west' => 16.37021, 'north' => 48.21018, 'east' => 16.37022]]])]);
        $entry = $this->seen('b')[0];
        $this->assertSame('Mal ice X', $entry['name']);
        $this->assertSame(['box', 'id', 'level', 'name', 'square', 'type'], collect($entry)->keys()->sort()->values()->all());
        $this->assertSame((new MapSquare($sq['km'], $sq['row'], $sq['col']))->bounds(), array_map('floatval', $entry['square']['bounds']));
        $kept = json_encode(DB::table('map_entries_held')->get());
        $this->assertStringNotContainsString('48.21017', $kept);
        $this->assertStringNotContainsString('16.37021', $kept);
        // The end date is this box's own limit, not the year that was asked for.
        $this->assertTrue(\Illuminate\Support\Carbon::parse(DB::table('map_entries_held')->value('expires_at'))->lte(now()->addDays(MapExchange::LIFE_DAYS)));

        foreach ([['sealed' => 'x'], [], ['sealed' => ['a']]] as $bad) {
            $this->assertSame(422, app(MapExchange::class)->receive(FederationPeer::query()->firstOrFail(), $bad)[0]);
        }
        $this->assertSame(422, $this->receive([['op' => 'put', 'id' => 'x', 'seq' => 1]])[0]);
        $this->assertSame(422, $this->receive(array_fill(0, MapExchange::BATCH + 1, $put(['level' => 'area'])))[0]);
    }

    public function test_the_card_link_names_the_address_other_boxes_know(): void
    {
        config(['cga.reach.self_url' => null, 'cga.federation_self_url' => null]);
        $this->area('linked', ['fields' => ['name', 'card']]);
        $entry = $this->seen('b', $this->reader)[0];
        $url = \App\Services\Node\SelfAddress::url();
        if ($url === null || MapEntryClean::hosts([$url]) !== ['box-a.example.test']) {
            $this->assertArrayNotHasKey('card', $entry, 'a link to a name this box does not know as the sender is dropped');
        }
        $this->assertSame('https://box-a.example.test/people/card?who=1', MapEntryClean::entry(['id' => (string) Str::uuid(), 'type' => 'person', 'level' => 'square',
            'square' => $this->squareIn(), 'card' => 'https://box-a.example.test/people/card?who=1'], ['box-a.example.test'])['card']);
    }

    public function test_the_reach_document_names_a_node_only_when_it_is_open_to_everybody(): void
    {
        $op = $this->person('Opal', null, true);
        $choose = fn (string $audience) => $this->assertNull(app(MapChoices::class)->choose($op, 'node', 'self',
            ['level' => 'area', 'place_id' => $this->place['town'], 'audience' => $audience, 'fields' => ['name', 'kind']]));
        $reach = app(ReachDocument::class);
        $this->assertArrayNotHasKey('map_entry', $reach->self());
        $choose('linked');
        $this->assertArrayNotHasKey('map_entry', $reach->self());
        $choose('public');
        $envelope = $reach->envelope();
        $this->assertSame('Town', json_decode($envelope['payload'], true)['map_entry']['place']['name']);

        // Birch box reads the document. A stranger there sees the node, and no longer than seven days.
        $this->on('b', function () use ($envelope) {
            $doc = app(ReachDocument::class)->open($envelope, $this->boxIds['a']['server_id'], $this->boxIds['a']['public'])['document'];
            app(ReachDocument::class)->remember($this->boxIds['a']['server_id'], $doc);
        });
        $this->assertSame(['Ash box', 'node'], [$this->seen('b')[0]['box'], $this->seen('b')[0]['type']]);
        $this->assertSame([], $this->seen('b', null, ['south' => -40, 'west' => 100, 'north' => -10, 'east' => 150]), 'not in view');
        $this->assertCount(1, $this->seen('b'));

        // The channel brings the same entry, and then the word that it is gone. The document read before does not bring it back.
        app(MapExchange::class)->deliver();
        $this->assertCount(1, $this->seen('b'));
        $this->assertNull(app(MapChoices::class)->hide($op, 'node', 'self'));
        app(MapExchange::class)->deliver();
        $this->assertSame([], $this->seen('b'));
        $this->assertArrayNotHasKey('map_entry', $reach->self());
        $this->on('b', fn () => $this->assertArrayNotHasKey('map_entry', FederationPeer::query()->firstOrFail()->metadata['reach']));
    }

    public function test_a_read_holds_what_is_in_view_with_a_limit_and_no_hint_of_a_hidden_entry(): void
    {
        $this->area('public');
        $far = ['south' => -40, 'west' => 100, 'north' => -10, 'east' => 150];
        $this->assertSame([], $this->seen('a', null, $far));
        // A view across the date line holds both of its sides, and a view dragged around the world is the same place.
        $this->assertSame([], $this->seen('a', null, ['south' => 40, 'west' => 170, 'north' => 55, 'east' => 190]));
        $this->assertCount(1, $this->seen('a', null, ['south' => 40, 'west' => 370, 'north' => 55, 'east' => 385]));
        $this->assertCount(1, $this->seen('a', null, ['south' => 40, 'west' => 100, 'north' => 55, 'east' => 380]));
        foreach ([['south' => 40], ['south' => 50, 'west' => 1, 'north' => 40, 'east' => 2], ['south' => 'x', 'west' => 1, 'north' => 2, 'east' => 3]] as $bad) {
            $this->getJson('/atlas/entries?'.http_build_query($bad))->assertStatus(422);
        }
        // Nothing hidden shows in the answer of a stranger: it is the same as with no entry at all.
        $empty = $this->getJson('/atlas/entries?'.http_build_query($far))->json();
        $this->area('signed_in');
        $this->assertSame($empty, $this->getJson('/atlas/entries?south=40&west=10&north=55&east=25')->json());

        $row = (array) DB::table('map_choices')->first();
        for ($i = 0; $i < 3; $i++) {
            $p = $this->person('P'.$i, 'hamlet');
            DB::table('map_choices')->insert(['id' => (string) Str::uuid(), 'subject_id' => (string) $p->id, 'user_id' => (string) $p->id, 'audience' => 'public'] + $row);
        }
        $two = app(MapLayer::class)->read(MapViewer::stranger(), MapView::of(40, 10, 55, 25), 2);
        $this->assertSame([2, true], [count($two['entries']), $two['more']]);
        $this->assertFalse(app(MapLayer::class)->read(MapViewer::stranger(), MapView::of(40, 10, 55, 25), 3)['more'], 'the fourth one is hidden from a stranger, so nothing is said of more');
    }

    public function test_the_assistant_tells_who_shows_as_this_person_sees_it(): void
    {
        $this->area('linked');
        $tool = fn (User $u, array $args = []) => app(SpokenMapChoice::class)->who((string) $u->id, $args)['text'];
        $this->on('b', function () use ($tool) {
            $all = 'On the map you can see this. People: 1. Organizations: 0. Boxes: 0. Names: Mara.';
            $town = 'In Town you can see this. People: 1. Organizations: 0. Boxes: 0. Names: Mara.';
            $this->assertSame($all, $tool($this->reader, ['text' => 'who is on the map']));
            $this->assertSame($town, $tool($this->reader, ['text' => 'who is on the map in Town?']));
            $this->assertSame($town, $tool($this->reader, ['place' => 'town']));
            $this->assertSame('Nobody shows on the map to you in Land.', $tool($this->reader, ['place' => 'Land']));
        });
        $this->choose(['level' => 'hidden']);
        $this->on('b', fn () => $this->assertSame('Nobody shows on the map to you now.', $tool($this->reader)));
    }

    public function test_a_message_with_no_valid_signature_is_refused(): void
    {
        $this->on('b', fn () => $this->postJson('/api/federation/map-entries', ['sealed' => 'x'])->assertStatus(401));
        $this->assertSame(0, $this->held());
        Cache::flush();
    }
}
