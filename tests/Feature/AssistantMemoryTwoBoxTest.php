<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\Assistant\Memories;
use App\Services\AuditService;
use App\Services\Consent\ConsentLedger;
use App\Services\Links\JoinLinks;
use App\Services\OwnSync\OwnSync;
use App\Services\OwnSync\OwnSyncStores;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\MeshBoxes;
use Tests\TestCase;

/**
 * W-0517 (with W-0531) - the assistant memory store follows its person to their other box.
 *
 * Home box and car box are two sqlite databases, each with its own node identity and its own
 * application key (MeshBoxes). Ann has an account on each. The car box is her own box of the
 * home box (an own-box link). Every message is the real signed request, answered by the real
 * route on the other box. A note written at home is read in the car. A note changed or added
 * in the car is at home. A note deleted at home is removed in the car. The text is sealed on
 * each box with that box's own key: no box stores readable text.
 */
class AssistantMemoryTwoBoxTest extends TestCase
{
    use MeshBoxes;

    /** @var array<string, User> Ann on each box */
    private array $ann = [];

    /** @var array<string, string> the own-box link on each box */
    private array $link = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->mock(AuditService::class, function ($m) {
            $m->shouldReceive('append')->andReturnUsing(fn () => new AuditEntry);
        });
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, ThrottleRequests::class]);
        $this->makeBoxes(['home' => ['Home box', 'https://home.example.test'], 'car' => ['Car box', 'https://car.example.test']]);
        $this->boxesKnowEachOther('home', 'car');
        // Ann has an account on each box. In the car she asked for a link to herself at home, as her own box, and approved it at home.
        $wire = (string) Str::uuid();
        $scopes = json_encode(['calendar', 'datastore']);
        foreach (['home' => 'car', 'car' => 'home'] as $box => $other) {
            $this->on($box, function () use ($box, $other, $wire, $scopes) {
                $id = (string) Str::uuid();
                DB::table('users')->insert(['id' => $id, 'name' => 'Ann', 'email' => "ann@$box.example.test", 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);
                $this->ann[$box] = User::query()->findOrFail($id);
                $this->link[$box] = (string) Str::uuid();
                DB::table('peer_links')->insert(['id' => $this->link[$box], 'wire_id' => $wire, 'join_request_id' => (string) Str::uuid(),
                    'direction' => $box === 'home' ? 'incoming' : 'outgoing', 'kind' => 'person', 'target_id' => $box === 'home' ? $id : null,
                    'target_label' => $box === 'home' ? 'Ann' : 'ann@home.example.test', 'requester_user_id' => $box === 'car' ? $id : null, 'requester_name' => 'Ann',
                    'peer_server_id' => $this->boxIds[$other]['server_id'], 'peer_name' => $this->boxIds[$other]['name'], 'scopes' => $scopes,
                    'status' => 'active', 'own_box' => true, 'created_at' => now(), 'updated_at' => now()]);
            });
        }
        // At home Ann lets her car box sync her calendar and her tasks, as the approval of an own box did before this row.
        $this->on('home', function () {
            foreach (['calendar', 'tasks'] as $store) {
                $this->actingAs($this->ann['home'])->postJson("/settings/own-sync/{$this->link['home']}/allow", ['store' => $store])->assertOk();
            }
        });
        $this->useBox('home');
        app('auth')->forgetGuards();
    }

    protected function tearDown(): void
    {
        $this->endBoxes();
        parent::tearDown();
    }

    protected function boxServices(): array
    {
        return [JoinLinks::class, ConsentLedger::class, OwnSync::class, OwnSyncStores::class, Memories::class];
    }

    protected function boxTables(string $box): void
    {
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->boolean('is_operator')->default(false);
            $t->uuid('home_server_id')->nullable();
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->uuid('agent_user_id')->nullable();
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('org_staff_grants', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('grantee_user_id');
            $t->string('task');
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->string('map_mode')->nullable();
            $t->string('time_mode')->nullable();
            $t->integer('setup_step_completed')->default(0);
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
            $t->timestampTz('last_heartbeat_at')->nullable();
            $t->timestampTz('trust_established_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_12_140000_owned_credentials',
            '2026_12_13_120000_create_households', '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_26_120000_peer_contact_times',
            '2027_01_07_170000_create_folder_shares_and_own_sync', '2026_12_14_100000_household_decision_rule_and_successor',
            '2026_12_15_110000_household_relationship_roles_and_link_invites', '2026_12_18_110000_create_consent_ledger', '2026_12_25_160000_join_approval',
            '2027_01_05_130000_create_peer_refusals', '2027_01_08_130000_satellite_node', '2026_12_18_180000_create_own_sync_held',
            '2026_12_16_100000_create_assistant_memories', '2026_12_23_170000_create_store_policies', '2026_12_28_130000_assistant_memory_source_turn_and_auto_kinds',
            '2027_01_25_100000_assistant_memory_store_source_and_removal_mark'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
    }

    /** Ann presses "Sync now" on one box. Returns what moved. */
    private function sync(string $box): array
    {
        return $this->on($box, fn () => $this->actingAs($this->ann[$box])->postJson("/settings/own-sync/{$this->link[$box]}/run")->assertOk()->json('result'));
    }

    /** The notes Ann reads on the memory page of one box: id => text. */
    private function notes(string $box): array
    {
        return $this->on($box, fn () => collect($this->actingAs($this->ann[$box])->getJson('/settings/memory/list')->assertOk()->json('memories'))->pluck('text', 'id')->all());
    }

    public function test_notes_follow_the_person_to_the_other_box_and_a_deleted_note_is_removed_there(): void
    {
        // At home Ann writes a note. Her car box may not sync her notes yet: nothing moves, and nothing fails.
        $first = $this->on('home', fn () => app(Memories::class)->keep((string) $this->ann['home']->id, 'I like oolong tea'));
        $this->assertSame([], $this->notes('car'));
        $this->assertSame(0, $this->sync('car')['received']);
        $this->assertSame([], $this->notes('car'));

        // Ann allows it at home, on the page of her own boxes.
        $this->on('home', fn () => $this->actingAs($this->ann['home'])->postJson("/settings/own-sync/{$this->link['home']}/allow", ['store' => 'assistant_memory'])
            ->assertOk()->assertJsonPath('state.links.0.allowed', ['calendar', 'tasks', 'assistant_memory']));

        // In the car she presses Sync now. The note is there, with the same id, sealed with the key of the car box.
        $moved = $this->sync('car');
        $this->assertSame(1, $moved['received']);
        $this->assertContains('assistant_memory', $moved['stores']);
        $this->assertSame([$first['id'] => 'I like oolong tea'], $this->notes('car'));
        $homeRow = $this->on('home', fn () => DB::table('assistant_memories')->where('id', $first['id'])->first());
        $carRow = $this->on('car', fn () => DB::table('assistant_memories')->where('id', $first['id'])->first());
        $this->assertSame((string) $this->ann['car']->id, (string) $carRow->user_id, 'the note belongs to Ann on the car box');
        $this->assertNotSame($homeRow->ciphertext, $carRow->ciphertext);
        foreach ([$homeRow, $carRow] as $row) {
            $this->assertStringNotContainsString('oolong', $row->ciphertext.$row->wrapped_key, 'no box stores readable text');
        }
        // The assistant in the car recalls it.
        $this->assertSame([$first['id']], $this->on('car', fn () => array_column(app(Memories::class)->recall((string) $this->ann['car']->id, 'oolong tea'), 'id')));
        // A second sync moves nothing.
        $again = $this->sync('car');
        $this->assertSame([0, 0], [$again['sent'], $again['received']]);

        // In the car Ann changes the note, pins it and adds a second one. After a sync both are at home.
        $this->travel(5)->seconds();
        $second = $this->on('car', function () use ($first) {
            $this->actingAs($this->ann['car'])->patchJson("/settings/memory/{$first['id']}", ['text' => 'I like green tea', 'pinned' => true])->assertOk();

            return app(Memories::class)->keep((string) $this->ann['car']->id, 'The spare key is with the neighbour');
        });
        $this->assertSame(2, $this->sync('car')['sent']);
        $this->assertEqualsCanonicalizing([$first['id'] => 'I like green tea', $second['id'] => 'The spare key is with the neighbour'], $this->notes('home'));
        $this->assertTrue((bool) $this->on('home', fn () => DB::table('assistant_memories')->where('id', $first['id'])->value('pinned')));

        // At home Ann deletes the first note. Its text is gone at once. A mark stays for the car box.
        $this->travel(5)->seconds();
        $this->on('home', fn () => $this->actingAs($this->ann['home'])->deleteJson("/settings/memory/{$first['id']}")->assertOk());
        $this->assertSame([$second['id'] => 'The spare key is with the neighbour'], $this->notes('home'));
        $mark = $this->on('home', fn () => DB::table('assistant_memories')->where('id', $first['id'])->first());
        $this->assertSame(['', ''], [$mark->ciphertext, $mark->wrapped_key]);
        $this->assertNotNull($mark->deleted_at);
        // The car still holds it until the next sync. Then it is removed there too, text and all.
        $this->assertArrayHasKey($first['id'], $this->notes('car'));
        $this->sync('car');
        $this->assertSame([$second['id'] => 'The spare key is with the neighbour'], $this->notes('car'));
        $gone = $this->on('car', fn () => DB::table('assistant_memories')->where('id', $first['id'])->first());
        $this->assertSame(['', ''], [$gone->ciphertext, $gone->wrapped_key]);
        $this->assertSame([], $this->on('car', fn () => app(Memories::class)->recall((string) $this->ann['car']->id, 'green tea')));
        // The deleted note does not come back with a later sync from either side.
        $this->travel(5)->seconds();
        $this->sync('car');
        $this->assertSame([$second['id'] => 'The spare key is with the neighbour'], $this->notes('home'));
        $this->assertSame([$second['id'] => 'The spare key is with the neighbour'], $this->notes('car'));
    }

    public function test_a_note_from_a_shared_store_stays_closed_on_a_box_that_cannot_show_the_person_may_read_that_store(): void
    {
        $this->on('home', fn () => $this->actingAs($this->ann['home'])->postJson("/settings/own-sync/{$this->link['home']}/allow", ['store' => 'assistant_memory'])->assertOk());
        // At home Ann is in a household, and a note of hers came from the household notes.
        $household = (string) Str::uuid();
        $note = $this->on('home', function () use ($household) {
            DB::table('households')->insert(['id' => $household, 'name' => 'Home', 'created_by' => $this->ann['home']->id, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $household, 'user_id' => $this->ann['home']->id, 'role' => 'adult',
                'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            $kept = app(Memories::class)->keep((string) $this->ann['home']->id, 'The gate code is on the fridge');
            DB::table('assistant_memories')->where('id', $kept['id'])->update(['from_stores' => json_encode([['store' => 'household_notes', 'kind' => 'household', 'id' => $household]])]);

            return $kept;
        });
        $this->assertSame([$note['id'] => 'The gate code is on the fridge'], $this->notes('home'));

        // The note travels with the name of its source store. The car box holds no membership of that household: the note is closed there.
        $this->assertSame(1, $this->sync('car')['received']);
        $onCar = $this->on('car', fn () => $this->actingAs($this->ann['car'])->getJson('/settings/memory/list')->assertOk()->json('memories.0'));
        $this->assertSame([$note['id'], '', false, 'lost'], [$onCar['id'], $onCar['text'], $onCar['readable'], $onCar['closed']]);
        $this->assertSame([], $this->on('car', fn () => app(Memories::class)->recall((string) $this->ann['car']->id, 'gate code')));

        // Ann leaves the household at home. The note is closed at home too. A sync opens it on neither box.
        $this->on('home', fn () => DB::table('household_members')->where('household_id', $household)->update(['status' => 'left', 'updated_at' => now()]));
        $this->sync('car');
        $this->assertSame([$note['id'] => ''], $this->notes('home'));
        $this->assertSame([$note['id'] => ''], $this->notes('car'));
    }
}
