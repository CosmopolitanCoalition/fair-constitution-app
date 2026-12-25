<?php

namespace Tests\Feature;

use App\Services\Assistant\Network\PrivateNetworkTools;
use App\Services\Federation\InstanceIdentityService;
use App\Services\PrivateNetwork\MeetingPoint;
use App\Services\PrivateNetwork\NetworkPolicy;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\PrivateNetworkCase;

/**
 * W-1112 - the private network between linked boxes: the meeting point, the one-time keys, the rules and the
 * move of the role. The program Headscale is a stand-in in memory behind the HTTP client, and so are the other
 * boxes. No program starts and no address is asked. Runs on the sqlite fixture connection.
 */
class PrivateNetworkTest extends PrivateNetworkCase
{
    // ── The rules ────────────────────────────────────────────────────────────────────────────

    public function test_a_box_reaches_only_the_mesh_port_of_a_box_when_both_say_they_are_linked(): void
    {
        [$a, $b, $c, $d] = array_map(fn ($i) => "0000000$i-0000-4000-8000-000000000000", [1, 2, 3, 4]);
        // a and b say it both. c says that it is linked with a, and a does not say so. d is linked with nobody.
        $p = json_decode(NetworkPolicy::text(NetworkPolicy::build([$a => [$b], $b => [$a, strtoupper($a)], $c => [$a, $b], $d => []])), true);
        $this->assertSame([
            ['src' => ["tag:n-$b"], 'dst' => ["tag:n-$a"], 'ip' => ['tcp:7480']],
            ['src' => ["tag:n-$a"], 'dst' => ["tag:n-$b"], 'ip' => ['tcp:7480']],
        ], $p['grants']);
        $this->assertSame(["tag:n-$a", "tag:n-$b", "tag:n-$c", "tag:n-$d"], array_keys($p['tagOwners']));

        // With no link the text still has rules in it, and they let nothing pass. An empty text would let all pass.
        $this->assertSame('{"tagOwners":{},"grants":[]}', NetworkPolicy::text(NetworkPolicy::build([])));

        // A device of a household reaches the boxes of that household only, and no box reaches a device.
        $h = '000000aa-0000-4000-8000-000000000000';
        $p = NetworkPolicy::build([$a => [$b], $b => [$a], $c => []], [$h => [$a, 'ffffffff-0000-4000-8000-000000000000']]);
        $this->assertSame(['src' => ["tag:h-$h"], 'dst' => ["tag:n-$a"], 'ip' => ['tcp:80', 'tcp:443']], end($p['grants']));
        $this->assertCount(3, $p['grants']);
        $this->assertStringNotContainsString('*', NetworkPolicy::text($p));
    }

    // ── The meeting point ────────────────────────────────────────────────────────────────────

    public function test_the_owner_makes_the_box_a_meeting_point_and_it_uses_no_server_of_tailscale(): void
    {
        $this->actingAs($this->person(false))->postJson('/node/network/act', ['act' => 'serve', 'host' => 'net.elm.example.test'])->assertForbidden();
        $this->assertSame(0, DB::table('node_network')->count());

        $op = $this->person();
        $this->actingAs($op)->postJson('/node/network/act', ['act' => 'serve'])->assertStatus(422);
        $this->actingAs($op)->postJson('/node/network/act', ['act' => 'serve', 'host' => '203.0.113.4'])->assertStatus(422);
        $this->actingAs($op)->postJson('/node/network/act', ['act' => 'serve', 'host' => 'net.elm.example.test'])->assertOk()->assertJsonPath('role', 'in_use')->assertJsonPath('host', 'net.elm.example.test');
        $asked = DB::table('node_bundle_requests')->where('action', 'start')->pluck('program')->all();
        $this->assertContains('meeting_point', $asked);
        $this->assertContains('private_net', $asked);

        Artisan::call('node:private-network', ['do' => 'files']);
        $config = (string) file_get_contents($this->dir.'/meeting/etc/config.yaml');
        $this->assertStringContainsString("server_url: https://net.elm.example.test\n", $config);
        $this->assertStringContainsString("  urls: []\n", $config);
        $this->assertStringContainsString("mode: database\n", $config);
        $this->assertStringNotContainsString('tailscale.com', $config);
        $this->assertSame("https://net.elm.example.test\n", file_get_contents($this->dir.'/net/server'));

        // The app needs its key once. The command takes it from its input, and says nothing of it.
        Artisan::call('node:private-network', ['do' => 'key-needed']);
        $this->assertSame('yes', trim(Artisan::output()));
        $this->assertFalse(app(MeetingPoint::class)->keepKey('no'));
        $this->assertTrue(app(MeetingPoint::class)->keepKey(self::ADMIN."\n"));
        Artisan::call('node:private-network', ['do' => 'key-needed']);
        $this->assertSame('no', trim(Artisan::output()));
        $this->assertStringNotContainsString(self::ADMIN, json_encode([DB::table('user_secrets')->get(), DB::table('node_network')->get(), $this->getJson('/node/network/data')->json()]));
        $this->assertSame('', (string) DB::table('user_secrets')->value('hint'));
    }

    public function test_a_meeting_point_that_stopped_is_not_shown_as_running_on_its_own_box(): void
    {
        $op = $this->serving();
        // The last report of the host step says that it runs. That report stays when the program stops later.
        DB::table('node_bundle_requests')->where('program', MeetingPoint::PROGRAM)->update(['status' => 'done', 'finished_at' => now(),
            'state' => json_encode(['services' => [['service' => 'meeting', 'running' => true, 'health' => 'healthy']]])]);
        $this->getJson('/node/network/data')->assertOk()->assertJsonPath('program.state', 'running')->assertJsonPath('primary.up', null);
        $this->works = false;
        $this->getJson('/node/network/data')->assertOk()->assertJsonPath('program.state', 'stopped')->assertJsonPath('primary.up', false);
        $this->assertStringContainsString('It does not answer now.', app(PrivateNetworkTools::class)->run((string) $op->id, 'pvn_state', [])['text']);
        $this->works = true;
        $this->getJson('/node/network/data')->assertOk()->assertJsonPath('program.state', 'running');
    }

    public function test_a_linked_box_gets_a_key_that_works_once_after_the_rules_and_nobody_else_can_read_it(): void
    {
        $this->serving();
        $oak = $this->box('Oak');
        $r = $this->fromBox($oak, ['type' => 'hello', 'links' => [$this->self()], 'can_serve' => false, 'url' => null, 'need_key' => true])->assertOk()->assertJsonPath('state', 'member');
        $this->assertStringNotContainsString('sample-join-key', $r->getContent());
        $in = $this->open($oak, $r->json('key'));
        $this->assertSame(['sample-join-key-1', $this->self(), $oak['server_id']], [$in['key'], $in['from'], $in['to']]);
        $this->assertSame([['id' => '1', 'tags' => [NetworkPolicy::tag($oak['server_id'])], 'reusable' => false, 'ended' => false]], $this->keys);
        // The rules came first, and they let the two boxes reach each other on one port.
        $this->assertLessThan(array_search('POST /api/v1/preauthkey', $this->calls, true), array_search('PUT /api/v1/policy', $this->calls, true));
        $this->tick();
        $this->assertCount(2, json_decode((string) $this->policy, true)['grants']);
        $this->assertStringNotContainsString('sample-join-key', json_encode([DB::table('node_network')->get(), DB::table('node_network_members')->get()]));

        // A second question at once gives no second key. After a minute it does, and the first one ends.
        $this->fromBox($oak, ['type' => 'hello', 'links' => [], 'need_key' => true])->assertOk()->assertJsonPath('key', null);
        $this->travel(61)->seconds();
        $this->fromBox($oak, ['type' => 'hello', 'links' => [], 'need_key' => true])->assertOk();
        $this->assertTrue($this->keys[0]['ended']);
        $this->assertCount(2, $this->keys);
    }

    public function test_no_key_is_given_out_while_the_rules_cannot_be_set(): void
    {
        $this->serving();
        $oak = $this->box('Oak');
        $this->takesPolicy = false;
        $this->fromBox($oak, ['type' => 'hello', 'links' => [$this->self()], 'need_key' => true])->assertOk()->assertJsonPath('key', null);
        $this->assertSame([], $this->keys);
    }

    public function test_a_box_with_no_link_or_a_blocked_one_gets_nothing(): void
    {
        $this->serving();
        $ash = $this->box('Ash', false);
        $this->fromBox($ash, ['type' => 'hello', 'links' => [], 'need_key' => true])->assertForbidden();
        $this->fromBox($ash, ['type' => 'primary', 'network_id' => $ash['network'], 'epoch' => 9, 'url' => $ash['meeting']])->assertForbidden();
        $this->postJson(self::WIRE, ['type' => 'hello'])->assertStatus(401);
        $this->assertSame([], $this->keys);
        $oak = $this->box('Oak');
        $this->fromBox($oak, ['type' => 'other'])->assertStatus(422);
        $this->assertSame(0, DB::table('node_network_members')->where('server_id', '!=', $this->self())->count());
    }

    public function test_the_device_goes_when_the_link_ends_and_when_the_box_leaves(): void
    {
        $this->serving();
        [$oak, $pine] = [$this->box('Oak'), $this->box('Pine')];
        foreach ([$oak, $pine] as $i => $box) {
            $this->fromBox($box, ['type' => 'hello', 'links' => [$this->self()], 'need_key' => true])->assertOk();
            $this->device(5 + $i, $box['server_id']);
        }
        // A device that nobody knows goes at once.
        $this->device(9, (string) Str::uuid());
        $this->tick();
        $this->assertSame([5, 6], array_keys($this->nodes));
        $members = $this->getJson('/node/network/data')->assertOk()->json('members');
        $this->assertEqualsCanonicalizing(['Oak box', 'Pine box'], array_column($members, 'name'));
        $this->assertSame([true, true], array_column($members, 'on'));

        $this->unlink($oak);
        $this->tick();
        $this->assertSame([6], array_keys($this->nodes));
        $this->assertStringNotContainsString($oak['server_id'], (string) $this->policy);
        $this->assertTrue($this->keys[0]['ended']);

        $this->fromBox($pine, ['type' => 'bye'])->assertOk()->assertJsonPath('state', 'gone');
        $this->assertSame([], $this->nodes);
        $this->assertSame([], json_decode((string) $this->policy, true)['grants']);
    }

    public function test_the_data_of_the_meeting_point_is_copied_once_a_day(): void
    {
        $this->serving();
        $this->tick();
        $this->assertFileDoesNotExist($this->dir.'/copy/db.sqlite');
        $db = new \PDO('sqlite:'.$this->dir.'/meeting/data/db.sqlite');
        $db->exec('CREATE TABLE t (v TEXT)');
        $db->exec("INSERT INTO t VALUES ('one')");
        file_put_contents($this->dir.'/meeting/data/noise_private.key', 'sample');
        $this->tick();
        $read = fn () => (new \PDO('sqlite:'.$this->dir.'/copy/db.sqlite'))->query('SELECT count(*) FROM t')->fetchColumn();
        $this->assertSame(1, (int) $read());
        $this->assertFileExists($this->dir.'/copy/noise_private.key');
        $db->exec("INSERT INTO t VALUES ('two')");
        $this->tick();
        $this->assertSame(1, (int) $read());
        $this->travel(25)->hours();
        $this->tick();
        $this->assertSame(2, (int) $read());
    }

    // ── A box that joins ─────────────────────────────────────────────────────────────────────

    public function test_a_box_joins_with_one_choice_and_leaves_when_the_link_ends(): void
    {
        $oak = $this->box('Oak');
        $this->follows($oak);
        $this->client('waiting', $oak['meeting']);
        $me = app(InstanceIdentityService::class)->publicKey();
        $seal = fn (array $over) => InstanceIdentityService::sealTo($me, (string) json_encode($over + ['schema' => 'private-network-key', 'key' => 'sample-join-key-7', 'from' => $oak['server_id'], 'to' => $this->self(), 'network_id' => $oak['network']]));
        $answer = $this->others[$oak['url']]['hello'];

        // A key that names another sender is not used.
        $this->others[$oak['url']]['hello'] = $answer + ['key' => $seal(['from' => (string) Str::uuid()])];
        $this->tick();
        $this->assertFileDoesNotExist($this->dir.'/net/join.key');

        $this->others[$oak['url']]['hello'] = $answer + ['key' => $seal([])];
        $this->tick();
        $this->assertSame("sample-join-key-7\n", file_get_contents($this->dir.'/net/join.key'));
        $this->assertSame($oak['meeting']."\n", file_get_contents($this->dir.'/net/server'));
        [$to, $body] = end($this->sent);
        $this->assertSame([$oak['url'], 'hello', [$oak['server_id']], false, true], [$to, $body['type'], $body['links'], $body['can_serve'], $body['need_key']]);
        $this->assertStringNotContainsString('sample-join-key', json_encode(DB::table('node_network')->get()));

        $this->client('on', $oak['meeting'], '100.64.0.2');
        $this->tick();
        $this->getJson('/node/network/data')->assertJsonPath('client', 'on')->assertJsonPath('address', '100.64.0.2')->assertJsonPath('primary.up', true);

        $this->unlink($oak);
        $this->tick();
        $this->assertSame(['link_ended', null], [$this->row()->note, $this->row()->primary_server_id]);
        $this->assertSame("\n", file_get_contents($this->dir.'/net/server'));
        $this->assertFileDoesNotExist($this->dir.'/net/join.key');
    }

    public function test_a_box_is_never_put_on_a_network_that_its_owner_did_not_choose(): void
    {
        $oak = $this->box('Oak');
        $this->fromBox($oak, ['type' => 'primary', 'network_id' => $oak['network'], 'epoch' => 1, 'url' => $oak['meeting'], 'followers' => 0])->assertOk()->assertJsonPath('state', 'noted');
        $this->tick();
        $this->assertNull($this->row()->primary_server_id);
        // An address that is not a plain name on https is refused.
        foreach (['http://net.oak.example.test', 'https://net.oak.example.test/x', 'https://192.168.1.1', 'https://a@net.oak.example.test', 'https://net.oak.example.test:444'] as $bad) {
            $this->fromBox($oak, ['type' => 'primary', 'network_id' => $oak['network'], 'epoch' => 2, 'url' => $bad])->assertStatus(422);
        }
    }

    // ── The move of the role ─────────────────────────────────────────────────────────────────

    /** This box stands ready behind Oak, and Pine is linked with both. */
    private function standby(): array
    {
        [$oak, $pine] = [$this->box('Oak'), $this->box('Pine')];
        $op = $this->follows($oak, [$this->self()]);
        $this->actingAs($op)->postJson('/node/network/act', ['act' => 'serve', 'host' => 'net.elm.example.test'])->assertOk()->assertJsonPath('role', 'ready');
        app(MeetingPoint::class)->keepKey(self::ADMIN);
        $this->others[$pine['url']]['see'] = ['state' => 'down'];
        $this->tick();
        $this->assertSame([$this->self()], json_decode((string) $this->row()->successors, true));

        return [$oak, $pine, $op];
    }

    public function test_the_box_that_stands_ready_takes_the_role_after_its_wait_and_tells_the_others(): void
    {
        [$oak, $pine] = $this->standby();
        $this->up[$oak['meeting']] = false;
        $this->others[$oak['url']] = [];
        $this->tick();
        $this->travel(200)->seconds();
        $this->tick();
        $this->assertSame($oak['server_id'], $this->row()->primary_server_id, 'it waits its time first');
        $this->travel(120)->seconds();
        $this->tick();
        $this->assertSame([$this->self(), 2, $oak['network']], [$this->row()->primary_server_id, (int) $this->row()->epoch, $this->row()->network_id]);

        $this->others[$pine['url']]['primary'] = ['state' => 'following'];
        $this->tick();
        $told = array_values(array_filter($this->sent, fn ($s) => $s[0] === $pine['url'] && $s[1]['type'] === 'primary'));
        $this->assertSame([2, 'https://net.elm.example.test'], [$told[0][1]['epoch'], $told[0][1]['url']]);
    }

    public function test_the_role_stays_when_another_box_sees_the_meeting_point_or_when_this_box_is_cut_off(): void
    {
        [$oak, $pine, $op] = $this->standby();
        $this->up[$oak['meeting']] = false;
        $this->others[$oak['url']] = [];
        $this->tick();
        $this->travel(400)->seconds();
        $this->others[$pine['url']]['see'] = ['state' => 'up'];
        $this->tick();
        $this->assertSame($oak['server_id'], $this->row()->primary_server_id);
        $this->others[$pine['url']] = [];
        $this->tick();
        $this->assertSame($oak['server_id'], $this->row()->primary_server_id, 'no linked box answers: this box is the one that is cut off');
        $this->others[$pine['url']]['see'] = ['state' => 'down'];
        $this->postJson('/node/network/act', ['act' => 'by_itself', 'on' => false])->assertOk();
        $this->tick();
        $this->assertSame($oak['server_id'], $this->row()->primary_server_id, 'the owner said: only when I say');
        $this->works = false;
        $this->postJson('/node/network/act', ['act' => 'move'])->assertStatus(422);
        $this->works = true;
        $this->postJson('/node/network/act', ['act' => 'move'])->assertOk()->assertJsonPath('role', 'in_use');
    }

    public function test_the_first_box_gives_the_role_up_when_others_followed_the_new_one_and_keeps_it_when_nobody_did(): void
    {
        $this->serving();
        [$oak, $pine] = [$this->box('Oak'), $this->box('Pine')];
        foreach ([$oak, $pine] as $box) {
            $this->fromBox($box, ['type' => 'hello', 'links' => [$this->self()], 'can_serve' => $box === $oak, 'url' => $box['meeting'], 'need_key' => false])->assertOk();
        }
        $this->tick();
        $say = fn (array $box, int $followers) => $this->fromBox($box, ['type' => 'primary', 'network_id' => $this->row()->network_id, 'epoch' => 2, 'url' => $box['meeting'], 'followers' => $followers])->assertOk()->json('state');
        $this->assertSame('older', $say($pine, 3), 'Pine never stood in the line');
        $this->assertSame('still_primary', $say($oak, 0));
        $this->assertSame($this->self(), $this->row()->primary_server_id);
        $this->assertSame('following', $say($oak, 1));
        $this->assertSame([$oak['server_id'], 2], [$this->row()->primary_server_id, (int) $this->row()->epoch]);
        $this->assertSame(0, DB::table('node_network_members')->count());
        // It is told where the role is now when a box still asks here.
        $this->fromBox($pine, ['type' => 'hello', 'links' => [], 'need_key' => true])->assertOk()->assertJsonPath('state', 'moved')->assertJsonPath('primary', $oak['server_id'])->assertJsonMissingPath('key');
    }

    public function test_a_box_of_the_line_cannot_say_the_role_away_while_others_still_ask_here(): void
    {
        $this->serving();
        [$oak, $pine] = [$this->box('Oak'), $this->box('Pine')];
        $hello = fn (array $box) => $this->fromBox($box, ['type' => 'hello', 'links' => [$this->self()], 'can_serve' => $box === $oak, 'url' => $box['meeting'], 'need_key' => false])->assertOk();
        $hello($oak);
        $hello($pine);
        $this->device(2, $oak['server_id']);
        $this->device(3, $pine['server_id']);
        $this->tick();
        $say = fn () => $this->fromBox($oak, ['type' => 'primary', 'network_id' => $this->row()->network_id, 'epoch' => 2, 'url' => $oak['meeting'], 'followers' => 50])->assertOk()->json('state');
        $this->assertSame('still_primary', $say());
        $this->assertSame([$this->self(), 1], [$this->row()->primary_server_id, (int) $this->row()->epoch]);
        // The program of this box is down: the role goes on.
        $this->works = false;
        $this->assertSame('following', $say());
    }

    public function test_the_first_box_gives_the_role_up_when_nobody_asks_there_any_more(): void
    {
        $this->serving();
        [$oak, $pine] = [$this->box('Oak'), $this->box('Pine')];
        foreach ([$oak, $pine] as $box) {
            $this->fromBox($box, ['type' => 'hello', 'links' => [$this->self()], 'can_serve' => $box === $oak, 'url' => $box['meeting'], 'need_key' => false])->assertOk();
        }
        $this->device(3, $pine['server_id']);
        $this->tick();
        $this->travel(500)->seconds();
        $this->fromBox($oak, ['type' => 'primary', 'network_id' => $this->row()->network_id, 'epoch' => 2, 'url' => $oak['meeting'], 'followers' => 1])->assertOk()->assertJsonPath('state', 'following');
    }

    public function test_the_role_goes_back_only_to_a_box_whose_public_name_answers(): void
    {
        [$oak, $pine] = $this->standby();
        $this->up[$oak['meeting']] = false;
        $this->others[$oak['url']] = [];
        $this->tick();
        $this->travel(320)->seconds();
        $this->tick();
        $this->assertSame($this->self(), $this->row()->primary_server_id);
        // Oak runs, but its port is closed: it says that it has the role, and nobody can reach it there.
        $this->others[$oak['url']]['primary'] = ['state' => 'still_primary', 'network_id' => $oak['network'], 'epoch' => 1, 'url' => $oak['meeting'], 'name' => 'Oak'];
        $this->travel(300)->seconds();
        $this->tick();
        $this->assertSame($this->self(), $this->row()->primary_server_id);
        $this->up[$oak['meeting']] = true;
        $this->travel(300)->seconds();
        $this->tick();
        $this->assertSame($oak['server_id'], $this->row()->primary_server_id);
    }

    public function test_the_owner_hands_the_role_over_and_only_the_meeting_point_in_use_can_do_that(): void
    {
        [$oak, $pine] = $this->standby();
        $over = ['type' => 'handover', 'network_id' => $oak['network'], 'epoch' => 2];
        $this->fromBox($pine, $over)->assertStatus(409);
        $this->fromBox($oak, ['epoch' => 5] + $over)->assertStatus(409);
        $this->fromBox($oak, $over)->assertOk()->assertJsonPath('state', 'taken')->assertJsonPath('url', 'https://net.elm.example.test');
        $this->assertSame([$this->self(), $oak['server_id']], [$this->row()->primary_server_id, $this->row()->before_server_id]);

        // And back: this box asks Oak to take it. A box that says no changes nothing.
        $this->fromBox($oak, ['type' => 'hello', 'links' => [$this->self()], 'can_serve' => true, 'url' => $oak['meeting'], 'need_key' => false])->assertOk();
        $this->postJson('/node/network/act', ['act' => 'move', 'node' => $pine['server_id']])->assertStatus(422);
        $this->others[$oak['url']]['handover'] = ['state' => 'not_ready'];
        $this->postJson('/node/network/act', ['act' => 'move', 'node' => $oak['server_id']])->assertStatus(422);
        $this->assertSame($this->self(), $this->row()->primary_server_id);
        $this->others[$oak['url']]['handover'] = fn ($b) => ['state' => 'taken', 'network_id' => $b['network_id'], 'epoch' => $b['epoch'], 'url' => $oak['meeting'], 'name' => 'Oak'];
        $this->postJson('/node/network/act', ['act' => 'move', 'node' => $oak['server_id']])->assertOk()->assertJsonPath('role', 'ready');
    }

    public function test_switching_off_the_meeting_point_is_never_refused(): void
    {
        $this->serving();
        $this->works = false;
        $this->postJson('/node/network/act', ['act' => 'leave'])->assertStatus(422);
        $this->postJson('/node/network/act', ['act' => 'stop'])->assertOk()->assertJsonPath('serving', false)->assertJsonPath('role', 'none');
        $this->assertSame('stop', DB::table('node_bundle_requests')->where('program', 'meeting_point')->value('action'));
        $oak = $this->box('Oak');
        $this->fromBox($oak, ['type' => 'hello', 'links' => [], 'need_key' => true])->assertOk()->assertExactJson(['state' => 'closed']);
    }

    // ── The page and the assistant ───────────────────────────────────────────────────────────

    public function test_everybody_reads_if_the_box_is_on_the_network_and_only_the_owner_reads_the_rest(): void
    {
        $this->get('/node/network')->assertRedirect();
        $this->serving();
        $oak = $this->box('Oak');
        $this->fromBox($oak, ['type' => 'hello', 'links' => [$this->self()], 'need_key' => false])->assertOk();
        $this->get('/node/network')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Node/PrivateNetwork', false)->where('can_manage', true)->where('role', 'in_use')->has('members', 1));
        $this->actingAs($this->person(false));
        $r = $this->getJson('/node/network/data')->assertOk()->assertJsonPath('can_manage', false)->assertJsonPath('role', 'in_use')->assertJsonPath('members', []);
        $this->assertStringNotContainsString('Oak', $r->getContent());
        foreach (['serve', 'stop', 'join', 'leave', 'move', 'by_itself'] as $act) {
            $this->postJson('/node/network/act', ['act' => $act])->assertForbidden();
        }
        // Before the database update the page still answers.
        Schema::drop('node_network');
        $this->actingAs($this->person())->getJson('/node/network/data')->assertOk()->assertJsonPath('ready', false);
        $this->postJson('/node/network/act', ['act' => 'stop'])->assertStatus(422);
    }

    public function test_the_assistant_does_the_same_acts_for_the_owner_only(): void
    {
        $tools = app(PrivateNetworkTools::class);
        $oak = $this->box('Oak');
        $op = $this->person();
        $other = $this->person(false);
        foreach (PrivateNetworkTools::TOOLS as $tool) {
            $this->assertNotNull($tools->missing((string) $other->id, $tool, ['state' => 'on', 'text' => 'oak']), $tool);
        }
        $this->assertStringContainsString('on no private network', $tools->run((string) $op->id, 'pvn_state', [])['text']);
        $this->assertNotNull($tools->missing((string) $op->id, 'pvn_join', []));
        $this->fromBox($oak, ['type' => 'primary', 'network_id' => $oak['network'], 'epoch' => 1, 'url' => $oak['meeting'], 'followers' => 0])->assertOk();
        $this->assertNull($tools->missing((string) $op->id, 'pvn_join', ['text' => 'join the private network']));
        $tools->run((string) $op->id, 'pvn_join', ['text' => 'join the private network']);
        $this->assertSame($oak['server_id'], $this->row()->primary_server_id);
        $this->assertStringContainsString('The meeting point is Oak box.', $tools->run((string) $op->id, 'pvn_state', [])['text']);
        $this->assertSame(['state' => 'off'], PrivateNetworkTools::switchWords('The meeting point does not move by itself, not by itself'));
        $this->assertSame(['state' => 'on'], PrivateNetworkTools::switchWords('Let it move by itself'));
        $this->assertSame([], PrivateNetworkTools::switchWords('The meeting point'));
        $tools->run((string) $op->id, 'pvn_itself', ['state' => 'off']);
        $this->assertFalse((bool) $this->row()->moves_by_itself);
        $tools->run((string) $op->id, 'pvn_leave', []);
        $this->assertNull($this->row()->primary_server_id);
    }
}
