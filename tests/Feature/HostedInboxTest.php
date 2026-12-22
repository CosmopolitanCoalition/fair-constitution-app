<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Address\AddressBook;
use App\Services\NodeMail\Hosted\HostedInboxes;
use App\Services\NodeMail\Hosted\HostedInboxHost;
use App\Services\NodeMail\Hosted\HostedWire;
use App\Services\NodeMail\NodeMailDomains;
use App\Services\NodeMail\NodeMailInbox;
use App\Services\NodeMail\NodeMailOut;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0508: a place above offers to hold an inbox for the people below it.
 *
 * Four boxes stand in one test: a household, its county, its state and the mesh root. Each box is
 * its own sqlite database. A message between boxes runs the real receiving service of the other box
 * in the database of that box. The household is linked with the county only.
 */
class HostedInboxTest extends TestCase
{
    private const ROOT = 'mesh.example.org';

    private const PLACES = ['home' => 'arivers.mecklenburg.nc.usa.earth', 'county' => 'mecklenburg.nc.usa.earth', 'state' => 'nc.usa.earth', 'root' => self::ROOT];

    /** The links of the boxes, below => above. */
    private const LINKS = [['home', 'county'], ['county', 'state'], ['state', 'root']];

    private string $first;

    /** @var array<string, string> */
    private array $server = [];

    /** @var list<array{from: string, to: string, body: string}> what went over the wire */
    private array $wire = [];

    private array $down = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->first = (string) config('database.default');
        config(['cga.reach.mesh_roots' => [self::ROOT], 'mail.mailers.node' => ['transport' => 'array'], 'mail.default' => 'log',
            'messages.attachments.disk' => 'local', 'nodemail.hosted.collect_minutes' => 1]);
        Storage::fake('local');
        Cache::flush();
        foreach (array_keys(self::PLACES) as $box) {
            $this->server[$box] = (string) Str::uuid();
        }
        foreach (array_keys(self::PLACES) as $box) {
            config(['database.connections.box_'.$box => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
            $this->on($box, fn () => $this->build($box));
        }
        foreach (self::LINKS as [$below, $above]) {
            $this->on($below, fn () => $this->link($above, 'outgoing'));
            $this->on($above, fn () => $this->link($below, 'incoming'));
        }
        Http::fake(function ($request) {
            $to = (string) strtok((string) parse_url($request->url(), PHP_URL_HOST), '.');
            $from = substr((string) DB::getDefaultConnection(), 4);
            $this->wire[] = ['from' => $from, 'to' => $to, 'body' => (string) $request->body()];
            if (in_array($to, $this->down, true)) {
                return Http::response('', 503);
            }

            return $this->on($to, function () use ($from, $request) {
                $peer = FederationPeer::query()->where('server_id', $this->server[$from])->firstOrFail();
                [$status, $answer] = app(HostedInboxHost::class)->receive($peer, json_decode((string) $request->body(), true));

                return Http::response($answer, $status);
            });
        });
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->stand('home');
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection($this->first);
        parent::tearDown();
    }

    /** Runs a step in the database of one box and comes back. */
    private function on(string $box, callable $step): mixed
    {
        $was = (string) DB::getDefaultConnection();
        $this->stand($box);
        try {
            return $step();
        } finally {
            DB::setDefaultConnection($was);
        }
    }

    private function stand(string $box): void
    {
        DB::setDefaultConnection('box_'.$box);
    }

    private function build(string $box): void
    {
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->timestampTz('email_verified_at')->nullable();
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_12_140000_owned_credentials',
            '2026_12_12_230000_credential_types', '2026_12_12_180000_passkeys_and_reset_links', '2026_12_12_200000_create_user_sessions_table',
            '2026_12_13_120000_create_households', '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_18_150000_create_addresses_and_credential_assets',
            '2026_12_18_170000_create_node_zone_and_relays', '2026_12_19_110000_create_outside_channels_and_threads', '2027_01_06_110000_create_node_mail_tables',
            '2027_01_29_111000_create_hosted_inboxes'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // Each box signs its requests with its own key, as a real box does.
        $pair = sodium_crypto_sign_keypair();
        DB::table('instance_settings')->insert([
            'id' => (string) Str::uuid(), 'instance_name' => ucfirst($box).' box', 'federation_enabled' => true, 'tree_name' => self::PLACES[$box], 'server_id' => $this->server[$box],
            'public_key' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL),
            'private_key_encrypted' => \Illuminate\Support\Facades\Crypt::encryptString(sodium_bin2base64(sodium_crypto_sign_secretkey($pair), SODIUM_BASE64_VARIANT_ORIGINAL)),
            'setup_completed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function link(string $other, string $direction): void
    {
        DB::table('federation_peers')->insert(['id' => (string) Str::uuid(), 'server_id' => $this->server[$other], 'name' => $other, 'url' => 'https://'.$other.'.example.test',
            'public_key' => 'key-of-'.$other, 'status' => 'trust_established', 'relation' => 'sovereign',
            'metadata' => json_encode(['reach' => ['name' => self::PLACES[$other], 'read_at' => now()->toIso8601String()]]), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('peer_links')->insert(['id' => (string) Str::uuid(), 'wire_id' => (string) Str::uuid(), 'join_request_id' => (string) Str::uuid(), 'direction' => $direction,
            'kind' => 'community', 'target_label' => $other, 'requester_name' => 'Owner', 'peer_server_id' => $this->server[$other], 'peer_name' => $other,
            'scopes' => json_encode([]), 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function person(string $name, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => Str::slug($name).'@example.test', 'password' => 'x', 'is_operator' => $operator,
            'email_verified_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A person with an address at the place of the box they are on. */
    private function named(string $name): User
    {
        $user = $this->person($name);
        $this->assertNull(app(AddressBook::class)->claim($user, 'user', (string) $user->id, $name, null, (string) DB::table('instance_settings')->value('tree_name')));

        return $user;
    }

    private function offers(string $box, array $d = []): void
    {
        $this->on($box, fn () => $this->assertNull(app(HostedInboxHost::class)->save($this->person('Operator '.$box, true), $d + ['offered' => true])));
    }

    private function run1(): int
    {
        $this->travel(2)->minutes();

        return app(HostedInboxes::class)->run();
    }

    private static function mail(string $subject, string $text, string $id): string
    {
        return "From: Kim <kim@outside.example.net>\r\nTo: alex@example.org\r\nSubject: $subject\r\nMessage-ID: <$id@outside.example.net>\r\nContent-Type: text/plain\r\n\r\n$text\r\n";
    }

    private function key(User $user, string $box): string
    {
        return DB::table('addresses')->where('owner_id', $user->id)->value('id').'|'.self::PLACES[$box];
    }

    public function test_a_person_accepts_or_declines_the_offer_of_each_place_above_and_gets_the_mail_of_the_plus_chain(): void
    {
        $alex = $this->named('Alex');
        $hosted = app(HostedInboxes::class);
        $this->assertSame([], $hosted->view($alex), 'no offer, no inbox');
        $this->offers('county');
        $this->offers('state', ['keep_days' => 12]);
        $this->offers('root');

        // Each box reads the offers of the box above, so the offer of the root comes down to the household.
        foreach (['state', 'county', 'home'] as $box) {
            $this->assertSame(1, $this->on($box, fn () => app(HostedInboxes::class)->refresh()));
        }
        $page = $this->actingAs($alex)->getJson('/settings/mail/data')->assertOk()->json('hosted');
        $this->assertEqualsCanonicalizing(['alex+arivers@mecklenburg.nc.usa.earth', 'alex+arivers+mecklenburg@nc.usa.earth', 'alex+arivers+mecklenburg+nc+usa+earth@'.self::ROOT], array_column($page, 'address'));
        $this->assertSame(['offered'], array_values(array_unique(array_column($page, 'status'))));
        $state = collect($page)->firstWhere('place', 'nc.usa.earth');
        $this->assertSame([12, 'alex+arivers+mecklenburg@nc.usa.earth.'.self::ROOT], [$state['keep_days'], $state['mail']]);
        // Nothing is open before a yes.
        $this->assertSame('unknown', $this->on('state', fn () => app(NodeMailDomains::class)->recipient('alex+arivers+mecklenburg@nc.usa.earth')['state']));

        // Yes to the state and the root, no to the county.
        $this->postJson('/settings/mail/hosted', ['action' => 'accept', 'key' => $this->key($alex, 'state')])->assertOk();
        $this->postJson('/settings/mail/hosted', ['action' => 'accept', 'key' => $this->key($alex, 'root')])->assertOk();
        $after = collect($this->postJson('/settings/mail/hosted', ['action' => 'decline', 'key' => $this->key($alex, 'county')])->assertOk()->json('hosted'))->pluck('status', 'place');
        $this->assertSame(['accepted', 'accepted', 'declined'], [$after['nc.usa.earth'], $after[self::ROOT], $after['mecklenburg.nc.usa.earth']]);
        $this->assertSame(0, $this->on('county', fn () => DB::table('hosted_inboxes')->count()));

        // Mail from outside arrives at the state, with the address in any letter case. The state cannot read what waits.
        $this->wire = [];
        $raw = self::mail('Harvest', 'The apples are ready on Friday.', 'one');
        $this->on('state', function () use ($raw) {
            app(\App\Services\NodeMail\NodeMailSettings::class)->save((string) Str::uuid(), ['enabled' => true]);
            $this->assertSame('ok', app(NodeMailInbox::class)->check('kim@outside.example.net', 'Alex+ARivers+mecklenburg@nc.usa.earth.'.self::ROOT));
            $this->assertSame('kept', app(NodeMailInbox::class)->receive($raw, 'kim@outside.example.net', 'Alex+ARivers+mecklenburg@nc.usa.earth.'.self::ROOT)['state']);
            $this->assertSame(0, DB::table('mail_messages')->count());
            $bytes = Storage::disk('local')->get((string) DB::table('hosted_inbox_mail')->value('path'));
            foreach (['apples', 'Harvest', 'kim@'] as $word) {
                $this->assertStringNotContainsString($word, $bytes);
            }
        });

        // The box of the person collects it. The county passes sealed bytes on. The state removes its copy.
        $this->assertSame(1, $this->run1());
        $got = DB::table('mail_messages')->where('user_id', $alex->id)->first();
        $this->assertSame(['Harvest', 'kim@outside.example.net'], [$got->subject, $got->from_email]);
        $this->assertStringContainsString('The apples are ready on Friday.', $got->body);
        $this->on('state', function () {
            $this->assertSame([0, 0], [DB::table('hosted_inbox_mail')->count(), (int) DB::table('hosted_inboxes')->value('bytes')]);
            $this->assertSame([], Storage::disk('local')->allFiles('hosted-mail'));
        });
        $this->assertNotEmpty(array_filter($this->wire, fn ($w) => $w['from'] === 'county' && $w['to'] === 'state'));
        foreach ($this->wire as $w) {
            $this->assertStringNotContainsString(base64_encode('apples'), $w['body']);
        }
        $this->assertSame(0, $this->run1(), 'the same mail comes once');

        // The person ends the inbox of the state. Mail for it is refused there and goes to nobody else.
        $this->postJson('/settings/mail/hosted', ['action' => 'end', 'key' => $this->key($alex, 'state')])->assertOk();
        $this->on('state', function () {
            $this->named('Alex'); // Another Alex, who lives at the state itself.
            $this->assertSame('unknown', app(NodeMailDomains::class)->recipient('alex+arivers+mecklenburg@nc.usa.earth')['state']);
        });
        $this->assertSame(1, DB::table('user_secrets')->where('provider', HostedInboxes::PROVIDER)->count(), 'only the key of the root inbox is left');
        // The offer still stands, so the person can say yes again.
        $this->postJson('/settings/mail/hosted', ['action' => 'accept', 'key' => $this->key($alex, 'state')])->assertOk();
        $this->assertSame('active', $this->on('state', fn () => DB::table('hosted_inboxes')->value('status')));
    }

    public function test_a_host_that_does_not_answer_gets_the_yes_later_and_a_withdrawn_offer_is_gone(): void
    {
        $alex = $this->named('Alex');
        $this->offers('county');
        app(HostedInboxes::class)->refresh();
        $this->down = ['county'];
        $this->assertNull(app(HostedInboxes::class)->accept($alex, $this->key($alex, 'county')));
        $this->assertSame('waiting', app(HostedInboxes::class)->view($alex)[0]['status']);
        $this->down = [];
        $this->run1();
        $this->assertSame('accepted', app(HostedInboxes::class)->view($alex)[0]['status']);

        // The host ends the inbox while mail waits: the mail still comes, then the inbox is over on both sides.
        $this->on('county', function () {
            $inbox = DB::table('hosted_inboxes')->first();
            $this->assertTrue(app(HostedInboxHost::class)->keep((string) $inbox->id, self::mail('Last', 'Last words.', 'last'), 'kim@outside.example.net', 'alex+arivers@mecklenburg.nc.usa.earth'));
            $operator = User::query()->where('is_operator', true)->firstOrFail();
            $this->assertNull(app(HostedInboxHost::class)->close($operator, (string) $inbox->id));
            $this->assertNull(app(HostedInboxHost::class)->save($operator, ['offered' => false]));
            $this->assertSame('unknown', app(NodeMailDomains::class)->recipient('alex+arivers@mecklenburg.nc.usa.earth')['state']);
        });
        $this->assertSame(1, $this->run1());
        $this->run1();
        $this->assertSame('ended', DB::table('hosted_inbox_choices')->value('status'));
        $this->assertSame('ended', $this->on('county', fn () => DB::table('hosted_inboxes')->value('status')));
        app(HostedInboxes::class)->refresh();
        $this->assertSame([], app(HostedInboxes::class)->view($alex));

        // The person gives the name back: an open inbox ends, so the next holder of the name starts empty.
        $this->on('county', fn () => app(HostedInboxHost::class)->save(User::query()->where('is_operator', true)->firstOrFail(), ['offered' => true]));
        app(HostedInboxes::class)->refresh();
        $this->assertNull(app(HostedInboxes::class)->accept($alex, $this->key($alex, 'county')));
        $this->assertSame('active', $this->on('county', fn () => DB::table('hosted_inboxes')->value('status')));
        DB::table('addresses')->where('owner_id', $alex->id)->delete();
        $this->run1();
        $this->assertSame('ended', $this->on('county', fn () => DB::table('hosted_inboxes')->value('status')));

        // After the end a person of the county may take the same text as a sub-profile. That person gets its mail.
        $this->on('county', function () {
            $local = $this->named('Alex');
            $to = 'alex+arivers@mecklenburg.nc.usa.earth';
            $this->assertSame('unknown', app(NodeMailDomains::class)->recipient($to)['state']);
            $this->assertNull(app(AddressBook::class)->claim($local, 'user', (string) $local->id, 'Alex', 'arivers', 'mecklenburg.nc.usa.earth'));
            $found = app(NodeMailDomains::class)->recipient($to);
            $this->assertSame(['ok', [(string) $local->id]], [$found['state'], $found['users']]);
        });
    }

    public function test_the_host_refuses_what_a_box_may_not_ask_and_holds_its_limits(): void
    {
        $alex = $this->named('Alex');
        $this->offers('county', ['quota_mb' => 1, 'keep_days' => 5, 'people_max' => 1]);
        app(HostedInboxes::class)->refresh();
        $this->assertNull(app(HostedInboxes::class)->accept($alex, $this->key($alex, 'county')));
        $row = DB::table('hosted_inbox_choices')->first();
        $secret = (string) \App\Support\CredentialVault::open(DB::table('user_secrets')->where('id', $row->secret_id)->first());
        $wire = app(HostedWire::class);
        $said = function (array $more, ?string $key = null) use ($row, $secret, $wire): array {
            $text = (string) json_encode($more + ['type' => 'collect', 'place' => $row->place, 'inbox' => $row->wire_id, 'at' => now()->timestamp]);

            return (array) $wire->tell($this->server['county'], ['type' => $more['type'] ?? 'collect', 'place' => $row->place, 'text' => $text, 'signature' => HostedWire::sign($text, $key ?? $secret)]);
        };
        $this->assertSame('ok', $said([])[1]['state']);
        $other = HostedWire::newKey();
        // Another key, an old request, a name of another place, and an address that is in use.
        $this->assertSame('refused', $said([], $other['secret'])[1]['state']);
        $this->assertSame('refused', $said(['type' => 'end'], $other['secret'])[1]['state']);
        $this->assertSame('clock', $said(['at' => now()->subHours(2)->timestamp])[1]['state']);
        $accept = fn (string $local, string $home) => $said(['type' => 'accept', 'inbox' => (string) Str::uuid(), 'local' => $local, 'home' => $home, 'key' => $other['public']], $other['secret'])[1]['state'];
        $this->assertSame('outside', $accept('alex', 'other.mecklenburg.nc.usa.earth'));
        $this->assertSame('taken', $accept('alex', self::PLACES['home']));
        $this->assertSame('full', $accept('ben', self::PLACES['home']));
        $this->assertSame('invalid', $accept('ben', 'elsewhere.earth'));
        // The county asks for nothing below itself, and a box with no link is refused.
        $this->on('state', fn () => $this->assertSame('outside', $wire->tell($this->server['county'], ['type' => 'offers'])[1]['state']));
        $this->on('county', function () {
            DB::table('peer_links')->where('peer_server_id', $this->server['home'])->update(['status' => 'ended']);
            $peer = FederationPeer::query()->where('server_id', $this->server['home'])->firstOrFail();
            $this->assertSame(403, app(HostedInboxHost::class)->receive($peer, ['type' => 'offers'])[0]);
            DB::table('peer_links')->where('peer_server_id', $this->server['home'])->update(['status' => 'active']);

            // The room of one inbox holds. The sender is asked to try later. Old mail is removed after the days of the offer.
            $id = (string) DB::table('hosted_inboxes')->value('id');
            $to = 'alex+arivers@mecklenburg.nc.usa.earth';
            $found = app(NodeMailDomains::class)->recipient($to);
            $big = self::mail('Big', str_repeat('0123456789', 70000), 'big');
            $this->assertSame('kept', app(NodeMailInbox::class)->takeHosted($big, 'kim@outside.example.net', $to, $found));
            $this->assertSame('slow_down', app(NodeMailInbox::class)->takeHosted($big, 'kim@outside.example.net', $to, $found));
            $this->assertSame(1, DB::table('hosted_inbox_mail')->where('hosted_inbox_id', $id)->count());
            $this->assertSame(0, app(HostedInboxHost::class)->sweep());
            $this->travel(6)->days();
            $this->assertSame(1, app(HostedInboxHost::class)->sweep());
            $this->assertSame(0, (int) DB::table('hosted_inboxes')->value('bytes'));

            // A person of the county cannot take the same text as a sub-profile.
            $local = $this->named('Alex');
            $this->assertNotNull(app(AddressBook::class)->claim($local, 'user', (string) $local->id, 'Alex', 'arivers', 'mecklenburg.nc.usa.earth'));
            // Only the operator changes the offer.
            $this->actingAs($local)->postJson('/settings/mail/host', ['offered' => false])->assertForbidden();
            $view = $this->actingAs(User::query()->where('is_operator', true)->firstOrFail())->getJson('/settings/mail/data')->assertOk()->json('host');
            $this->assertSame([true, 1, 'alex+arivers@mecklenburg.nc.usa.earth'], [$view['offered'], $view['count'], $view['inboxes'][0]['address']]);
        });
        // The route takes signed requests of known boxes only.
        $this->postJson('/api/federation/hosted-inbox', ['type' => 'offers'])->assertUnauthorized();
    }

    public function test_the_box_offers_to_a_household_on_itself_and_linked_boxes_hand_mail_over_without_a_mail_server(): void
    {
        $alex = $this->named('Alex');
        $this->offers('county');
        app(HostedInboxes::class)->refresh();
        app(HostedInboxes::class)->accept($alex, $this->key($alex, 'county'));

        // A person of the county writes to the hosted address. It is sealed there and collected here.
        $this->on('county', function () {
            $dana = $this->named('Dana');
            $draft = $this->draft($dana, 'alex+arivers@mecklenburg.nc.usa.earth', 'Road works');
            $this->assertSame('sent', app(NodeMailOut::class)->sendDraft($draft));
            $this->assertSame(1, DB::table('hosted_inbox_mail')->count());

            // Sam lives in a household on the county box itself, so the county is above Sam too. The mail stays on this box.
            $sam = $this->person('Sam');
            DB::table('addresses')->insert(['id' => (string) Str::uuid(), 'owner_type' => 'user', 'owner_id' => $sam->id, 'name' => 'Sam', 'local' => 'sam', 'sub' => '', 'box_slug' => 'oaks',
                'chain' => self::PLACES['county'], 'zone' => 'oaks.'.self::PLACES['county'], 'zone_kind' => 'tree', 'created_by' => $sam->id, 'created_at' => now(), 'updated_at' => now()]);
            $offer = app(HostedInboxes::class)->view($sam)[0];
            $this->assertSame([true, 'sam+oaks@mecklenburg.nc.usa.earth'], [$offer['here'], $offer['address']]);
            $this->assertNull(app(HostedInboxes::class)->accept($sam, $offer['key']));
            $this->assertSame('sent', app(NodeMailOut::class)->sendDraft($this->draft($dana, 'sam+oaks@mecklenburg.nc.usa.earth', 'Hello Sam')));
            $this->assertSame('Hello Sam', DB::table('mail_messages')->where('user_id', $sam->id)->value('subject'));
            $this->assertNull(app(HostedInboxes::class)->end($sam, $offer['key']));
            $this->assertSame('unknown', app(NodeMailDomains::class)->recipient('sam+oaks@mecklenburg.nc.usa.earth')['state']);
        });
        $this->assertSame(1, $this->run1());
        $this->assertSame('Road works', DB::table('mail_messages')->where('user_id', $alex->id)->value('subject'));

        // The box of the household hands mail to the county for an inbox there. A sender of another place is refused.
        $wire = app(HostedWire::class);
        $mail = fn (string $from, string $to) => $wire->tell($this->server['county'], ['type' => 'mail', 'from' => $from, 'to' => $to, 'raw' => base64_encode(self::mail('Reply', 'Yes.', (string) Str::uuid()))])[1]['state'];
        $this->assertSame('kept', $mail('alex@arivers.mecklenburg.nc.usa.earth', 'alex+arivers@mecklenburg.nc.usa.earth'));
        $this->assertSame('unknown', $mail('alex@arivers.mecklenburg.nc.usa.earth', 'dana@mecklenburg.nc.usa.earth'));
        $this->assertSame('outside', $mail('dana@nc.usa.earth', 'alex+arivers@mecklenburg.nc.usa.earth'));

        $this->artisan('node:hosted-mail', ['--look' => true])->expectsOutputToContain('Boxes above that answered: 1.')->assertSuccessful();
    }

    private function draft(User $from, string $to, string $subject): object
    {
        $id = (string) Str::uuid();
        DB::table('mail_drafts')->insert(['id' => $id, 'user_id' => $from->id, 'account' => NodeMailInbox::ACCOUNT, 'to_addresses' => json_encode([$to]), 'subject' => $subject,
            'body' => 'Text of '.$subject, 'status' => 'approved', 'approved_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('mail_drafts')->where('id', $id)->first();
    }
}
