<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Node\Measure\MeasureReader;
use App\Services\Node\ResourceOffers;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0506, W-0507, W-0529 - resource offers. The node owner offers part of the box. An offer
 * never exceeds what the measurement says the host can spare. Only an approved link takes an
 * offer. The shares of the community pool never exceed the pool. An offer that is switched off
 * refuses new use.
 * Every read from the box is a fixed answer here. Runs on the sqlite fixture connection.
 */
class ResourceOffersTest extends TestCase
{
    private const GIB = 1073741824;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('users');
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
        // Stand-ins for the organizations module, which the link list reads.
        Schema::dropIfExists('organizations');
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->uuid('agent_user_id')->nullable();
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('org_staff_grants');
        Schema::create('org_staff_grants', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('grantee_user_id');
            $t->string('task');
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('instance_settings');
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->uuid('server_id')->nullable();
            $t->text('public_key')->nullable();
            $t->text('private_key_encrypted')->nullable();
            $t->timestampTz('signing_key_generated_at')->nullable();
            $t->boolean('federation_enabled')->default(false);
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['resource_allotments', 'resource_offer_uses', 'resource_offers', 'node_measure_samples', 'join_link_events', 'peer_links', 'join_requests', 'consent_grants', 'consent_entries'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_12_200000_create_user_sessions_table', '2026_12_13_120000_create_households',
            '2026_12_17_160000_create_node_measure_samples', '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_18_120000_create_resource_offers',
            '2026_12_18_110000_create_consent_ledger', '2027_01_23_100000_consent_grant_amount'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Elm node', 'created_at' => now(), 'updated_at' => now()]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);

        // The node keeps a quarter of the disk and a quarter of the memory for itself.
        config(['resource_offers.disk_reserve' => 0.25, 'resource_offers.memory_reserve' => 0.25, 'node_measure.service' => null]);
        $this->app->instance(MeasureReader::class, new ResourceOffersFakeReader);
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /**
     * One stored measurement: the app service holds 1 GiB. The host has 8 GiB of memory and a
     * 100 GiB disk with 40 GiB free. So the node can spare 15 GiB of disk and 5 GiB of memory.
     */
    private function measured(): void
    {
        DB::table('node_measure_samples')->insert([
            'id' => (string) Str::uuid(), 'service' => 'app', 'source' => 'cgroup',
            'memory_bytes' => self::GIB, 'memory_kind' => 'measured', 'processes' => 5, 'sampled_at' => now(),
        ]);
    }

    /** $by joins the community of this node and $operator approves. Returns the id of the link. */
    private function member(User $by, User $operator, array $scopes = ['storage', 'compute'], ?array $granted = null): string
    {
        $this->actingAs($by)->postJson('/node/links/requests', ['kind' => 'community', 'target' => '', 'scopes' => $scopes])->assertOk();
        $request = (string) DB::table('join_requests')->where('requester_user_id', $by->id)->where('status', 'pending')->value('id');
        $this->actingAs($operator)->postJson("/node/links/requests/$request/decide", ['approve' => true, 'scopes' => $granted])->assertOk();

        return (string) DB::table('peer_links')->where('requester_user_id', $by->id)->where('status', 'active')->value('id');
    }

    /** The operator makes an offer. Returns the id of the newest offer. */
    private function offered(User $operator, string $resource, int $gib, bool $on = true, string $audience = 'community', array $more = []): string
    {
        $this->actingAs($operator)->postJson('/node/offers', ['resource' => $resource, 'amount' => $gib * self::GIB, 'audience_kind' => $audience, 'on' => $on] + $more)->assertOk();

        return (string) DB::table('resource_offers')->where('resource', $resource)->orderByDesc('created_at')->orderByDesc('amount')->value('id');
    }

    public function test_a_guest_reads_nothing_and_a_signed_in_person_reads_the_page_data(): void
    {
        $this->getJson('/node/offers')->assertUnauthorized();
        $this->postJson('/node/offers', ['resource' => 'storage', 'amount' => self::GIB, 'audience_kind' => 'community', 'on' => false])->assertUnauthorized();

        $op = $this->person('op@example.test', true);
        $dana = $this->person('dana@example.test');
        $this->measured();
        $this->offered($op, 'storage', 10);
        $this->member($dana, $op);

        // A role gates the action. A person who is not the owner still reads what the node offers.
        $this->actingAs($dana)->getJson('/node/offers')->assertOk()
            ->assertJsonPath('ready', true)->assertJsonPath('owner', false)
            ->assertJsonPath('spare.disk.spare', 15 * self::GIB)->assertJsonPath('spare.memory.spare', 5 * self::GIB)
            ->assertJsonPath('spare.disk.offered', 10 * self::GIB)->assertJsonPath('spare.disk.left', 5 * self::GIB)
            ->assertJsonCount(1, 'offers')->assertJsonPath('offers.0.resource', 'storage')->assertJsonPath('offers.0.on', true)
            ->assertJsonCount(0, 'offers.0.requests')
            ->assertJsonCount(1, 'available')->assertJsonPath('available.0.left', 10 * self::GIB)
            // The chart holds the one link of this person, named after the other side.
            ->assertJsonPath('chart.center', 'Elm node')->assertJsonCount(1, 'chart.nodes')
            ->assertJsonPath('chart.nodes.0.kind', 'community')->assertJsonPath('chart.nodes.0.label', 'Elm node')
            ->assertJsonPath('chart.nodes.0.my_side', 'requester');
        $this->postJson('/node/offers', ['resource' => 'storage', 'amount' => self::GIB, 'audience_kind' => 'community', 'on' => false])
            ->assertStatus(422)->assertJsonPath('message', 'Only the owner of this box can change what it offers.');
        $this->assertSame(1, DB::table('resource_offers')->count());
    }

    public function test_an_offer_cannot_exceed_what_is_measured_as_spare(): void
    {
        $op = $this->person('op@example.test', true);

        // Before the first measurement nothing can be switched on. An offer that is off is kept.
        $this->actingAs($op)->postJson('/node/offers', ['resource' => 'storage', 'amount' => self::GIB, 'audience_kind' => 'community', 'on' => true])
            ->assertStatus(422)->assertJsonPath('message', 'This box has not been measured yet. Run the measurement first, then switch the offer on.');
        $this->assertSame(0, DB::table('resource_offers')->count());
        $this->getJson('/node/offers')->assertOk()->assertJsonPath('measured_at', null)->assertJsonPath('spare.disk.spare', null);

        $this->measured();

        // 16 GiB is more than the 15 GiB the disk can spare.
        $this->postJson('/node/offers', ['resource' => 'storage', 'amount' => 16 * self::GIB, 'audience_kind' => 'community', 'on' => true])->assertStatus(422);
        $this->assertSame(0, DB::table('resource_offers')->count());
        $storage = $this->offered($op, 'storage', 10);

        // Storage and backup space come from the same disk: 10 and 6 is more than 15.
        $this->postJson('/node/offers', ['resource' => 'backup', 'amount' => 6 * self::GIB, 'audience_kind' => 'community', 'on' => true])->assertStatus(422);
        $backup = $this->offered($op, 'backup', 6, false);
        $this->postJson("/node/offers/$backup", ['on' => true])->assertStatus(422);
        $this->assertFalse((bool) DB::table('resource_offers')->where('id', $backup)->value('is_on'));

        // With storage at 9 the backup offer fits: 9 and 6 is 15.
        $this->postJson("/node/offers/$storage", ['amount' => 9 * self::GIB])->assertOk();
        $this->postJson("/node/offers/$backup", ['on' => true])->assertOk()->assertJsonPath('spare.disk.left', 0);
        // Raising an offer that is on is checked too.
        $this->postJson("/node/offers/$storage", ['amount' => 10 * self::GIB])->assertStatus(422);
        $this->assertSame(9 * self::GIB, (int) DB::table('resource_offers')->where('id', $storage)->value('amount'));

        // A shared model and a relay come from the 5 GiB of memory the node can spare.
        $this->postJson('/node/offers', ['resource' => 'model', 'amount' => 6 * self::GIB, 'audience_kind' => 'community', 'on' => true])->assertStatus(422);
        $this->offered($op, 'model', 4);
        $this->postJson('/node/offers', ['resource' => 'relay', 'amount' => 2 * self::GIB, 'audience_kind' => 'community', 'on' => true])->assertStatus(422);
        $this->offered($op, 'relay', 1);

        // An audience that names a household needs a household with a link on this node.
        $this->postJson('/node/offers', ['resource' => 'relay', 'amount' => 1, 'audience_kind' => 'household', 'audience_id' => (string) Str::uuid(), 'on' => false])->assertStatus(422);
        $this->postJson('/node/offers', ['resource' => 'relay', 'amount' => 1, 'audience_kind' => 'links', 'link_ids' => [], 'on' => false])->assertStatus(422);
    }

    public function test_only_an_approved_link_can_take_an_offer_and_use_counts_against_it(): void
    {
        $op = $this->person('op@example.test', true);
        $sam = $this->person('sam@example.test');
        $dana = $this->person('dana@example.test');
        $erin = $this->person('erin@example.test');
        $this->measured();
        $offer = $this->offered($op, 'storage', 10);
        $offers = app(ResourceOffers::class);

        // Erin has no link. A made-up link id takes nothing.
        $this->actingAs($erin)->postJson("/node/offers/$offer/ask", ['link_id' => (string) Str::uuid(), 'amount' => self::GIB])
            ->assertStatus(422)->assertJsonPath('message', 'Only an approved link can use this offer.');

        // Dana asked to join, and nobody approved it yet. A waiting request is not a link.
        $this->actingAs($dana)->postJson('/node/links/requests', ['kind' => 'community', 'target' => '', 'scopes' => ['members', 'storage']])->assertOk();
        $this->getJson('/node/offers')->assertOk()->assertJsonCount(0, 'available');
        // The operator approves, but without lending storage. The link does not open the offer.
        $request = (string) DB::table('join_requests')->where('requester_user_id', $dana->id)->value('id');
        $this->actingAs($op)->postJson("/node/links/requests/$request/decide", ['approve' => true, 'scopes' => ['members']])->assertOk();
        $danaLink = (string) DB::table('peer_links')->where('requester_user_id', $dana->id)->value('id');
        $this->actingAs($dana)->getJson('/node/offers')->assertOk()->assertJsonCount(0, 'available');
        $this->postJson("/node/offers/$offer/ask", ['link_id' => $danaLink, 'amount' => self::GIB])->assertStatus(422);

        // Sam's link allows storage. Sam asks, and the owner accepts.
        $samLink = $this->member($sam, $op, ['storage']);
        $this->actingAs($sam)->postJson("/node/offers/$offer/ask", ['link_id' => $samLink, 'amount' => 4 * self::GIB])->assertOk()
            ->assertJsonPath('uses.0.status', 'asked');
        // Nothing counts before the owner accepts.
        $this->assertSame(0, $offers->granted($samLink, 'storage'));
        $use = (string) DB::table('resource_offer_uses')->where('link_id', $samLink)->value('id');
        // Only the owner answers.
        $this->postJson("/node/offers/uses/$use/decide", ['accept' => true])->assertStatus(422);
        $this->actingAs($op)->postJson("/node/offers/uses/$use/decide", ['accept' => true])->assertOk()
            ->assertJsonPath('offers.0.used', 4 * self::GIB)->assertJsonPath('offers.0.left', 6 * self::GIB)
            ->assertJsonPath('offers.0.requests.0.status', 'accepted');
        $this->postJson("/node/offers/uses/$use/decide", ['accept' => false])->assertStatus(422);
        $this->assertSame(4 * self::GIB, $offers->granted($samLink, 'storage'));
        $this->assertSame(0, $offers->granted($samLink, 'model'));
        $this->assertSame(0, $offers->granted($danaLink, 'storage'));

        // Erin cannot use Sam's link. Sam cannot take more than is left.
        $this->actingAs($erin)->postJson("/node/offers/$offer/ask", ['link_id' => $samLink, 'amount' => self::GIB])->assertStatus(422);
        $this->actingAs($sam)->postJson("/node/offers/$offer/ask", ['link_id' => $samLink, 'amount' => 7 * self::GIB])->assertStatus(422);
        // The owner cannot lower the offer below what is in use.
        $this->actingAs($op)->postJson("/node/offers/$offer", ['amount' => 3 * self::GIB])->assertStatus(422);

        // The chart shows what is lent through the link.
        $this->actingAs($sam)->getJson('/node/offers')->assertOk()
            ->assertJsonPath('chart.nodes.0.uses.0.resource', 'storage')->assertJsonPath('chart.nodes.0.uses.0.amount', 4 * self::GIB);

        // Sam ends the link. It grants nothing from that moment, and it takes nothing new.
        $this->postJson("/node/links/$samLink/end")->assertOk();
        $this->assertSame(0, $offers->granted($samLink, 'storage'));
        $this->postJson("/node/offers/$offer/ask", ['link_id' => $samLink, 'amount' => self::GIB])->assertStatus(422);
        $this->getJson('/node/offers')->assertOk()->assertJsonCount(0, 'available')->assertJsonCount(0, 'chart.nodes');
        // A use through an ended link holds nothing. The amount is free in the offer again.
        $this->actingAs($op)->getJson('/node/offers')->assertOk()
            ->assertJsonPath('offers.0.used', 0)->assertJsonPath('offers.0.left', 10 * self::GIB)->assertJsonCount(0, 'offers.0.requests');
    }

    public function test_the_shares_of_the_community_never_exceed_the_pool(): void
    {
        $op = $this->person('op@example.test', true);
        $sam = $this->person('sam@example.test');
        $dana = $this->person('dana@example.test');
        $this->measured();
        $offer = $this->offered($op, 'storage', 10);
        $samLink = $this->member($sam, $op);
        $danaLink = $this->member($dana, $op);

        // Only the owner shares out the pool.
        $this->actingAs($sam)->postJson('/node/offers/allotments', ['resource' => 'storage', 'link_id' => $samLink, 'amount' => self::GIB])->assertStatus(422);

        $this->actingAs($op)->postJson('/node/offers/allotments', ['resource' => 'storage', 'link_id' => $samLink, 'amount' => 6 * self::GIB])->assertOk();
        // 6 and 5 is more than the pool of 10.
        $this->postJson('/node/offers/allotments', ['resource' => 'storage', 'link_id' => $danaLink, 'amount' => 5 * self::GIB])->assertStatus(422);
        $this->postJson('/node/offers/allotments', ['resource' => 'storage', 'link_id' => $danaLink, 'amount' => 4 * self::GIB])->assertOk()
            ->assertJsonPath('pools.0.resource', 'storage')->assertJsonPath('pools.0.pool', 10 * self::GIB)
            ->assertJsonPath('pools.0.allotted', 10 * self::GIB)->assertJsonPath('pools.0.left', 0)
            ->assertJsonCount(2, 'members')->assertJsonCount(2, 'allotments');
        // Raising a share past the pool is refused. A link that is no member gets no share.
        $this->postJson('/node/offers/allotments', ['resource' => 'storage', 'link_id' => $samLink, 'amount' => 7 * self::GIB])->assertStatus(422);
        $this->postJson('/node/offers/allotments', ['resource' => 'storage', 'link_id' => (string) Str::uuid(), 'amount' => self::GIB])->assertStatus(422);
        // No pool, no share: nothing is offered to the community as a model.
        $this->postJson('/node/offers/allotments', ['resource' => 'model', 'link_id' => $samLink, 'amount' => self::GIB])->assertStatus(422);

        // A member takes no more than the share.
        $this->actingAs($sam)->postJson("/node/offers/$offer/ask", ['link_id' => $samLink, 'amount' => 7 * self::GIB])->assertStatus(422);
        $this->getJson('/node/offers')->assertOk()->assertJsonPath('available.0.left', 6 * self::GIB)->assertJsonPath('available.0.share', 6 * self::GIB);
        $this->postJson("/node/offers/$offer/ask", ['link_id' => $samLink, 'amount' => 6 * self::GIB])->assertOk();
        $use = (string) DB::table('resource_offer_uses')->where('link_id', $samLink)->value('id');
        $this->actingAs($op)->postJson("/node/offers/uses/$use/decide", ['accept' => true])->assertOk();
        // A share is not set below what the member already uses.
        $this->postJson('/node/offers/allotments', ['resource' => 'storage', 'link_id' => $samLink, 'amount' => 5 * self::GIB])->assertStatus(422);

        // The owner lowers the offer. The shares are cut so they fit in the smaller pool.
        $this->postJson("/node/offers/$offer", ['amount' => 8 * self::GIB])->assertOk();
        $this->assertSame(8 * self::GIB, app(ResourceOffers::class)->pool('storage'));
        $this->assertSame(8 * self::GIB, (int) DB::table('resource_allotments')->where('resource', 'storage')->sum('amount'));
        // The part nobody uses is cut first: Sam keeps the 6 GiB that are in use.
        $this->assertSame(6 * self::GIB, (int) DB::table('resource_allotments')->where('link_id', $samLink)->value('amount'));
        $this->assertSame(2 * self::GIB, (int) DB::table('resource_allotments')->where('link_id', $danaLink)->value('amount'));

        // Switching the offer off empties the pool, and no share stays.
        $this->postJson("/node/offers/$offer", ['on' => false])->assertOk();
        $this->assertSame(0, app(ResourceOffers::class)->pool('storage'));
        $this->assertSame(0, DB::table('resource_allotments')->count());
    }

    public function test_switching_an_offer_off_refuses_new_use(): void
    {
        $op = $this->person('op@example.test', true);
        $sam = $this->person('sam@example.test');
        $dana = $this->person('dana@example.test');
        $this->measured();
        $offer = $this->offered($op, 'model', 4);
        $samLink = $this->member($sam, $op);
        $danaLink = $this->member($dana, $op);
        $offers = app(ResourceOffers::class);

        // Sam uses 1 GiB. Dana has asked and waits for the answer.
        $this->actingAs($sam)->postJson("/node/offers/$offer/ask", ['link_id' => $samLink, 'amount' => self::GIB])->assertOk();
        $samUse = (string) DB::table('resource_offer_uses')->where('link_id', $samLink)->value('id');
        $this->actingAs($op)->postJson("/node/offers/uses/$samUse/decide", ['accept' => true])->assertOk();
        $this->actingAs($dana)->postJson("/node/offers/$offer/ask", ['link_id' => $danaLink, 'amount' => self::GIB])->assertOk();
        $danaUse = (string) DB::table('resource_offer_uses')->where('link_id', $danaLink)->value('id');
        // One request per offer and link waits at a time.
        $this->postJson("/node/offers/$offer/ask", ['link_id' => $danaLink, 'amount' => self::GIB])->assertStatus(422);
        $this->assertSame(self::GIB, $offers->granted($samLink, 'model'));

        // The owner switches the offer off. That always works.
        $this->actingAs($op)->postJson("/node/offers/$offer", ['on' => false])->assertOk()->assertJsonPath('offers.0.on', false);

        // The waiting request cannot be accepted, and nobody can ask.
        $this->postJson("/node/offers/uses/$danaUse/decide", ['accept' => true])
            ->assertStatus(422)->assertJsonPath('message', 'This offer is switched off.');
        $this->assertSame('asked', DB::table('resource_offer_uses')->where('id', $danaUse)->value('status'));
        $this->actingAs($sam)->postJson("/node/offers/$offer/ask", ['link_id' => $samLink, 'amount' => self::GIB])
            ->assertStatus(422)->assertJsonPath('message', 'This offer is switched off.');
        $this->getJson('/node/offers')->assertOk()->assertJsonCount(0, 'available');
        // The record of Sam's use stays. It grants nothing while the offer is off.
        $this->assertSame('accepted', DB::table('resource_offer_uses')->where('id', $samUse)->value('status'));
        $this->assertSame(0, $offers->granted($samLink, 'model'));

        // Dana takes the waiting request back. Sam cannot end a use that is Dana's.
        $this->postJson("/node/offers/uses/$danaUse/end")->assertStatus(422);
        $this->actingAs($dana)->postJson("/node/offers/uses/$danaUse/end")->assertOk()->assertJsonPath('uses.0.status', 'ended');

        // Switched on again, the offer takes new use.
        $this->actingAs($op)->postJson("/node/offers/$offer", ['on' => true])->assertOk();
        $this->assertSame(self::GIB, $offers->granted($samLink, 'model'));
        $this->actingAs($dana)->postJson("/node/offers/$offer/ask", ['link_id' => $danaLink, 'amount' => 2 * self::GIB])->assertOk();
    }
}

/** Fixed answers in place of the box: 8 GiB of memory, and a 100 GiB disk with 40 GiB free. */
class ResourceOffersFakeReader extends MeasureReader
{
    public function file(string $path): ?string
    {
        return $path === '/proc/meminfo' ? "MemTotal:        8388608 kB\nMemAvailable:    4000000 kB\n" : null;
    }

    public function modified(string $path): ?int
    {
        return null;
    }

    public function processEntries(): ?int
    {
        return null;
    }

    public function disk(string $path): ?array
    {
        return ['total' => 100 * 1073741824, 'free' => 40 * 1073741824];
    }

    public function mounts(): array
    {
        return [];
    }

    public function databaseIsPostgres(): bool
    {
        return false;
    }

    public function redisHost(string $connection): string
    {
        return '';
    }

    public function redisInfo(string $connection): ?array
    {
        return null;
    }
}
