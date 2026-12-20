<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Consent\ConsentLedger;
use App\Services\Links\JoinLinks;
use App\Services\Mesh\MeshHealth;
use App\Services\Mesh\PeerContact;
use App\Services\Mesh\WaitingDeliveries;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\MeshBoxes;
use Tests\TestCase;

/**
 * W-0619 - the mesh health page, with two boxes in one test (MeshBoxes).
 *
 * Ash box and Birch box are two sqlite databases, each with its own node identity. Every message
 * between them is the real signed request, answered by the real route on the other box. The
 * page of Ash box lists Birch box, the time of the last contact and the deliveries that wait.
 * Birch box is switched off: the deliveries show as waiting. It is switched on and the operator
 * presses Retry: the deliveries are on Birch box.
 */
class MeshHealthTwoBoxTest extends TestCase
{
    use MeshBoxes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, ThrottleRequests::class]);
        $this->makeBoxes(['a' => ['Ash box', 'https://box-a.example.test'], 'b' => ['Birch box', 'https://box-b.example.test']]);
        $this->boxesKnowEachOther('a', 'b');
        $this->useBox('a');
    }

    protected function tearDown(): void
    {
        $this->endBoxes();
        parent::tearDown();
    }

    protected function boxServices(): array
    {
        return [JoinLinks::class, ConsentLedger::class, MeshHealth::class, WaitingDeliveries::class, PeerContact::class];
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
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_12_13_120000_create_households', '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_18_110000_create_consent_ledger',
            '2026_12_25_150000_create_node_connections', '2026_12_26_120000_peer_contact_times'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
    }

    private function person(string $box, string $email, bool $operator = false): User
    {
        return $this->on($box, function () use ($email, $operator) {
            $id = (string) Str::uuid();
            DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'),
                'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

            return User::query()->findOrFail($id);
        });
    }

    public function test_the_page_lists_the_other_box_its_last_contact_and_what_waits_and_retry_delivers_when_it_is_on_again(): void
    {
        $ann = $this->person('a', 'ann@example.test', true);
        $bo = $this->person('a', 'bo@example.test');
        $kim = $this->person('b', 'kim@example.test');
        $this->person('b', 'lee@example.test');
        $this->travelTo(now()->startOfSecond());
        $linked = now();

        // Bo on Ash box asks Kim on Birch box for a link. Kim approves on Birch box. Both boxes hold the link.
        $this->actingAs($bo)->postJson('/node/links/requests', ['kind' => 'person', 'peer_id' => $this->boxIds['b']['peer_id'], 'target' => 'kim@example.test',
            'scopes' => ['calendar', 'datastore']])->assertOk();
        $this->on('b', function () use ($kim) {
            $id = (string) DB::table('join_requests')->where('direction', 'incoming')->where('status', 'pending')->value('id');
            $this->assertNotSame('', $id, 'the request arrived on Birch box');
            $this->actingAs($kim)->postJson("/node/links/requests/$id/decide", ['approve' => true])->assertOk();
            $this->assertSame(1, DB::table('peer_links')->where('status', 'active')->count());
        });
        $link = DB::table('peer_links')->where('status', 'active')->first();
        $this->assertNotNull($link, 'the approval arrived on Ash box');

        // The page of Ash box lists Birch box with the time of the last contact in each direction. Nothing waits.
        $data = $this->actingAs($bo)->getJson('/settings/mesh-health/data')->assertOk()
            ->assertJsonCount(1, 'nodes')->assertJsonPath('nodes.0.name', 'Birch box')->assertJsonPath('nodes.0.state', 'linked')
            ->assertJsonPath('nodes.0.health', 'good')->assertJsonPath('nodes.0.waiting_count', 0)->assertJsonPath('waiting_total', 0)->json();
        $this->assertSame($linked->toIso8601String(), \Illuminate\Support\Carbon::parse($data['nodes'][0]['last_answer_at'])->toIso8601String(), 'the time Birch box last answered');
        $this->assertSame($linked->toIso8601String(), \Illuminate\Support\Carbon::parse($data['nodes'][0]['last_received_at'])->toIso8601String(), 'the time Birch box last sent');
        $this->actingAs($bo)->get('/settings/mesh-health', ['X-Inertia' => 'true'])->assertOk()
            ->assertJsonPath('component', 'Personal/MeshHealth')->assertJsonPath('props.mesh.nodes.0.name', 'Birch box');

        // Birch box stops. Bo shares his tasks with Kim and asks Lee for a second link. Both deliveries wait.
        $this->travel(10)->minutes();
        $this->boxDown['b'] = true;
        $this->actingAs($bo)->postJson('/settings/sharing', ['link_id' => $link->id, 'what_type' => 'store', 'what_id' => 'tasks', 'verbs' => ['read'], 'days' => null])->assertOk();
        $this->actingAs($bo)->postJson('/node/links/requests', ['kind' => 'person', 'peer_id' => $this->boxIds['b']['peer_id'], 'target' => 'lee@example.test', 'scopes' => ['calendar']])->assertOk();
        $waiting = $this->actingAs($bo)->getJson('/settings/mesh-health/data')->assertOk()
            ->assertJsonPath('waiting_total', 2)->assertJsonPath('nodes.0.waiting_count', 2)->assertJsonPath('nodes.0.health', 'trouble')->json();
        $this->assertSame(['consent', 'link_request'], array_column($waiting['nodes'][0]['waiting'], 'kind'));
        $this->assertStringContainsString('did not answer', (string) $waiting['nodes'][0]['last_error']);
        // The last contact is still the time of the link, ten minutes ago.
        $this->assertSame($linked->toIso8601String(), \Illuminate\Support\Carbon::parse($waiting['nodes'][0]['last_answer_at'])->toIso8601String());
        $this->on('b', function () {
            $this->assertSame(0, DB::table('consent_entries')->count(), 'nothing reached Birch box while it was off');
            $this->assertSame(1, DB::table('join_requests')->count());
        });

        // Retry while Birch box is still off delivers nothing and loses nothing.
        $this->actingAs($ann)->postJson("/settings/mesh-health/{$this->boxIds['b']['peer_id']}/retry")->assertOk()
            ->assertJsonPath('delivered', 0)->assertJsonPath('waiting_total', 2);

        // Birch box starts. The operator presses Retry. Both deliveries are on Birch box.
        $this->travel(1)->minutes();
        $this->boxDown['b'] = false;
        $delivered = now();
        $after = $this->actingAs($ann)->postJson("/settings/mesh-health/{$this->boxIds['b']['peer_id']}/retry")->assertOk()
            ->assertJsonPath('delivered', 2)->assertJsonPath('waiting_total', 0)->assertJsonPath('nodes.0.waiting_count', 0)
            ->assertJsonPath('nodes.0.health', 'good')->json();
        $this->assertSame($delivered->toIso8601String(), \Illuminate\Support\Carbon::parse($after['nodes'][0]['last_answer_at'])->toIso8601String());
        $this->on('b', function () {
            $this->assertGreaterThanOrEqual(1, DB::table('consent_entries')->count(), 'the share is on Birch box');
            $this->assertSame(2, DB::table('join_requests')->count(), 'the second request is on Birch box');
            $this->assertSame(['tasks'], DB::table('consent_grants')->pluck('what_id')->all(), 'Kim on Birch box holds the grant for the tasks');
        });
        $this->assertSame(0, DB::table('consent_entries')->whereNotNull('owed_server_id')->count());
        $this->assertSame(0, DB::table('join_requests')->whereNotNull('owed')->count());
    }
}
