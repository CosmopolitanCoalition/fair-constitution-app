<?php

namespace Tests\Feature;

use App\Console\Commands\NodeZoneServeCommand;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Links\JoinLinks;
use App\Services\Node\ReachDocument;
use App\Services\Node\ZoneAnswers;
use App\Services\Node\ZoneData;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\MeshBoxes;
use Tests\TestCase;

/**
 * W-0497 - the name server of a box, with three boxes in one test.
 *
 * The root box holds "earth". The community box holds "elm.earth". The household box holds
 * "home.elm.earth". Each box is its own sqlite database with its own node identity (MeshBoxes).
 * The household box asks the community box to join, and the community box asks the root box:
 * the real signed join requests, approved by the operator of the box above. A resolver in this
 * test then starts at the root box and follows each delegation down, the way a resolver on the
 * internet does: it sends the standard DNS question packet to the box at the address the answer
 * before named, and reads the standard answer packet.
 *
 * Left for the desk (a real run): start the "names" part on a box
 * (docker compose --profile names up -d names) and ask it with dig from another machine.
 */
class ZoneNameServerTest extends TestCase
{
    use MeshBoxes;

    private const ROOT = 'mesh.example.test';

    /** box => [name, address of the box as a web address, tree name, public address] */
    private const BOXES = [
        'root' => ['Earth box', 'https://198.51.100.1', 'earth', '198.51.100.1'],
        'town' => ['Elm box', 'https://198.51.100.2', 'elm.earth', '198.51.100.2'],
        'home' => ['Home box', 'https://198.51.100.3', 'home.elm.earth', '198.51.100.3'],
    ];

    /** @var array<string, User> the operator of each box */
    private array $operators = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['cga.reach.mesh_roots' => [self::ROOT]]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, ThrottleRequests::class]);
        $this->makeBoxes(array_map(fn ($b) => [$b[0], $b[1]], self::BOXES));
        foreach (self::BOXES as $box => [, , $tree, $address]) {
            $this->on($box, function () use ($box, $tree, $address) {
                DB::table('instance_settings')->update(['tree_name' => $tree]);
                DB::table('node_zone')->insert(['id' => (string) Str::uuid(), 'ipv4' => $address, 'ttl' => 600, 'created_at' => now(), 'updated_at' => now()]);
                $id = (string) Str::uuid();
                DB::table('users')->insert(['id' => $id, 'name' => 'Operator of '.$box, 'email' => $box.'@example.test', 'password' => Hash::make('pw'),
                    'is_operator' => true, 'created_at' => now(), 'updated_at' => now()]);
                $this->operators[$box] = User::query()->findOrFail($id);
            });
        }
        $reach = [];
        foreach (self::BOXES as $box => [, $url, $tree]) {
            $reach[$box] = ['name' => $tree, 'datastores' => [], 'addresses' => [['transport' => 'https', 'url' => $url]]];
        }
        $this->boxesKnowEachOther('root', 'town', $reach);
        $this->boxesKnowEachOther('town', 'home', $reach);
        $this->useBox('root');
    }

    protected function tearDown(): void
    {
        $this->endBoxes();
        parent::tearDown();
    }

    protected function boxServices(): array
    {
        return [ReachDocument::class, ZoneData::class, ZoneAnswers::class, JoinLinks::class];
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
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_12_140000_owned_credentials', '2026_12_13_120000_create_households',
            '2026_12_17_150000_instance_settings_tree_name', '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_18_170000_create_node_zone_and_relays'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
    }

    /** The box below asks the box above to join its community. The operator of the box above approves. */
    private function joins(string $below, string $above): void
    {
        $this->on($below, fn () => $this->actingAs($this->operators[$below])->postJson('/node/links/requests', [
            'kind' => 'community', 'peer_id' => $this->boxIds[$above]['peer_id'], 'target' => '', 'scopes' => ['members'],
        ])->assertOk());
        $this->on($above, function () use ($above) {
            $id = (string) DB::table('join_requests')->where('direction', 'incoming')->where('status', 'pending')->value('id');
            $this->assertNotSame('', $id, 'the request of the box below arrived');
            $this->actingAs($this->operators[$above])->postJson("/node/links/requests/$id/decide", ['approve' => true])->assertOk();
        });
    }

    /** The box that answers at an address. */
    private function boxAt(string $address): ?string
    {
        foreach (self::BOXES as $box => $b) {
            if ($b[3] === $address) {
                return $box;
            }
        }

        return null;
    }

    /** One DNS question to one box, in the wire form, and its answer opened. */
    private function ask(string $box, string $name, string $type = 'A'): array
    {
        $packet = $this->on($box, fn () => app(ZoneAnswers::class)->answer(ZoneAnswers::question($name, $type, 77)));
        $this->assertNotNull($packet, "$box answered");
        $open = ZoneAnswers::open($packet);
        $this->assertNotNull($open);
        $this->assertSame(77, $open['id']);

        return $open;
    }

    /**
     * Resolves a name from the root box down. Returns the boxes asked, in order, and the last answer.
     *
     * @return array{path: list<string>, answer: array<string, mixed>}
     */
    private function resolve(string $name, string $type = 'A'): array
    {
        $box = 'root';
        $path = [];
        for ($hop = 0; $hop < 8; $hop++) {
            $path[] = $box;
            $answer = $this->ask($box, $name, $type);
            if ($answer['answers'] !== [] || $answer['authoritative'] || $answer['rcode'] !== 0) {
                return ['path' => $path, 'answer' => $answer];
            }
            // A referral: the name server of the box below, and its address beside it.
            $this->assertNotSame([], $answer['authority'], 'a referral names a name server');
            $server = rtrim($answer['authority'][0]['value'], '.');
            $address = collect($answer['extra'])->firstWhere('name', $server)['value'] ?? null;
            $this->assertNotNull($address, 'the referral carries the address of the name server');
            $box = $this->boxAt($address);
            $this->assertNotNull($box, "a box answers at $address");
        }
        $this->fail('The name did not resolve in 8 steps.');
    }

    public function test_a_name_resolves_from_the_root_box_down_to_a_household_box(): void
    {
        // Before any join the root box holds the whole tree: the name answers with the root box.
        $alone = $this->resolve('home.elm.earth.'.self::ROOT);
        $this->assertSame(['root'], $alone['path']);
        $this->assertSame('198.51.100.1', $alone['answer']['answers'][0]['value']);

        // The community box joins the root box. The household box joins the community box.
        $this->joins('town', 'root');
        $this->joins('home', 'town');

        // A child box is delegated from its parent: the parent zone names the child's name server and its address.
        $this->on('root', function () {
            $child = array_values(array_filter(app(ZoneData::class)->records(), fn ($r) => $r['group'] === 'child'));
            $this->assertSame([['name' => 'elm', 'type' => 'NS', 'value' => 'ns.elm', 'group' => 'child', 'about' => 'elm.earth'],
                ['name' => 'ns.elm', 'type' => 'A', 'value' => '198.51.100.2', 'group' => 'child', 'about' => 'elm.earth']], $child);
        });
        $referral = $this->ask('root', 'elm.earth.'.self::ROOT);
        $this->assertFalse($referral['authoritative'], 'the root box does not answer for the name of a child box');
        $this->assertSame([], $referral['answers']);
        $this->assertSame([['name' => 'elm.earth.'.self::ROOT, 'type' => 'NS', 'value' => 'ns.elm.earth.'.self::ROOT.'.']], $referral['authority']);
        $this->assertSame([['name' => 'ns.elm.earth.'.self::ROOT, 'type' => 'A', 'value' => '198.51.100.2']], $referral['extra']);

        // A community box serves its own zone: it is the holder of its names and says so.
        $own = $this->ask('town', 'elm.earth.'.self::ROOT);
        $this->assertTrue($own['authoritative']);
        $this->assertSame([['name' => 'elm.earth.'.self::ROOT, 'type' => 'A', 'value' => '198.51.100.2']], $own['answers']);
        $soa = $this->ask('town', 'elm.earth.'.self::ROOT, 'SOA');
        $this->assertStringStartsWith('ns.elm.earth.'.self::ROOT.'. hostmaster.elm.earth.'.self::ROOT.'. ', $soa['answers'][0]['value']);
        $ns = $this->ask('town', 'elm.earth.'.self::ROOT, 'NS');
        $this->assertSame('ns.elm.earth.'.self::ROOT.'.', $ns['answers'][0]['value']);
        $this->assertSame('198.51.100.2', $ns['extra'][0]['value']);
        // It answers for no other zone.
        $this->assertSame(5, $this->ask('town', 'oak.earth.'.self::ROOT)['rcode']);
        $this->assertSame(5, $this->ask('town', 'example.org')['rcode']);

        // The name of the household box resolves from the root down: root, community, household.
        $found = $this->resolve('home.elm.earth.'.self::ROOT);
        $this->assertSame(['root', 'town', 'home'], $found['path']);
        $this->assertTrue($found['answer']['authoritative']);
        $this->assertSame([['name' => 'home.elm.earth.'.self::ROOT, 'type' => 'A', 'value' => '198.51.100.3']], $found['answer']['answers']);
        // A name below the household box follows the same path and ends on the household box.
        $below = $this->resolve('kitchen.home.elm.earth.'.self::ROOT);
        $this->assertSame(['root', 'town', 'home'], $below['path']);
        $this->assertSame('198.51.100.3', $below['answer']['answers'][0]['value']);

        // The household box ends its link. Its name goes back to the community box at once.
        $this->on('home', function () {
            $link = (string) DB::table('peer_links')->where('status', 'active')->value('id');
            $this->actingAs($this->operators['home'])->postJson("/node/links/$link/end")->assertOk();
        });
        $after = $this->resolve('home.elm.earth.'.self::ROOT);
        $this->assertSame(['root', 'town'], $after['path']);
        $this->assertSame('198.51.100.2', $after['answer']['answers'][0]['value']);
    }

    public function test_the_whole_tree_of_one_box_resolves_on_that_box(): void
    {
        // The demo box holds the top of its tree and has no box below it. Every place of the
        // tree is a name below its own name, and each resolves on the box itself.
        $this->useBox('root');
        foreach (['earth', 'usa.earth', 'nc.usa.earth', 'mecklenburg.nc.usa.earth', 'rivers.mecklenburg.nc.usa.earth'] as $place) {
            $found = $this->resolve($place.'.'.self::ROOT);
            $this->assertSame(['root'], $found['path'], $place);
            $this->assertSame(0, $found['answer']['rcode'], $place);
            $this->assertTrue($found['answer']['authoritative'], $place);
            $this->assertSame([['name' => $place.'.'.self::ROOT, 'type' => 'A', 'value' => '198.51.100.1']], $found['answer']['answers'], $place);
        }
        // The same record is in the zone file, for an operator who runs another name server.
        $file = (string) app(ZoneData::class)->zoneFile();
        $this->assertStringContainsString("\n* IN A 198.51.100.1\n", $file);

        // The command answers one name on the screen.
        $this->artisan('node:zone-serve', ['--ask' => 'nc.usa.earth.'.self::ROOT])
            ->expectsOutput('Result: answer')->expectsOutput('Answer: nc.usa.earth.'.self::ROOT.' A 198.51.100.1')->assertExitCode(0);
        $this->artisan('node:zone-serve', ['--ask' => 'example.org'])->expectsOutput('Result: refused')->assertExitCode(1);

        // A type the name does not have gives no answer and no error. An unknown service name does not exist.
        $none = $this->ask('root', 'earth.'.self::ROOT, 'MX');
        $this->assertSame(0, $none['rcode']);
        $this->assertSame([], $none['answers']);
        $this->assertSame('SOA', $none['authority'][0]['type']);
    }

    public function test_the_name_server_answers_real_questions_over_udp_and_tcp(): void
    {
        $this->useBox('town');
        $udp = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND);
        $tcp = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
        if ($udp === false || $tcp === false) {
            $this->markTestSkipped('No local socket can be opened here.');
        }
        stream_set_blocking($tcp, false);
        $question = ZoneAnswers::question('elm.earth.'.self::ROOT, 'A', 4242);

        // One question over UDP and one over TCP wait on the sockets. The server reads both and answers both.
        $askUdp = stream_socket_client('udp://'.stream_socket_get_name($udp, false), $code, $message, 2);
        fwrite($askUdp, $question);
        $askTcp = stream_socket_client('tcp://'.stream_socket_get_name($tcp, false), $code, $message, 2);
        fwrite($askTcp, pack('n', strlen($question)).$question);

        $read = app(NodeZoneServeCommand::class)->serve($udp, $tcp, app(ZoneAnswers::class), 2, true);
        $this->assertSame(2, $read);

        stream_set_timeout($askUdp, 2);
        $overUdp = ZoneAnswers::open((string) fread($askUdp, 4096));
        $this->assertSame(4242, $overUdp['id']);
        $this->assertTrue($overUdp['authoritative']);
        $this->assertSame('198.51.100.2', $overUdp['answers'][0]['value']);

        stream_set_timeout($askTcp, 2);
        $length = unpack('n', (string) fread($askTcp, 2))[1];
        $overTcp = ZoneAnswers::open((string) fread($askTcp, $length));
        $this->assertSame($overUdp['answers'], $overTcp['answers']);

        // A packet that is no question gets no answer, and the server keeps running.
        fwrite($askUdp, 'x');
        fwrite($askUdp, ZoneAnswers::question('ns.elm.earth.'.self::ROOT, 'A', 7));
        $this->assertSame(2, app(NodeZoneServeCommand::class)->serve($udp, $tcp, app(ZoneAnswers::class), 2, true));
        $this->assertSame('198.51.100.2', ZoneAnswers::open((string) fread($askUdp, 4096))['answers'][0]['value']);

        foreach ([$askUdp, $askTcp, $udp, $tcp] as $s) {
            fclose($s);
        }
    }
}
