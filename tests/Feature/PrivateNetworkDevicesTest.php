<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Assistant\Network\PersonalDeviceTools;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Federation\NodeRecords;
use App\Services\Flows\Box\OwnDeviceGuide;
use App\Services\Flows\FlowHolder;
use App\Services\Node\TlsSites;
use App\Services\PrivateNetwork\MeetingPoint;
use App\Services\PrivateNetwork\NetworkPolicy;
use App\Services\PrivateNetwork\PersonalDevices;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\PrivateNetworkCase;

/**
 * W-1112 - the phones and computers of the household on the private network, and the way out to the internet.
 * The program Headscale, the other boxes and the phones are stand-ins in memory (Tests\Support\PrivateNetworkCase).
 */
class PrivateNetworkDevicesTest extends PrivateNetworkCase
{
    private const ME = '100.64.0.1';

    /** This box is the meeting point in use and is on its own network. */
    private function leading(): User
    {
        $op = $this->serving();
        $this->tick();
        $this->device(1, $this->self());
        $this->client('on', 'https://net.elm.example.test', self::ME);
        $this->tick();

        return $op;
    }

    /** A phone uses the code: it comes onto the network with the tag of the code. */
    private function phone(int $id, string $deviceId, bool $online = true): void
    {
        $this->nodes[(string) $id] = ['id' => (string) $id, 'tags' => [NetworkPolicy::deviceTag($deviceId)], 'online' => $online, 'ipAddresses' => ["100.64.0.$id"]];
    }

    private function add(User $who, string $name = 'My phone', string $kind = 'android')
    {
        return $this->actingAs($who)->postJson('/node/my-devices/act', ['act' => 'add', 'name' => $name, 'kind' => $kind]);
    }

    private function grants(): array
    {
        return json_decode((string) $this->policy, true)['grants'];
    }

    private function family(User $owner, User $person, string $role = 'adult'): string
    {
        $home = DB::table('households')->value('id') ?? (string) Str::uuid();
        if (DB::table('households')->count() === 0) {
            DB::table('households')->insert(['id' => $home, 'name' => 'Sample home', 'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $home, 'user_id' => $owner->id, 'role' => 'head', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $home, 'user_id' => $person->id, 'role' => $role, 'is_minor' => $role === 'child', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        return $home;
    }

    // ── The rules ────────────────────────────────────────────────────────────────────────────

    public function test_the_way_out_to_the_internet_is_a_rule_of_its_own_and_is_off_without_a_choice(): void
    {
        [$a, $b, $c] = array_map(fn ($i) => "0000000$i-0000-4000-8000-000000000000", [1, 2, 3]);
        [$phone, $laptop] = ['000000aa-0000-4000-8000-000000000000', '000000bb-0000-4000-8000-000000000000'];
        $links = [$a => [$b], $b => [$a], $c => []];
        $off = NetworkPolicy::text(NetworkPolicy::build($links, [$phone => [$a], $laptop => [$b]]));
        $this->assertStringNotContainsString('internet', $off);
        $this->assertStringNotContainsString('autoApprovers', $off);

        $on = NetworkPolicy::build($links, [$phone => [$a], $laptop => [$b]], [], [$a, $c, 'ffffffff-0000-4000-8000-000000000000']);
        $out = array_values(array_filter($on['grants'], fn ($g) => $g['dst'] === ['autogroup:internet']));
        // Only the phone of box a goes out through box a. The other box and the laptop do not.
        $this->assertSame([['src' => ["tag:h-$phone"], 'dst' => ['autogroup:internet'], 'ip' => ['*'], 'via' => ["tag:n-$a"]]], $out);
        $this->assertSame(['exitNode' => ["tag:n-$a", "tag:n-$c"]], $on['autoApprovers']);
        foreach ($on['grants'] as $g) {
            $this->assertStringNotContainsString('tag:h-', implode(',', $g['dst']), 'nothing reaches a device');
        }
    }

    // ── A phone of this box ──────────────────────────────────────────────────────────────────

    public function test_a_person_adds_a_phone_sees_it_come_and_removes_it_when_it_is_lost(): void
    {
        $op = $this->leading();
        $this->calls = [];
        $r = $this->add($op, "  My \n phone ")->assertOk()->assertJsonPath('devices.0.name', 'My phone')->assertJsonPath('devices.0.state', 'waiting')->assertJsonPath('code.server', 'https://net.elm.example.test');
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
        $id = $r->json('devices.0.id');
        $code = $r->json('code.key');
        $this->assertSame(['tags' => [NetworkPolicy::deviceTag($id)], 'reusable' => false], array_intersect_key(end($this->keys), ['tags' => 1, 'reusable' => 1]));
        // The rules that name the phone stand before its code is made.
        $this->assertLessThan(array_search('POST /api/v1/preauthkey', $this->calls, true), array_search('PUT /api/v1/policy', $this->calls, true));
        $this->assertSame([['src' => [NetworkPolicy::deviceTag($id)], 'dst' => [NetworkPolicy::tag($this->self())], 'ip' => ['tcp:80', 'tcp:443']]], $this->grants());

        // The code is nowhere but in that one answer.
        foreach (['node_network', 'node_network_devices', 'node_network_guests', 'node_network_members'] as $table) {
            $this->assertStringNotContainsString($code, (string) json_encode(DB::table($table)->get()));
        }
        $this->assertStringNotContainsString($code, $this->getJson('/node/my-devices/data')->assertOk()->getContent());

        $this->phone(7, $id);
        $this->tick();
        $this->getJson('/node/my-devices/data')->assertJsonPath('devices.0.state', 'on')->assertJsonPath('address', 'http://'.self::ME);
        $this->phone(7, $id, false);
        $this->tick();
        $this->getJson('/node/my-devices/data')->assertJsonPath('devices.0.state', 'off');

        $this->postJson('/node/my-devices/act', ['act' => 'remove', 'device' => $id])->assertOk()->assertJsonPath('devices', []);
        $this->assertArrayNotHasKey('7', $this->nodes);
        $this->assertTrue(end($this->keys)['ended']);
        $this->assertSame([], $this->grants());
        $this->assertSame(0, DB::table('node_network_guests')->count());
        // The box itself stays.
        $this->assertArrayHasKey('1', $this->nodes);
    }

    public function test_a_new_code_shuts_the_old_one_and_the_old_place_out(): void
    {
        $op = $this->leading();
        $id = $this->add($op)->json('devices.0.id');
        $this->phone(7, $id);
        $this->tick();
        $first = count($this->keys) - 1;
        $this->postJson('/node/my-devices/act', ['act' => 'again', 'device' => $id])->assertOk()->assertJsonPath('devices.0.state', 'waiting')->assertJsonPath('code.id', $id);
        $this->assertTrue($this->keys[$first]['ended']);
        $this->assertArrayNotHasKey('7', $this->nodes);
        // A code nobody used ends after an hour, and the page says so.
        $this->travel(61)->minutes();
        $this->client('on', 'https://net.elm.example.test', self::ME);
        $this->getJson('/node/my-devices/data')->assertJsonPath('devices.0.state', 'again');
    }

    public function test_without_the_meeting_point_no_device_is_added_and_a_removed_one_goes_later(): void
    {
        $op = $this->leading();
        $id = $this->add($op)->json('devices.0.id');
        $this->phone(7, $id);
        $this->tick();
        $this->takesPolicy = false;
        $keys = count($this->keys);
        $this->add($op, 'Second')->assertStatus(422);
        $this->assertCount($keys, $this->keys, 'no code before the rules');
        $this->assertSame(1, DB::table('node_network_devices')->count());
        $this->works = false;
        $this->postJson('/node/my-devices/act', ['act' => 'remove', 'device' => $id])->assertStatus(422);
        $this->assertArrayHasKey('7', $this->nodes);
        $this->works = $this->takesPolicy = true;
        $this->tick();
        $this->assertArrayNotHasKey('7', $this->nodes);
    }

    public function test_a_box_that_is_on_no_network_adds_no_device(): void
    {
        $this->add($this->person())->assertStatus(422);
        $this->assertSame(0, DB::table('node_network_devices')->count());
    }

    // ── Who ──────────────────────────────────────────────────────────────────────────────────

    public function test_the_grown_people_of_the_household_have_their_own_devices_and_nobody_else_has_one(): void
    {
        $op = $this->leading();
        [$adult, $child, $guest, $other] = [$this->person(false), $this->person(false), $this->person(false), $this->person(false)];
        $this->family($op, $adult);
        $this->family($op, $child, 'child');
        $this->family($op, $guest, 'guest');
        foreach ([$child, $guest, $other] as $no) {
            $this->add($no)->assertStatus(422);
            $this->getJson('/node/my-devices/data')->assertOk()->assertJsonPath('may', false)->assertJsonPath('devices', [])->assertJsonMissingPath('server');
        }
        $mine = $this->add($op, 'Laptop', 'linux')->assertOk()->json('devices.0.id');
        $theirs = $this->add($adult)->assertOk()->assertJsonCount(1, 'devices')->assertJsonPath('links', [])->json('devices.0.id');
        // A person does not see, renew or remove a device of another person. The owner of the box does.
        foreach (['again', 'remove'] as $act) {
            $this->postJson('/node/my-devices/act', ['act' => $act, 'device' => $mine])->assertStatus(422);
        }
        $this->postJson('/node/my-devices/act', ['act' => 'exit', 'on' => true])->assertForbidden();
        $this->actingAs($op)->getJson('/node/my-devices/data')->assertJsonCount(2, 'devices');
        // Who leaves the household takes no device along.
        $this->phone(8, $theirs);
        DB::table('household_members')->where('user_id', $adult->id)->update(['status' => 'left']);
        $this->tick();
        $this->assertSame([$mine], DB::table('node_network_devices')->pluck('id')->all());
        $this->assertArrayNotHasKey('8', $this->nodes);
    }

    public function test_a_person_has_a_fixed_number_of_devices(): void
    {
        $op = $this->leading();
        $adult = $this->person(false);
        $this->family($op, $adult);
        for ($i = 0; $i < PersonalDevices::MOST_EACH; $i++) {
            DB::table('node_network_devices')->insert(['id' => (string) Str::uuid(), 'user_id' => $adult->id, 'name' => 'Old', 'kind' => 'mac', 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->add($adult)->assertStatus(422);
        $this->add($op)->assertOk();
    }

    public function test_a_shared_screen_shows_no_code(): void
    {
        $op = $this->leading();
        $this->withSession(['kiosk' => true]);
        $this->add($op)->assertForbidden();
        $this->getJson('/node/my-devices/data')->assertOk()->assertJsonPath('shared_screen', true);
        $this->withSession(['kiosk' => false, 'display' => ['opened_by' => 'pin']]);
        $this->add($op)->assertForbidden();
        $this->postJson('/node/my-devices/act', ['act' => 'exit', 'on' => true])->assertForbidden();
    }

    // ── A phone of a box that follows another one ────────────────────────────────────────────

    public function test_a_box_asks_the_meeting_point_of_a_linked_box_and_only_it_can_open_the_code(): void
    {
        $oak = $this->box('Oak');
        $op = $this->follows($oak);
        $this->client('on', $oak['meeting'], self::ME);
        $this->tick();
        $own = app(InstanceIdentityService::class)->publicKey();
        $this->others[$oak['url']]['device'] = fn (array $in) => ['state' => 'key', 'key' => InstanceIdentityService::sealTo($own, json_encode(['schema' => 'private-network-key', 'key' => 'sample-phone-code', 'from' => $oak['server_id'], 'to' => $this->self(), 'network_id' => $oak['network'], 'device' => $in['device']]))];
        $r = $this->add($op)->assertOk()->assertJsonPath('code.key', 'sample-phone-code')->assertJsonPath('code.server', $oak['meeting']);
        $id = $r->json('devices.0.id');
        // The hello names the devices, and it goes each minute while a code is out.
        $states = ['devices' => [$id => ['address' => '100.64.0.9', 'online' => true]], 'houses' => []];
        $this->others[$oak['url']]['hello'] += $states;
        $this->sent = [];
        $this->tick();
        $hello = collect($this->sent)->first(fn ($s) => $s[1]['type'] === 'hello')[1];
        $this->assertSame([[$id], false, []], [$hello['devices'], $hello['exits'], $hello['lets_in']]);
        $this->getJson('/node/my-devices/data')->assertJsonPath('devices.0.state', 'on');

        // A code for another device or another box is not taken.
        $this->others[$oak['url']]['device'] = ['state' => 'key', 'key' => InstanceIdentityService::sealTo($own, json_encode(['schema' => 'private-network-key', 'key' => 'sample-phone-code', 'from' => $oak['server_id'], 'to' => $this->self(), 'network_id' => $oak['network'], 'device' => (string) Str::uuid()]))];
        $this->add($op, 'Second')->assertStatus(422);

        // The phone is lost. The meeting point is told at once, and the next hello does not name it either.
        $this->others[$oak['url']]['device_end'] = ['state' => 'gone'];
        $this->postJson('/node/my-devices/act', ['act' => 'remove', 'device' => $id])->assertOk();
        $this->assertSame(['type' => 'device_end', 'device' => $id], end($this->sent)[1]);
        $this->tick();
        $this->assertSame([], collect($this->sent)->last(fn ($s) => $s[1]['type'] === 'hello')[1]['devices']);
    }

    public function test_after_a_move_of_the_role_a_device_needs_a_new_code(): void
    {
        $oak = $this->box('Oak');
        $pine = $this->box('Pine');
        $op = $this->follows($oak, [$pine['server_id']]);
        $this->client('on', $oak['meeting'], self::ME);
        $this->tick();
        DB::table('node_network_devices')->insert(['id' => $id = (string) Str::uuid(), 'user_id' => $op->id, 'name' => 'Phone', 'kind' => 'iphone', 'primary_server_id' => $oak['server_id'], 'address' => '100.64.0.9', 'online' => true, 'key_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->getJson('/node/my-devices/data')->assertJsonPath('devices.0.state', 'on');
        $this->others[$oak['url']]['hello'] = ['state' => 'moved', 'network_id' => $oak['network'], 'epoch' => 2, 'url' => $pine['meeting'], 'name' => 'Pine', 'primary' => $pine['server_id'], 'successors' => []];
        $this->travel(6)->minutes();
        $this->tick();
        $this->assertSame($pine['server_id'], $this->row()->primary_server_id);
        $this->getJson('/node/my-devices/data')->assertJsonPath('devices.0.state', 'again');
    }

    // ── The meeting point serves the devices of other boxes ──────────────────────────────────

    public function test_the_meeting_point_gives_a_code_only_to_the_box_of_the_device(): void
    {
        $this->serving();
        [$oak, $pine, $ash] = [$this->box('Oak'), $this->box('Pine'), $this->box('Ash', false)];
        $network = DB::table('node_network')->value('network_id');
        $hello = fn (array $b, array $devices = []) => $this->fromBox($b, ['type' => 'hello', 'links' => [$this->self()], 'devices' => $devices])->assertOk();
        $hello($oak);
        $hello($pine);
        $id = (string) Str::uuid();
        $ask = fn (array $b, string $device, ?string $net = null) => $this->fromBox($b, ['type' => 'device', 'network_id' => $net ?? $network, 'device' => $device]);
        $ask($ash, $id)->assertForbidden();
        $ask($oak, 'phone')->assertStatus(422);
        $ask($oak, $id, (string) Str::uuid())->assertJsonPath('state', 'closed');
        $sealed = $ask($oak, $id)->assertOk()->assertJsonPath('state', 'key')->json('key');
        $this->assertSame($id, $this->open($oak, $sealed)['device']);
        $this->assertStringNotContainsString($this->open($oak, $sealed)['key'], (string) json_encode(DB::table('node_network_guests')->get()));

        // Another box can neither take the device nor end it.
        $ask($pine, $id)->assertJsonPath('state', 'later');
        $this->phone(9, $id);
        $this->tick();
        $this->fromBox($pine, ['type' => 'device_end', 'device' => $id])->assertOk();
        $this->assertArrayHasKey('9', $this->nodes);
        $hello($pine)->assertJsonPath('devices', []);
        $hello($oak, [$id])->assertJsonPath("devices.$id.online", true)->assertJsonPath("devices.$id.address", '100.64.0.9');

        // The box does not name it any more. A fresh one stays a moment, because the list can be older.
        $hello($oak);
        $this->assertArrayHasKey('9', $this->nodes);
        $this->travel(3)->minutes();
        $hello($oak);
        $this->assertArrayNotHasKey('9', $this->nodes);

        // The link ends: the devices of that box go with it.
        $second = (string) Str::uuid();
        $ask($oak, $second)->assertJsonPath('state', 'key');
        $this->phone(10, $second);
        $this->unlink($oak);
        $this->tick();
        $this->assertArrayNotHasKey('10', $this->nodes);
        $this->assertSame(0, DB::table('node_network_guests')->count());
    }

    public function test_a_linked_box_opens_for_devices_only_when_its_owner_lets_them_in(): void
    {
        $op = $this->leading();
        $oak = $this->box('Oak');
        $id = $this->add($op)->json('devices.0.id');
        $hello = fn (array $more = []) => $this->fromBox($oak, ['type' => 'hello', 'links' => [$this->self()], 'devices' => []] + $more)->assertOk();
        $hello();
        $this->tick();
        $of = fn (string $device) => array_merge(...array_column(array_filter($this->grants(), fn ($g) => $g['src'] === [NetworkPolicy::deviceTag($device)]), 'dst'));
        $self = NetworkPolicy::tag($this->self());
        $there = NetworkPolicy::tag($oak['server_id']);
        $this->assertSame([$self], $of($id));

        $hello(['lets_in' => [$this->self()], 'exits' => true, 'own_url' => 'https://my.oak.example.test']);
        $this->tick();
        $this->assertEqualsCanonicalizing([$self, $there, 'autogroup:internet'], $of($id));
        $this->getJson('/node/my-devices/data')->assertJsonPath('houses.0.url', 'https://my.oak.example.test')->assertJsonPath('through.0.app', 'n-'.substr($oak['server_id'], 0, 8));
        // An address that is no box address is not shown.
        $hello(['lets_in' => [$this->self()], 'own_url' => 'https://my.oak.example.test/"><x']);
        $this->tick();
        $this->getJson('/node/my-devices/data')->assertJsonPath('houses.0.url', null);

        // The other direction: this owner lets the devices of the other box in.
        $theirs = (string) Str::uuid();
        $this->fromBox($oak, ['type' => 'device', 'network_id' => $this->row()->network_id, 'device' => $theirs])->assertJsonPath('state', 'key');
        $this->tick();
        $this->assertSame([$there], $of($theirs));
        $this->postJson('/node/my-devices/act', ['act' => 'let_in', 'node' => (string) Str::uuid(), 'on' => true])->assertStatus(422);
        $this->postJson('/node/my-devices/act', ['act' => 'let_in', 'node' => $oak['server_id'], 'on' => true])->assertOk()->assertJsonPath('links.0.on', true);
        $this->assertEqualsCanonicalizing([$self, $there], $of($theirs));
        $this->postJson('/node/my-devices/act', ['act' => 'let_in', 'node' => $oak['server_id'], 'on' => false])->assertOk();
        $this->assertSame([$there], $of($theirs));
    }

    // ── The way out ──────────────────────────────────────────────────────────────────────────

    public function test_the_owner_switches_the_way_out_on_and_off(): void
    {
        $op = $this->leading();
        $this->add($op)->assertOk()->assertJsonPath('exits', false)->assertJsonPath('through', []);
        $file = $this->dir.'/net/exit';
        $this->tick();
        $this->assertSame('', trim((string) file_get_contents($file)));
        $this->assertStringNotContainsString('internet', (string) $this->policy);

        $this->postJson('/node/my-devices/act', ['act' => 'exit', 'on' => true])->assertOk()->assertJsonPath('exits', true)->assertJsonPath('through.0.app', 'n-'.substr($this->self(), 0, 8));
        $this->assertStringContainsString('"via":["'.NetworkPolicy::tag($this->self()).'"]', (string) $this->policy);
        $this->tick();
        $this->assertSame('on', trim((string) file_get_contents($file)));

        $this->postJson('/node/my-devices/act', ['act' => 'exit', 'on' => false])->assertOk();
        $this->assertStringNotContainsString('internet', (string) $this->policy);
        $this->tick();
        $this->assertSame('', trim((string) file_get_contents($file)));
    }

    // ── The address of this box ──────────────────────────────────────────────────────────────

    public function test_devices_open_the_box_by_its_name_when_the_record_and_the_certificate_are_there(): void
    {
        $op = $this->leading();
        DB::table('node_network')->update(['host' => null]);
        $this->certificate('elm.example.test');
        $made = [];
        $this->app->instance(NodeRecords::class, new class($made) extends NodeRecords
        {
            public function __construct(public array &$made) {}

            public function publish(array $records): array
            {
                $this->made = array_merge($this->made, $records);

                return ['ok' => $this->made[1] ?? null !== null, 'records' => [], 'message' => ''];
            }
        });
        Schema::hasTable('node_public_access') ?: Schema::create('node_public_access', fn ($t) => [$t->uuid('id')->primary(), $t->string('method')->nullable(), $t->string('public_host')->nullable(), $t->timestampsTz()]);
        DB::table('node_public_access')->insert(['id' => (string) Str::uuid(), 'method' => 'tunnel', 'public_host' => 'elm.example.test', 'created_at' => now(), 'updated_at' => now()]);

        $conf = fn () => (string) @file_get_contents($this->dir.'/tls/conf/sites.conf');
        $this->assertStringNotContainsString('7482', $conf());
        $this->add($op)->assertOk();
        $this->assertStringContainsString('listen 7482 ssl proxy_protocol;', $conf());
        $this->tick();
        // This box may not write the record: the page shows it to copy, and the number works until then.
        $record = ['type' => 'A', 'host' => 'my.elm.example.test', 'value' => self::ME];
        $this->assertSame([$record], $made);
        $this->getJson('/node/my-devices/data')->assertJsonPath('record', $record)->assertJsonPath('address', 'http://'.self::ME);
        $this->tick();
        $this->assertCount(1, $made, 'not every minute');
        $this->travel(61)->minutes();
        $this->client('on', 'https://net.elm.example.test', self::ME);
        $this->tick();
        $this->assertCount(2, $made);
        $this->getJson('/node/my-devices/data')->assertJsonPath('record', null)->assertJsonPath('address', 'https://my.elm.example.test');
        $this->assertTrue(NodeRecords::valid($record));

        $this->postJson('/node/my-devices/act', ['act' => 'remove', 'device' => DB::table('node_network_devices')->value('id')])->assertOk();
        $this->assertStringNotContainsString('7482', $conf());
    }

    private function certificate(string $name): void
    {
        $dir = $this->dir.'/tls';
        @mkdir($dir, 0755, true);
        $conf = $this->dir.'/openssl.cnf';
        file_put_contents($conf, "[req]\ndistinguished_name=dn\nx509_extensions=e\n[dn]\n[e]\nsubjectAltName=DNS:$name,DNS:*.$name\n");
        $options = ['config' => $conf, 'x509_extensions' => 'e', 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'digest_alg' => 'sha256'];
        $key = openssl_pkey_new($options);
        $crt = openssl_csr_sign(openssl_csr_new(['commonName' => $name], $key, $options), null, $key, 30, $options);
        openssl_x509_export_to_file($crt, "$dir/wildcard.$name.crt");
        openssl_pkey_export_to_file($key, "$dir/wildcard.$name.key", null, $options);
        $this->assertNotNull(app(TlsSites::class)->covering('my.'.$name));
    }

    public function test_the_guard_takes_devices_on_the_two_web_ports_and_no_signed_messages_there(): void
    {
        $pass = str_replace("\r", '', (string) file_get_contents(base_path('docker/private-net/pass.cfg')));
        preg_match_all('/^ +bind (\S+)/m', $pass, $m);
        $this->assertSame(['127.0.0.1:7480', '127.0.0.1:7481', '127.0.0.1:443', '127.0.0.1:80'], $m[1]);
        $devices = strstr(strstr($pass, "frontend devices\n"), "\nbackend", true);
        $this->assertStringContainsString('deny_status 404 if { path_beg /api/federation }', $devices);
        $this->assertStringContainsString('set-header X-Forwarded-For 100.64.0.1', $devices);
        $this->assertSame([80, 443], config('private_network.device_ports'));
    }

    // ── The page, and a box before its update ────────────────────────────────────────────────

    public function test_the_page_shows_the_devices(): void
    {
        $op = $this->leading();
        $this->add($op)->assertOk();
        $this->actingAs($op)->get('/node/my-devices')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Node/MyDevices', false)->where('may', true)->where('on', true)->has('devices', 1)->missing('code'));
        auth()->logout();
        $this->getJson('/node/my-devices/data')->assertUnauthorized();
    }

    public function test_the_assistant_lists_and_removes_devices_and_turns_the_switches(): void
    {
        $op = $this->leading();
        $oak = $this->box('Oak');
        $adult = $this->person(false);
        $this->family($op, $adult);
        $this->add($adult, 'Blue phone')->assertOk();
        // The list goes by the time of the entry. The clock of the test stands still, so it is moved.
        $this->travel(1)->seconds();
        $this->add($op, 'Work laptop', 'linux')->assertOk();
        $tools = app(PersonalDeviceTools::class);
        [$me, $their] = [(string) $op->id, (string) $adult->id];

        $this->assertStringContainsString('Blue phone, Work laptop', $tools->run($me, 'pvd_list', [])['text']);
        $this->assertStringNotContainsString('Work laptop', $tools->run($their, 'pvd_list', [])['text']);
        // A device is never guessed, and a person removes only their own.
        $this->assertStringContainsString('Blue phone', (string) $tools->missing($their, 'pvd_remove', ['text' => 'i lost my phone']));
        $this->assertNotNull($tools->missing($their, 'pvd_remove', ['text' => 'remove the work laptop']));
        $tools->run($their, 'pvd_remove', ['text' => 'take the blue phone off the private network']);
        $this->assertSame(['Work laptop'], DB::table('node_network_devices')->pluck('name')->all());

        // The switches are for the owner, and need a yes or a no.
        foreach (['pvd_exit', 'pvd_let'] as $tool) {
            $this->assertNotNull($tools->missing($their, $tool, ['state' => 'on', 'text' => 'oak box']));
            $this->assertNotNull($tools->missing($me, $tool, ['text' => 'oak box']));
        }
        $this->assertSame(['state' => 'off'], PersonalDeviceTools::switchWords('Do not send the internet through this box'));
        $this->assertSame(['state' => 'on'], PersonalDeviceTools::switchWords('Let the devices use the internet through this box'));
        $tools->run($me, 'pvd_exit', ['state' => 'on']);
        $this->assertTrue((bool) $this->row()->exits);
        $this->assertNotNull($tools->missing($me, 'pvd_let', ['state' => 'on', 'text' => 'let the devices in']));
        $tools->run($me, 'pvd_let', ['state' => 'on', 'text' => 'let the devices of the oak box open this box']);
        $this->assertSame([$oak['server_id']], json_decode((string) $this->row()->lets_in, true));
    }

    public function test_the_guide_says_how_it_stands_and_holds_no_code(): void
    {
        $guide = app(OwnDeviceGuide::class);
        $keys = fn (User $who) => array_column($guide->run('dev.state', FlowHolder::person($who), [])['lines'], 'key');
        $op = $this->person();
        $this->assertSame(['od_no_network_owner'], $keys($op));
        $this->assertSame(['od_not_you'], $keys($this->person(false)));
        $op = $this->leading();
        $this->assertSame(['od_ready', 'od_no_device', 'od_address'], $keys($op));
        $code = $this->add($op)->json('code.key');
        $said = $guide->run('dev.state', FlowHolder::person($op), []);
        $this->assertContains('od_is_waiting', array_column($said['lines'], 'key'));
        $this->assertStringNotContainsString($code, (string) json_encode($said));
    }

    public function test_a_box_before_its_database_update_works_as_before(): void
    {
        $op = $this->leading();
        $oak = $this->box('Oak');
        Schema::drop('node_network_devices');
        (new \ReflectionProperty(PersonalDevices::class, 'ready'))->setValue(null, null);
        $this->tick();
        $this->fromBox($oak, ['type' => 'hello', 'links' => [$this->self()], 'devices' => []])->assertOk()->assertJsonPath('state', 'member');
        $this->fromBox($oak, ['type' => 'device', 'network_id' => $this->row()->network_id, 'device' => (string) Str::uuid()])->assertOk()->assertJsonPath('state', 'closed');
        $this->actingAs($op)->getJson('/node/my-devices/data')->assertOk()->assertJsonPath('ready', false);
        $this->add($op)->assertStatus(422);
        $this->assertNull(MeetingPoint::publicHostname());
    }
}
