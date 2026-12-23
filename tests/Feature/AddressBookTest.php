<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Address\AddressBook;
use App\Services\Credentials\CredentialAccess;
use App\Services\Credentials\DomainAssets;
use App\Services\Credentials\Domains\CertificateIssuer;
use App\Services\Credentials\Domains\DnsTxtLookup;
use App\Services\Household\Households;
use App\Support\AddressText;
use App\Support\CredentialTypes;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0495 and W-0498 - mesh addresses, and own domains with their certificates.
 * Every address form reads and writes back. A name is unique in its zone. The resolver answers
 * the holder and the boxes. Only the person who acts for the holder checks, grants or removes a
 * domain. A certificate that has ended is flagged. The private key is never returned.
 * Runs on the sqlite fixture connection. The DNS lookup, the issuer and every outside request are faked.
 */
class AddressBookTest extends TestCase
{
    private const TREE = 'meck.nc.usa.earth';

    private const ROOT = 'worldofstatecraft.org';

    private const KEY_TEXT = 'PRIVATE-KEY-TEXT-0123456789-DO-NOT-SHOW';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['org_memberships', 'organizations', 'users', 'instance_settings', 'federation_peers'] as $table) {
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
        // The one settings row of the node, with the columns the node key and the node profile use.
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
            $t->text('hosted_node_types')->nullable();
            $t->text('node_scopes')->nullable();
            $t->string('tree_name', 255)->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('federation_peers', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('server_id')->nullable();
            $t->string('name')->nullable();
            $t->string('url')->nullable();
            $t->text('public_key')->nullable();
            $t->string('status')->default('discovered');
            $t->string('relation')->nullable();
            $t->text('metadata')->nullable();
            $t->timestampTz('last_heartbeat_at')->nullable();
            $t->timestampTz('trust_established_at')->nullable();
            $t->bigInteger('last_synced_seq')->default(0);
            $t->bigInteger('peer_head_seq')->default(0);
            $t->string('constitutional_version')->nullable();
            $t->string('app_release')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_12_140000_owned_credentials', '2026_12_12_230000_credential_types', '2026_12_13_120000_create_households',
            '2026_12_18_150000_create_addresses_and_credential_assets'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        DB::table('instance_settings')->insert([
            'id' => (string) Str::uuid(), 'instance_name' => 'Test node', 'federation_enabled' => true, 'tree_name' => self::TREE,
            'setup_completed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        config(['cga.federation_self_url' => 'https://meck.example.test', 'cga.reach.mesh_roots' => [self::ROOT]]);
        // The certificate files for port 443 go to a folder of this test run.
        config(['cga.broker.tls_path' => sys_get_temp_dir().'/address-book-test-tls']);
        Cache::flush();
        // No box of the test answers a reach lookup.
        Http::fake(['*' => Http::response([], 404)]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A trusted box of this node. Returns its box id. */
    private function trustedBox(string $label): string
    {
        $serverId = (string) Str::uuid();
        DB::table('federation_peers')->insert([
            'id' => (string) Str::uuid(), 'server_id' => $serverId, 'name' => $label, 'url' => "https://{$label}.example.test",
            'public_key' => 'key-of-'.$label, 'status' => FederationPeer::STATUS_TRUST_ESTABLISHED, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $serverId;
    }

    /** What the DNS lookup answers from now on. Null means the resolver gave no answer. */
    private function dnsAnswers(?array $values): void
    {
        $this->app->instance(DnsTxtLookup::class, new class($values) implements DnsTxtLookup
        {
            public function __construct(private readonly ?array $values) {}

            public function txt(string $host): ?array
            {
                return $this->values;
            }
        });
    }

    private function claim(User $by, string $name, string $zone, ?string $sub = null, ?array $owner = null)
    {
        $owner ??= ['user', (string) $by->id];

        return $this->actingAs($by)->postJson('/settings/domains/addresses', ['owner_type' => $owner[0], 'owner_id' => $owner[1], 'name' => $name, 'sub' => $sub, 'zone' => $zone]);
    }

    /** Adds a domain for the person and proves it. Returns the domain id. */
    private function verifiedDomain(User $by, string $name, ?array $owner = null, ?string $renewsAt = null): string
    {
        $owner ??= ['user', (string) $by->id];
        $view = $this->actingAs($by)->postJson('/settings/domains', ['owner_type' => $owner[0], 'owner_id' => $owner[1], 'name' => $name, 'renews_at' => $renewsAt])->assertOk()->json();
        $domain = collect($view['domains'])->firstWhere('name', strtolower($name));
        $this->dnsAnswers(['unrelated text', $domain['record']['value']]);
        $this->actingAs($by)->postJson("/settings/domains/{$domain['id']}/verify")->assertOk()->assertJsonPath('checked.result', 'verified');

        return $domain['id'];
    }

    public function test_every_address_form_reads_and_writes_back(): void
    {
        $roots = [self::ROOT];
        $chain = 'arivers.mecklenburg.nc.usa.earth';

        $person = AddressText::parse('Alex@ARivers.mecklenburg.nc.usa.earth', $roots);
        $this->assertSame(['mailbox', 'Alex', 'alex', $chain], [$person['form'], $person['name'], $person['local'], $person['chain']]);
        $this->assertSame(['work'], AddressText::parse("Alex+Work@$chain", $roots)['subs']);
        $this->assertSame('acme', AddressText::parse('acme@mecklenburg.nc.usa.earth', $roots)['local']);
        $this->assertSame('arivers.com', AddressText::parse('Alex@arivers.com', $roots)['chain']);

        // The full form ends with the mesh root. The short form drops it.
        $full = AddressText::parse("Alex@$chain.".self::ROOT, $roots);
        $this->assertSame([$chain, self::ROOT], [$full['chain'], $full['root']]);
        $this->assertSame("Alex@$chain", AddressText::print($full));
        $this->assertSame("Alex@$chain.".self::ROOT, AddressText::print($full, null, self::ROOT));
        $this->assertSame('earth', AddressText::parse('Alex@earth.'.self::ROOT, $roots)['chain']);

        // The web profile has a dot in place of the @.
        $web = AddressText::parse("Alex.ARivers.mecklenburg.nc.usa.earth.".self::ROOT, $roots);
        $this->assertSame(['web', 'Alex', $chain], [$web['form'], $web['name'], $web['chain']]);
        $this->assertSame("Alex.$chain.".self::ROOT, AddressText::print($web, 'web', self::ROOT));
        $this->assertSame("Alex.$chain", AddressText::print(AddressText::parse("Alex+work@$chain", $roots), 'web'));

        // A generated id with an alias.
        $unique = AddressText::parse('Alex+7k3q-9f2m-x1b8+Home@earth', $roots);
        $this->assertSame(['unique', '7k3q-9f2m-x1b8', 'home'], [$unique['form'], $unique['unique'], $unique['alias']]);
        $this->assertSame('mailbox', AddressText::parse('Alex+oooo-iiii-llll@earth', $roots)['form']);
        $this->assertTrue(AddressText::isUnique(AddressBook::newUnique()));

        foreach (["Alex@$chain", "Alex+work@$chain", 'acme@mecklenburg.nc.usa.earth', 'Alex@arivers.com', "Alex.$chain",
            'Alex+7k3q-9f2m-x1b8+home@earth', 'Alex+7k3q-9f2m-x1b8@earth', '@mecklenburg.nc.usa.earth', 'earth'] as $text) {
            $first = AddressText::parse($text, $roots);
            $this->assertNotNull($first, $text);
            foreach ([null, self::ROOT] as $root) {
                $again = AddressText::parse((string) AddressText::print($first, null, $root), $roots);
                $this->assertSame($root, $again['root'], $text);
                $this->assertSame(['root' => null] + $first, ['root' => null] + $again, $text);
            }
        }

        foreach (['', 'Alex@', 'Al ex@earth', 'a@b@earth', 'Alex@-bad.earth', 'Alex+@earth', '+work@earth', 'Alex@ea_rth', 'Alex+7k3q-9f2m-x1b8+a+b@earth', 'a.b.c.d.e.f.g.h.i.j.k.l.m'] as $text) {
            $this->assertNull(AddressText::parse($text, $roots), $text);
        }
    }

    public function test_a_name_is_unique_in_its_zone(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $cy = $this->person('cy@example.test');

        $view = $this->claim($ann, 'Alex', self::TREE)->assertOk()->json();
        $this->assertSame('Alex@'.self::TREE, $view['addresses'][0]['short']);
        $this->assertSame('Alex@'.self::TREE.'.'.self::ROOT, $view['addresses'][0]['full']);
        $this->assertSame('Alex.'.self::TREE.'.'.self::ROOT, $view['addresses'][0]['web']);

        // The same name in any letter case is taken. Another name is free.
        $this->claim($bo, 'alex', self::TREE)->assertStatus(422);
        $this->claim($bo, 'ALEX', self::TREE)->assertStatus(422);
        $this->claim($bo, 'bo', self::TREE)->assertOk();
        $this->claim($bo, 'www', self::TREE)->assertStatus(422);
        $this->claim($bo, 'not a name', self::TREE)->assertStatus(422);
        $this->claim($bo, 'bo2', 'other.usa.earth')->assertStatus(422);

        // A sub-profile belongs to the holder of the name.
        $this->claim($bo, 'alex', self::TREE, 'work')->assertStatus(422);
        $this->claim($ann, 'alex', self::TREE, 'work')->assertOk();
        $this->claim($ann, 'alex', self::TREE, 'work')->assertStatus(422);

        // The index refuses a second row even when the service is not asked.
        try {
            DB::table('addresses')->insert(['id' => (string) Str::uuid(), 'owner_type' => 'user', 'owner_id' => $bo->id, 'name' => 'alex', 'local' => 'alex', 'sub' => '', 'chain' => self::TREE, 'zone' => self::TREE, 'created_at' => now(), 'updated_at' => now()]);
            $this->fail('The index let a second row in.');
        } catch (QueryException) {
            $this->assertSame(1, DB::table('addresses')->where('zone', self::TREE)->where('local', 'alex')->where('sub', '')->count());
        }

        // A household takes a name in the place. Its members then hold names in its own zone.
        $household = app(Households::class)->home((string) $ann->id);
        DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $household->id, 'user_id' => $bo->id, 'role' => 'adult', 'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->claim($bo, 'rivers', self::TREE, null, ['household', (string) $household->id])->assertStatus(422);
        $this->claim($ann, 'Rivers', self::TREE, null, ['household', (string) $household->id])->assertOk();
        $zone = 'rivers.'.self::TREE;
        $this->claim($bo, 'alex', $zone)->assertOk();
        $this->claim($ann, 'alex', $zone)->assertStatus(422);
        $this->claim($cy, 'cy', $zone)->assertStatus(422);
        $this->assertSame('alex@'.$zone, collect($this->actingAs($bo)->getJson('/settings/domains/list')->assertOk()->json('addresses'))->firstWhere('zone', $zone)['short']);

        // The name of the household stays while its zone holds addresses. The head can clear the zone.
        $group = DB::table('addresses')->where('zone', self::TREE)->where('local', 'rivers')->value('id');
        $member = DB::table('addresses')->where('zone', $zone)->where('local', 'alex')->value('id');
        $this->actingAs($ann)->deleteJson("/settings/domains/addresses/$group")->assertStatus(422);
        $this->actingAs($cy)->deleteJson("/settings/domains/addresses/$member")->assertStatus(422);
        $this->actingAs($ann)->deleteJson("/settings/domains/addresses/$member")->assertOk();
        $this->actingAs($ann)->deleteJson("/settings/domains/addresses/$group")->assertOk();

        // Removing a name removes its sub-profiles, and the name is free again.
        $own = DB::table('addresses')->where('zone', self::TREE)->where('local', 'alex')->where('sub', '')->value('id');
        $this->actingAs($bo)->deleteJson("/settings/domains/addresses/$own")->assertStatus(422);
        $this->actingAs($ann)->deleteJson("/settings/domains/addresses/$own")->assertOk();
        $this->assertSame(0, DB::table('addresses')->where('local', 'alex')->count());
        $this->claim($bo, 'alex', self::TREE)->assertOk();
    }

    public function test_the_resolver_answers_the_holder_and_the_boxes(): void
    {
        $ann = $this->person('ann@example.test');
        $this->claim($ann, 'Alex', self::TREE)->assertOk();
        $book = app(AddressBook::class);

        foreach (['Alex@'.self::TREE, 'alex@'.self::TREE.'.'.self::ROOT, 'Alex.'.self::TREE, 'ALEX.'.self::TREE.'.'.self::ROOT, 'alex+unknown@'.self::TREE] as $text) {
            $found = $book->resolve($text);
            $this->assertSame(['user', (string) $ann->id], [$found['owner']['type'] ?? null, $found['owner']['id'] ?? null], $text);
            $this->assertSame('this_box', $found['boxes'][0]['tier'] ?? null, $text);
            $this->assertSame(self::TREE, $found['boxes'][0]['name'], $text);
        }

        // A name nobody holds has no holder. A dotted text with no such name is a place.
        $this->assertNull($book->resolve('nobody@'.self::TREE)['owner']);
        $place = $book->resolve('nc.usa.earth');
        $this->assertSame(['place', 'nc.usa.earth', null], [$place['address']['form'], $place['address']['chain'], $place['owner']]);

        // The id form finds the same holder, with or without the alias.
        $view = $this->actingAs($ann)->postJson('/settings/domains/alias', ['owner_type' => 'user', 'owner_id' => $ann->id, 'alias' => 'Home'])->assertOk()->json();
        $id = $view['identities'][0];
        $this->assertSame("ann+{$id['unique']}+home@earth", $id['text']);
        $this->assertSame((string) $ann->id, $book->resolve($id['text'])['owner']['id']);
        $this->assertSame((string) $ann->id, $book->resolve("x+{$id['unique']}@earth")['owner']['id']);
        $this->assertNull($book->resolve('x+'.AddressBook::newUnique().'@earth')['owner']);

        // The page answers the kind and the name of the holder, not the id.
        $json = $this->actingAs($ann)->getJson('/settings/domains/find?address='.urlencode('Alex@'.self::TREE))->assertOk()->json();
        $this->assertSame(['type' => 'user', 'label' => 'Ann'], $json['owner']);
        $this->actingAs($ann)->getJson('/settings/domains/find?address='.urlencode('not an address'))->assertStatus(422);
    }

    public function test_only_the_owner_checks_grants_and_removes_a_domain(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $box = $this->trustedBox('county');

        // A name inside the mesh tree is not an own domain.
        foreach (['earth', 'nc.usa.earth', 'x.'.self::ROOT, 'not a domain'] as $name) {
            $this->actingAs($ann)->postJson('/settings/domains', ['owner_type' => 'user', 'owner_id' => $ann->id, 'name' => $name])->assertStatus(422);
        }
        $this->actingAs($bo)->postJson('/settings/domains', ['owner_type' => 'user', 'owner_id' => $ann->id, 'name' => 'rivers.example'])->assertStatus(422);

        $view = $this->actingAs($ann)->postJson('/settings/domains', ['owner_type' => 'user', 'owner_id' => $ann->id, 'name' => 'Rivers.Example'])->assertOk()->json();
        $domain = $view['domains'][0];
        $id = $domain['id'];
        $this->assertSame(['rivers.example', 'unverified', true], [$domain['name'], $domain['state'], $domain['can_manage']]);
        $this->assertSame('_cga-verify.rivers.example', $domain['record']['host']);
        $this->assertStringStartsWith(DomainAssets::VERIFY_PREFIX, $domain['record']['value']);
        // An owner lists a domain once. A name nobody has proved yet stays open: another person who
        // lists it does not keep its owner out.
        $this->actingAs($ann)->postJson('/settings/domains', ['owner_type' => 'user', 'owner_id' => $ann->id, 'name' => 'rivers.example'])->assertStatus(422);
        $cy = $this->person('cy@example.test');
        $this->actingAs($cy)->postJson('/settings/domains', ['owner_type' => 'user', 'owner_id' => $cy->id, 'name' => 'rivers.example'])->assertOk();
        $theirs = DB::table('credential_assets as a')->join('user_secrets as s', 's.id', '=', 'a.credential_id')
            ->where('a.domain', 'rivers.example')->where('s.owner_id', $cy->id)->first(['a.credential_id', 'a.verify_token']);
        $this->assertNotSame($domain['record']['value'], DomainAssets::VERIFY_PREFIX.$theirs->verify_token);

        // The record is not there yet. Nothing is hosted before the domain is proved.
        $this->dnsAnswers([]);
        $this->actingAs($ann)->postJson("/settings/domains/$id/verify")->assertOk()->assertJsonPath('checked.result', 'missing');
        $this->actingAs($ann)->postJson("/settings/domains/$id/boxes", ['server_id' => $box])->assertStatus(422);
        $this->dnsAnswers(null);
        $this->actingAs($ann)->postJson("/settings/domains/$id/verify")->assertOk()->assertJsonPath('checked.result', 'no_answer');

        // Another person cannot check, grant or remove it, and does not see it.
        $this->dnsAnswers([$domain['record']['value']]);
        $this->actingAs($bo)->postJson("/settings/domains/$id/verify")->assertStatus(422);
        $this->assertSame('unverified', DB::table('credential_assets')->where('credential_id', $id)->value('state'));
        $this->actingAs($ann)->postJson("/settings/domains/$id/verify")->assertOk()->assertJsonPath('checked.result', 'verified');
        $this->actingAs($bo)->postJson("/settings/domains/$id/boxes", ['server_id' => $box])->assertStatus(422);
        $this->actingAs($bo)->deleteJson("/settings/domains/$id")->assertStatus(422);
        // A proved domain is held once on a node. It is not listed again, and an earlier list entry cannot be proved.
        $this->actingAs($bo)->postJson('/settings/domains', ['owner_type' => 'user', 'owner_id' => $bo->id, 'name' => 'rivers.example'])->assertStatus(422);
        $this->dnsAnswers([$domain['record']['value'], DomainAssets::VERIFY_PREFIX.$theirs->verify_token]);
        $this->actingAs($cy)->postJson("/settings/domains/{$theirs->credential_id}/verify")->assertOk()->assertJsonPath('checked.result', 'taken');
        $this->assertSame('unverified', DB::table('credential_assets')->where('credential_id', $theirs->credential_id)->value('state'));
        $this->assertSame((string) $ann->id, (string) app(DomainAssets::class)->verified('rivers.example')->owner_id);
        $this->assertSame([], $this->actingAs($bo)->getJson('/settings/domains/list')->assertOk()->json('domains'));

        // The owner lets a trusted box host it. A box this node does not trust is refused.
        $this->actingAs($ann)->postJson("/settings/domains/$id/boxes", ['server_id' => (string) Str::uuid()])->assertStatus(422);
        $view = $this->actingAs($ann)->postJson("/settings/domains/$id/boxes", ['server_id' => $box])->assertOk()->json();
        $this->assertSame([$box], array_column($view['domains'][0]['boxes'], 'server_id'));
        $grant = DB::table('credential_grants')->where('credential_id', $id)->whereNull('revoked_at')->first();
        $this->assertSame([DomainAssets::BOX_GRANTEE, $box, [DomainAssets::HOST_USE], (string) $ann->id], [$grant->grantee_type, $grant->grantee_id, json_decode($grant->uses, true), $grant->granted_by]);

        // The domain is a zone for its owner. The resolver lists this box and the granted box.
        $this->claim($ann, 'Alex', 'rivers.example')->assertOk();
        $this->claim($bo, 'bo', 'rivers.example')->assertStatus(422);
        $found = app(AddressBook::class)->resolve('alex@rivers.example');
        $this->assertSame(['domain', (string) $ann->id], [$found['kind'], $found['owner']['id']]);
        $this->assertSame(['this_box', 'granted'], array_column($found['boxes'], 'tier'));
        $this->assertSame($box, $found['boxes'][1]['server_id']);
        $this->assertNull($found['text']['full']);

        $this->actingAs($bo)->deleteJson("/settings/domains/$id/boxes/{$grant->id}")->assertStatus(422);
        $this->actingAs($ann)->deleteJson("/settings/domains/$id/boxes/{$grant->id}")->assertOk();
        $this->assertSame(['this_box'], array_column(app(AddressBook::class)->resolve('alex@rivers.example')['boxes'], 'tier'));

        // Removing a list entry that was never proved takes no address of the holder with it.
        $this->actingAs($cy)->deleteJson("/settings/domains/{$theirs->credential_id}")->assertOk();
        $this->assertSame(1, DB::table('addresses')->where('zone', 'rivers.example')->count());
        $this->assertSame('verified', DB::table('credential_assets')->where('credential_id', $id)->value('state'));

        // A household's domain: the head manages it. A member reads it and changes nothing.
        $household = app(Households::class)->home((string) $ann->id);
        DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $household->id, 'user_id' => $bo->id, 'role' => 'adult', 'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($bo)->postJson('/settings/domains', ['owner_type' => 'household', 'owner_id' => $household->id, 'name' => 'family.example'])->assertStatus(422);
        $shared = $this->verifiedDomain($ann, 'family.example', ['household', (string) $household->id]);
        $seen = collect($this->actingAs($bo)->getJson('/settings/domains/list')->assertOk()->json('domains'))->firstWhere('id', $shared);
        $this->assertSame([false, null, 'verified'], [$seen['can_manage'], $seen['record'], $seen['state']]);
        $this->actingAs($bo)->postJson("/settings/domains/$shared/boxes", ['server_id' => $box])->assertStatus(422);
        $this->claim($bo, 'bo', 'family.example')->assertOk();

        // Removing a domain removes its rows and the addresses under it.
        $this->actingAs($ann)->deleteJson("/settings/domains/$id")->assertOk();
        $this->assertSame(0, DB::table('user_secrets')->where('id', $id)->count() + DB::table('credential_assets')->where('credential_id', $id)->count() + DB::table('addresses')->where('zone', 'rivers.example')->count());
        $this->assertNull(app(AddressBook::class)->resolve('alex@rivers.example')['owner']);
    }

    public function test_a_certificate_that_ended_is_flagged_and_the_private_key_is_never_returned(): void
    {
        $ann = $this->person('ann@example.test');
        $id = $this->verifiedDomain($ann, 'rivers.example', null, now()->addDays(10)->toDateString());

        // The registry holds both types. The general credential form does not offer them.
        $this->assertSame(['domain', 'certificate'], array_column(CredentialTypes::assets(), 'id'));
        $this->assertNull(CredentialTypes::find('certificate'));
        $this->assertNotNull(CredentialTypes::findAsset('certificate'));

        // With no ACME service the request is recorded and waits. A second request adds nothing.
        $view = $this->actingAs($ann)->postJson("/settings/domains/$id/certificates")->assertOk()->json();
        $this->assertSame('soon', $view['domains'][0]['flag'], 'The renewal date is ten days ahead.');
        $this->assertSame([CertificateIssuer::NEEDS_ACME], array_column($view['domains'][0]['certificates'], 'state'));
        $this->actingAs($ann)->postJson("/settings/domains/$id/certificates")->assertOk();
        $this->assertSame(1, DB::table('credential_assets')->where('asset_type', 'certificate')->count());
        $waiting = $view['domains'][0]['certificates'][0]['id'];
        $this->actingAs($this->person('bo@example.test'))->deleteJson("/settings/domains/certificates/$waiting")->assertStatus(422);
        $this->actingAs($ann)->deleteJson("/settings/domains/certificates/$waiting")->assertOk();

        // Text that is not a certificate is refused.
        $this->actingAs($ann)->postJson("/settings/domains/$id/certificates", ['certificate' => 'not a certificate', 'private_key' => self::KEY_TEXT])->assertStatus(422);

        // An issuer answers with a certificate that is good for forty days.
        $this->app->instance(CertificateIssuer::class, new class(self::KEY_TEXT) implements CertificateIssuer
        {
            public function __construct(private readonly string $key) {}

            public function request(string $domain): array
            {
                return ['state' => self::ISSUED, 'certificate' => 'PUBLIC CERTIFICATE OF '.$domain, 'private_key' => $this->key, 'expires_at' => now()->addDays(40), 'issuer' => 'Test Authority'];
            }
        });
        $response = $this->actingAs($ann)->postJson("/settings/domains/$id/certificates")->assertOk();
        $this->assertStringNotContainsString(self::KEY_TEXT, (string) $response->getContent());
        $certificate = $response->json('domains.0.certificates.0');
        $this->assertSame([CertificateIssuer::ISSUED, null, 'Test Authority'], [$certificate['state'], $certificate['flag'], $certificate['issuer']]);

        // The key is sealed. The one rail for credentials does not open it, and it is not offered for a connection.
        $row = DB::table('user_secrets')->where('id', $certificate['id'])->first();
        $this->assertSame([CredentialAccess::ASSET_KIND, 'certificate'], [$row->kind, $row->credential_type]);
        $this->assertStringNotContainsString(self::KEY_TEXT, json_encode($row).json_encode(DB::table('credential_assets')->where('credential_id', $row->id)->first()));
        $access = app(CredentialAccess::class);
        $this->assertTrue($access->manages((string) $ann->id, $row));
        $this->assertNull($access->open((string) $ann->id, $row, 'connect'));
        $this->assertSame([], $access->usableBy((string) $ann->id)->all());

        // From here on the box has no certificate service, so the scheduled check renews nothing and marks the dates.
        $this->app->instance(CertificateIssuer::class, new \App\Services\Credentials\Domains\NoAcmeIssuer);
        // Twenty days on the certificate ends soon. Fifty days on it has ended. The scheduled check marks both.
        $this->dnsAnswers(null);
        $this->travel(20)->days();
        $this->artisan('domains:check')->assertSuccessful();
        $this->assertSame('soon', DB::table('credential_assets')->where('credential_id', $certificate['id'])->value('flag'));
        $this->assertSame('expired', DB::table('credential_assets')->where('credential_id', $id)->value('flag'), 'The renewal date of the domain has passed.');
        $this->assertSame('verified', DB::table('credential_assets')->where('credential_id', $id)->value('state'), 'A lookup with no answer changes nothing.');

        $this->travel(30)->days();
        $result = app(DomainAssets::class)->sweep(0);
        $this->assertSame(['read' => 2, 'soon' => 0, 'expired' => 2, 'rechecked' => 0, 'lapsed' => 0], $result);
        $listed = $this->actingAs($ann)->getJson('/settings/domains/list')->assertOk();
        $this->assertSame('expired', $listed->json('domains.0.certificates.0.flag'));
        $this->assertStringNotContainsString(self::KEY_TEXT, (string) $listed->getContent());

        // The record is gone from DNS. The next check ends the proof of the domain.
        $this->dnsAnswers([]);
        $this->assertSame(1, app(DomainAssets::class)->sweep()['lapsed']);
        $this->assertSame('unverified', DB::table('credential_assets')->where('credential_id', $id)->value('state'));
        $this->assertNull(app(DomainAssets::class)->verified('rivers.example'));
    }
}
