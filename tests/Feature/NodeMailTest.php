<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Jobs\SendPasswordLink;
use App\Models\User;
use App\Services\Address\AddressBook;
use App\Services\Messages\MessageTransport;
use App\Services\Node\ZoneData;
use App\Services\NodeMail\Dns\MailDnsLookup;
use App\Services\NodeMail\MailRecords;
use App\Services\NodeMail\MailRoute;
use App\Services\NodeMail\NodeMailConfig;
use App\Services\NodeMail\NodeMailOut;
use App\Services\NodeMail\NodeMailSettings;
use App\Services\NodeMail\PasswordResetByMail;
use App\Services\Outside\OutsideThreads;
use App\Support\CredentialVault;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane node-mail (W-0501, W-0683): mail on the node domain, and password reset and address
 * confirmation by mail.
 *
 * Runs on the sqlite fixture connection. The node's mail line is the array transport, so nothing
 * leaves the machine. The public DNS lookup is a fake. Every outside request is faked.
 */
class NodeMailTest extends TestCase
{
    private const TREE = 'meck.nc.usa.earth';

    private const ROOT = 'worldofstatecraft.org';

    private const ORIGIN = 'meck.nc.usa.earth.worldofstatecraft.org';

    private const SECRET = 'test-inbound-secret-for-the-mail-container';

    private string $serverId;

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
            '2026_12_12_140000_owned_credentials', '2026_12_12_230000_credential_types', '2026_12_12_180000_passkeys_and_reset_links',
            '2026_12_12_200000_create_user_sessions_table', '2026_12_13_120000_create_households',
            '2026_12_18_150000_create_addresses_and_credential_assets', '2026_12_18_170000_create_node_zone_and_relays',
            '2026_12_19_110000_create_outside_channels_and_threads', '2027_01_06_110000_create_node_mail_tables'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->serverId = (string) Str::uuid();
        DB::table('instance_settings')->insert([
            'id' => (string) Str::uuid(), 'instance_name' => 'Test node', 'federation_enabled' => true, 'tree_name' => self::TREE,
            // An identity is present, so the node id is read and nothing is minted.
            'server_id' => $this->serverId, 'public_key' => 'test-public', 'private_key_encrypted' => 'test-private',
            'setup_completed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        config([
            'cga.federation_self_url' => 'https://meck.example.test', 'cga.reach.mesh_roots' => [self::ROOT],
            // The node's mail server is the array transport here. The default mailer only writes a log.
            'mail.mailers.node' => ['transport' => 'array'], 'mail.default' => 'log', 'nodemail.mailer' => 'node',
            'nodemail.inbound_secret' => self::SECRET, 'messages.attachments.disk' => 'local',
        ]);
        Storage::fake('local');
        Cache::flush();
        Http::fake(['*' => Http::response([], 404)]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email, bool $operator = false, bool $confirmed = true): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert([
            'id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('old-password-1'),
            'is_operator' => $operator, 'email_verified_at' => $confirmed ? now() : null, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return User::query()->findOrFail($id);
    }

    /** An address of the address model in the tree zone of this box. */
    private function address(string $ownerType, string $ownerId, string $local): void
    {
        DB::table('addresses')->insert([
            'id' => (string) Str::uuid(), 'owner_type' => $ownerType, 'owner_id' => $ownerId, 'name' => $local, 'local' => $local, 'sub' => '',
            'chain' => self::TREE, 'zone' => self::TREE, 'zone_kind' => 'tree', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** The mail server is on, and the zone has an address and the mail service. */
    private function serverOn(User $operator, array $limits = []): void
    {
        app(NodeMailSettings::class)->save((string) $operator->id, ['enabled' => true] + $limits);
        app(ZoneData::class)->save((string) $operator->id, ['ipv4' => '198.51.100.7', 'services' => ['mail']]);
    }

    /** @return list<string> the messages the node's mail line took, as text */
    private function sentMail(): array
    {
        return Mail::mailer('node')->getSymfonyTransport()->messages()->map(fn ($m) => quoted_printable_decode($m->toString()))->values()->all();
    }

    private function deliver(string $raw, string $from, string $to, string $secret = self::SECRET)
    {
        return $this->call('POST', '/internal/mail/inbound', [], [], [], [
            'HTTP_X_NODE_MAIL_SECRET' => $secret, 'HTTP_X_MAIL_FROM' => $from, 'HTTP_X_MAIL_TO' => $to, 'CONTENT_TYPE' => 'message/rfc822',
        ], $raw);
    }

    private function ask(string $from, string $to): string
    {
        return (string) $this->call('POST', '/internal/mail/check', [], [], [], [
            'HTTP_X_NODE_MAIL_SECRET' => self::SECRET, 'HTTP_X_MAIL_FROM' => $from, 'HTTP_X_MAIL_TO' => $to,
        ])->assertOk()->getContent();
    }

    private function message(string $to, string $subject = 'Hello there', string $extra = ''): string
    {
        return "From: Sam Sender <sam@outside.example>\r\nTo: {$to}\r\nSubject: {$subject}\r\nMessage-ID: <".Str::random(12)."@outside.example>\r\n"
            ."MIME-Version: 1.0\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nHi, this is a plain message.\r\n".$extra;
    }

    public function test_inbound_mail_for_a_person_lands_in_the_inbox_with_its_thread_and_its_files(): void
    {
        $ann = $this->person('ann@example.test', true);
        $this->address('user', (string) $ann->id, 'ann');
        $this->serverOn($ann, ['max_attachment_kb' => 16]);
        $to = 'ann@'.self::ORIGIN;

        $this->assertSame('action=DUNNO', $this->ask('sam@outside.example', $to));
        $big = base64_encode(str_repeat('x', 20 * 1024));
        $raw = "From: Sam Sender <sam@outside.example>\r\nTo: {$to}\r\nSubject: The notes\r\nMessage-ID: <m1@outside.example>\r\nMIME-Version: 1.0\r\n"
            ."Content-Type: multipart/mixed; boundary=\"b1\"\r\n\r\nThis is a message in parts.\r\n"
            ."--b1\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nHi Ann, the notes are attached.\r\n"
            ."--b1\r\nContent-Type: text/plain; name=\"notes.txt\"\r\nContent-Disposition: attachment; filename=\"notes.txt\"\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            .base64_encode('small notes')."\r\n"
            ."--b1\r\nContent-Type: application/octet-stream; name=\"big.bin\"\r\nContent-Disposition: attachment; filename=\"big.bin\"\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            .chunk_split($big, 76, "\r\n")
            ."--b1--\r\n";
        $this->deliver($raw, 'sam@outside.example', $to)->assertOk()->assertJsonPath('state', 'kept');

        $mail = DB::table('mail_messages')->where('user_id', $ann->id)->first();
        $this->assertNotNull($mail);
        $this->assertSame('node', $mail->account);
        $this->assertSame('The notes', $mail->subject);
        $this->assertSame('sam@outside.example', $mail->from_email);
        $this->assertStringContainsString('Hi Ann, the notes are attached.', $mail->body);
        $this->assertStringContainsString('big.bin', $mail->body, 'A file over the bound is named, not kept.');

        // The thread with the sender holds the message.
        $thread = DB::table('outside_threads')->where('user_id', $ann->id)->where('channel_kind', 'email')->where('address', 'sam@outside.example')->first();
        $this->assertNotNull($thread);
        $this->assertSame(1, DB::table('outside_messages')->where('thread_id', $thread->id)->where('direction', 'in')->where('external_id', $mail->id)->count());

        // The small file is kept in the file store, the large one is not.
        $files = DB::table('node_mail_attachments')->where('mail_message_id', $mail->id)->get();
        $this->assertCount(1, $files);
        $this->assertSame('notes.txt', $files[0]->name);
        Storage::disk('local')->assertExists($files[0]->path);
        $this->assertSame('small notes', Storage::disk('local')->get($files[0]->path));
        // The message names the link of the kept file. Only the person who received it opens it.
        $this->assertStringContainsString('/settings/mail/files/'.$files[0]->id, $mail->body);
        $this->actingAs($ann)->get('/settings/mail/files/'.$files[0]->id)->assertOk();
        $other = $this->person('other@example.test');
        $this->actingAs($other)->get('/settings/mail/files/'.$files[0]->id)->assertNotFound();

        // The same message again is stored once.
        $this->deliver($raw, 'sam@outside.example', $to)->assertOk();
        $this->assertSame(1, DB::table('mail_messages')->where('user_id', $ann->id)->count());
    }

    public function test_mail_to_a_household_address_reaches_its_adults(): void
    {
        $ann = $this->person('ann@example.test', true);
        $bo = $this->person('bo@example.test');
        $this->serverOn($ann);
        $home = (string) Str::uuid();
        DB::table('households')->insert(['id' => $home, 'name' => 'Rivers', 'created_by' => $ann->id, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[$ann, 'head'], [$bo, 'adult']] as [$who, $role]) {
            DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $home, 'user_id' => $who->id, 'role' => $role, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->address('household', $home, 'rivers');

        $to = 'rivers@'.self::ORIGIN;
        $this->deliver($this->message($to), 'sam@outside.example', $to)->assertOk()->assertJsonPath('kept', 2);
        $this->assertSame(1, DB::table('mail_messages')->where('user_id', $ann->id)->count());
        $this->assertSame(1, DB::table('mail_messages')->where('user_id', $bo->id)->count());
    }

    public function test_an_unknown_recipient_a_relay_attempt_and_a_wrong_secret_are_refused(): void
    {
        $ann = $this->person('ann@example.test', true);
        $this->address('user', (string) $ann->id, 'ann');
        $this->serverOn($ann, ['inbound_per_sender_hour' => 1]);

        $nobody = 'nobody@'.self::ORIGIN;
        $this->assertStringStartsWith('action=REJECT 5.1.1', $this->ask('sam@outside.example', $nobody));
        $this->deliver($this->message($nobody), 'sam@outside.example', $nobody)->assertStatus(422)->assertJsonPath('state', 'unknown');

        $elsewhere = 'someone@mail.elsewhere.example';
        $this->assertStringStartsWith('action=REJECT 5.7.1', $this->ask('sam@outside.example', $elsewhere));
        $this->deliver($this->message($elsewhere), 'sam@outside.example', $elsewhere)->assertStatus(409)->assertJsonPath('state', 'relay');

        $to = 'ann@'.self::ORIGIN;
        $this->deliver($this->message($to), 'sam@outside.example', $to, 'a-wrong-secret')->assertStatus(403);
        $this->assertSame(0, DB::table('mail_messages')->count());

        // One sender over its limit for the hour is asked to try later.
        $this->deliver($this->message($to), 'sam@outside.example', $to)->assertOk();
        $this->assertStringStartsWith('action=DEFER_IF_PERMIT', $this->ask('sam@outside.example', $to));
        $this->deliver($this->message($to), 'sam@outside.example', $to)->assertStatus(429);
        $this->assertSame(1, DB::table('mail_messages')->count());
    }

    public function test_an_oversized_message_is_refused(): void
    {
        $ann = $this->person('ann@example.test', true);
        $this->address('user', (string) $ann->id, 'ann');
        $this->serverOn($ann, ['max_message_kb' => 64]);
        $to = 'ann@'.self::ORIGIN;

        $this->deliver($this->message($to, 'Large', str_repeat("A line of text that fills the message.\r\n", 2000)), 'sam@outside.example', $to)
            ->assertStatus(413)->assertJsonPath('state', 'too_big');
        $this->assertSame(0, DB::table('mail_messages')->count());
        // The policy check still lets a small message through.
        $this->assertSame('action=DUNNO', $this->ask('sam@outside.example', $to));
    }

    public function test_outbound_mail_waits_for_approval_and_is_dkim_signed_and_local_mail_stays_here(): void
    {
        $ann = $this->person('ann@example.test', true);
        $bo = $this->person('bo@example.test');
        $this->address('user', (string) $ann->id, 'ann');
        $this->address('user', (string) $bo->id, 'bo');
        $this->serverOn($ann);
        // The operator makes the signing key of the zone. It is an owned asset of the community of this node.
        $this->actingAs($ann)->postJson('/settings/mail/keys', ['domain' => self::ORIGIN])->assertOk();
        $key = DB::table('credential_assets')->where('asset_type', 'dkim')->where('domain', self::ORIGIN)->first();
        $this->assertNotNull($key);
        $secret = DB::table('user_secrets')->where('id', $key->credential_id)->first();
        $this->assertSame('community', $secret->owner_type);
        $this->assertStringNotContainsString('PRIVATE KEY', (string) $secret->ciphertext, 'The private key is sealed.');
        $this->assertStringNotContainsString('PRIVATE KEY', json_encode($this->actingAs($ann)->getJson('/settings/mail/data')->json()));
        // Somebody else cannot make it.
        $this->actingAs($bo)->postJson('/settings/mail/keys', ['domain' => self::ORIGIN])->assertStatus(422);

        // Sam writes to Ann. Ann replies on the thread. The reply waits for her yes.
        $to = 'ann@'.self::ORIGIN;
        $this->deliver($this->message($to, 'A question'), 'sam@outside.example', $to)->assertOk();
        $thread = DB::table('outside_threads')->where('user_id', $ann->id)->first();
        $reply = app(OutsideThreads::class)->reply((string) $ann->id, (string) $thread->id, 'Here is my answer.');
        $this->assertIsObject($reply);
        $draft = DB::table('mail_drafts')->where('id', $reply->mail_draft_id)->first();
        $this->assertSame('pending', $draft->status);
        $this->assertSame('node', $draft->account);

        $this->assertSame(0, app(NodeMailOut::class)->sweep());
        $this->assertSame([], $this->sentMail(), 'Nothing leaves before the owner says yes.');

        // Only the owner approves, in a signed-in session.
        $this->actingAs($bo)->postJson("/connections/drafts/{$draft->id}/approve")->assertStatus(409);
        $this->actingAs($ann)->postJson("/connections/drafts/{$draft->id}/approve")->assertNoContent();
        $this->assertSame(1, app(NodeMailOut::class)->sweep());

        $sent = $this->sentMail();
        $this->assertCount(1, $sent);
        $this->assertStringContainsString('DKIM-Signature:', $sent[0]);
        $this->assertStringContainsString('d='.self::ORIGIN, $sent[0]);
        $this->assertStringContainsString('s=cga1', $sent[0]);
        $this->assertStringContainsString('From: ann@'.self::ORIGIN, $sent[0]);
        $this->assertStringContainsString('sam@outside.example', $sent[0]);
        $this->assertSame('sent', DB::table('mail_drafts')->where('id', $draft->id)->value('status'));
        $this->assertSame(1, DB::table('credential_uses')->where('credential_id', $key->credential_id)->where('use', 'sign')->count());

        // Mail from Ann to Bo, who is on this node, stays here: it reaches Bo's inbox and no mail server.
        $local = (string) Str::uuid();
        DB::table('mail_drafts')->insert([
            'id' => $local, 'user_id' => $ann->id, 'account' => 'node', 'to_addresses' => json_encode(['bo@'.self::ORIGIN]),
            'subject' => 'Dinner', 'body' => 'At seven.', 'status' => 'approved', 'approved_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertSame(1, app(NodeMailOut::class)->sweep());
        $this->assertCount(1, $this->sentMail());
        $this->assertSame('Dinner', DB::table('mail_messages')->where('user_id', $bo->id)->value('subject'));
    }

    public function test_the_same_address_text_goes_by_the_mesh_to_a_linked_node_and_by_mail_otherwise(): void
    {
        $ann = $this->person('ann@example.test', true);
        $bo = $this->person('bo@example.test');
        $this->address('user', (string) $bo->id, 'bo');
        $other = (string) Str::uuid();
        $address = 'cy@rivers.other.earth.'.self::ROOT;
        $this->mock(AddressBook::class, function ($m) use ($other) {
            $m->shouldReceive('resolve')->andReturn([
                'address' => ['form' => 'mailbox'], 'kind' => 'tree', 'text' => [], 'owner' => null,
                'boxes' => [['server_id' => $other, 'tier' => 'tree']], 'stopped' => null,
            ]);
        });
        $linked = new class($other) implements MessageTransport
        {
            public ?string $server = null;

            public function __construct(private readonly string $id) {}

            public function route(User $from, array $serverIds): ?array
            {
                return $this->server !== null && in_array($this->server, $serverIds, true) ? ['link_id' => 'l1', 'server_id' => $this->server] : null;
            }

            public function accepts(User $to, string $serverId): bool
            {
                return false;
            }

            public function deliver(array $route, array $envelope): bool
            {
                return false;
            }
        };
        $this->app->instance(MessageTransport::class, $linked);

        $this->assertSame('here', app(MailRoute::class)->route($ann, 'bo@'.self::ORIGIN)['way']);
        $this->assertSame('mail', app(MailRoute::class)->route($ann, $address)['way'], 'With no link the address goes by mail.');
        $linked->server = $other;
        $this->assertSame(['way' => 'mesh', 'address' => $address, 'server_id' => $other], app(MailRoute::class)->route($ann, $address));
        $this->assertSame('none', app(MailRoute::class)->route($ann, 'nobody@'.self::ORIGIN)['way'], 'An unknown name on this node is never sent out.');
    }

    public function test_the_zone_holds_the_four_mail_records_and_public_dns_is_read_only_on_check(): void
    {
        $ann = $this->person('ann@example.test', true);
        $this->serverOn($ann);
        $this->actingAs($ann)->postJson('/settings/mail/keys', ['domain' => self::ORIGIN])->assertOk();

        $records = app(ZoneData::class)->records();
        $has = fn (string $name, string $type, string $start) => collect($records)->contains(fn ($r) => $r['name'] === $name && $r['type'] === $type && str_starts_with($r['value'], $start));
        $this->assertTrue($has('@', 'MX', '10 mail'));
        $this->assertTrue($has('@', 'TXT', '"v=spf1'));
        $this->assertTrue($has('_dmarc', 'TXT', '"v=DMARC1'));
        $this->assertTrue($has('cga1._domainkey', 'TXT', '"v=DKIM1; k=rsa; p='));
        $this->assertStringContainsString('cga1._domainkey IN TXT "v=DKIM1', (string) app(ZoneData::class)->zoneFile());

        $wanted = app(MailRecords::class)->records(self::ORIGIN);
        $this->assertSame(['mx', 'a', 'spf', 'dkim', 'dmarc'], array_column($wanted, 'about'));
        $fake = new class($wanted) implements MailDnsLookup
        {
            public int $calls = 0;

            public function __construct(private readonly array $wanted) {}

            public function records(string $host, string $type): ?array
            {
                $this->calls++;
                $out = [];
                foreach ($this->wanted as $r) {
                    if ($r['host'] === $host && $r['type'] === $type) {
                        $out[] = $r['type'] === 'MX' ? '10 '.substr($r['value'], 3) : $r['value'];
                    }
                }

                return $out;
            }
        };
        $this->app->instance(MailDnsLookup::class, $fake);

        $view = $this->actingAs($ann)->getJson('/settings/mail/data')->assertOk()->json();
        $this->assertSame(0, $fake->calls, 'Reading the page asks no DNS server.');
        $this->assertSame(self::ORIGIN, $view['domains'][0]['domain']);
        $this->assertTrue($view['domains'][0]['has_key']);

        $checked = $this->actingAs($ann)->postJson('/settings/mail/check', ['domain' => self::ORIGIN])->assertOk()->json('records');
        $this->assertSame(4, $fake->calls);
        foreach ($checked as $r) {
            $this->assertSame($r['about'] === 'a' ? null : true, $r['found'], $r['about']);
        }
        // A domain the person does not act for is not checked.
        $bo = $this->person('bo@example.test');
        $this->actingAs($bo)->postJson('/settings/mail/check', ['domain' => self::ORIGIN])->assertStatus(403);
    }

    public function test_the_reset_link_works_once_ends_by_time_ends_sessions_and_gives_no_hint(): void
    {
        $ann = $this->person('ann@example.test', true);
        $this->person('bo@example.test', false, false);
        $this->serverOn($ann);
        DB::table('user_sessions')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'session_hash' => hash('sha256', 'a-session'), 'created_at' => now(), 'last_seen_at' => now()]);

        $answers = [];
        foreach (['ann@example.test', 'nobody@example.test', 'bo@example.test'] as $email) {
            $answers[] = $this->postJson('/forgot', ['email' => $email])->assertOk()->json('message');
        }
        $this->assertSame([PasswordResetByMail::ANSWER, PasswordResetByMail::ANSWER, PasswordResetByMail::ANSWER], $answers);
        $sent = $this->sentMail();
        $this->assertCount(1, $sent, 'Only the confirmed address of an account gets a link.');
        $this->assertStringContainsString('To: ann@example.test', $sent[0]);
        $this->assertSame(1, preg_match('#/reset/([A-Za-z0-9]{48})#', $sent[0], $m));
        $token = $m[1];

        $this->post("/reset/{$token}", ['password' => 'new-password-22', 'password_confirmation' => 'new-password-22'])->assertRedirect('/login');
        $this->assertTrue(Hash::check('new-password-22', (string) DB::table('users')->where('id', $ann->id)->value('password')));
        $this->assertNotNull(DB::table('user_sessions')->where('user_id', $ann->id)->value('revoked_at'), 'Every session of the person ends.');
        $this->assertNotNull(DB::table('account_reset_links')->where('token_hash', hash('sha256', $token))->value('used_at'), 'The use is recorded.');

        // The link works once.
        $this->post("/reset/{$token}", ['password' => 'other-password-33', 'password_confirmation' => 'other-password-33'])->assertRedirect('/login');
        $this->assertTrue(Hash::check('new-password-22', (string) DB::table('users')->where('id', $ann->id)->value('password')));

        // A second link ends at its time.
        $this->postJson('/forgot', ['email' => 'ann@example.test'])->assertOk();
        $this->assertSame(1, preg_match('#/reset/([A-Za-z0-9]{48})#', $this->sentMail()[1], $m2));
        $this->travel(61)->minutes();
        $this->post("/reset/{$m2[1]}", ['password' => 'late-password-44', 'password_confirmation' => 'late-password-44'])->assertRedirect('/login');
        $this->assertTrue(Hash::check('new-password-22', (string) DB::table('users')->where('id', $ann->id)->value('password')));
    }

    public function test_reset_requests_are_limited_per_address_and_need_a_mail_line(): void
    {
        $ann = $this->person('ann@example.test', true);
        $this->serverOn($ann, ['reset_per_address_hour' => 2]);
        foreach (range(1, 4) as $i) {
            $this->postJson('/forgot', ['email' => 'ann@example.test'])->assertOk()->assertJsonPath('message', PasswordResetByMail::ANSWER);
        }
        $this->assertCount(2, $this->sentMail());

        // With the mail server off and no other mail line, no link is made and the answer is the same.
        app(NodeMailSettings::class)->save((string) $ann->id, ['enabled' => false]);
        $this->travel(2)->hours();
        $this->assertFalse(app(PasswordResetByMail::class)->available());
        $links = DB::table('account_reset_links')->count();
        $this->postJson('/forgot', ['email' => 'ann@example.test'])->assertOk()->assertJsonPath('message', PasswordResetByMail::ANSWER);
        $this->assertSame($links, DB::table('account_reset_links')->count());
    }

    public function test_an_address_shows_as_confirmed_only_after_its_link_is_opened(): void
    {
        $ann = $this->person('ann@example.test', true);
        $bo = $this->person('bo@example.test', false, false);
        $this->serverOn($ann);

        $view = $this->actingAs($bo)->postJson('/settings/mail/address', [])->assertOk()->json();
        $this->assertFalse($view['account']['confirmed']);
        $this->assertNull(DB::table('users')->where('id', $bo->id)->value('email_verified_at'));
        $this->assertSame(1, preg_match('#/mail-confirm/([A-Za-z0-9]{48})#', $this->sentMail()[0], $m));
        $this->actingAs($bo)->get("/mail-confirm/{$m[1]}")->assertRedirect('/settings/mail');
        $this->assertNotNull(DB::table('users')->where('id', $bo->id)->value('email_verified_at'));

        // A changed address counts only after its own link is opened.
        $this->travel(3)->minutes();
        $this->actingAs($bo)->postJson('/settings/mail/address', ['email' => 'ann@example.test'])->assertStatus(422);
        $view = $this->actingAs($bo)->postJson('/settings/mail/address', ['email' => 'bo.two@example.test'])->assertOk()->json();
        $this->assertSame('bo.two@example.test', $view['account']['waiting']);
        $this->assertSame('bo@example.test', DB::table('users')->where('id', $bo->id)->value('email'));
        $this->assertSame(1, preg_match('#/mail-confirm/([A-Za-z0-9]{48})#', $this->sentMail()[1], $m2));
        $this->get("/mail-confirm/{$m2[1]}")->assertRedirect();
        $this->assertSame('bo.two@example.test', DB::table('users')->where('id', $bo->id)->value('email'));
        // The link works once.
        DB::table('users')->where('id', $bo->id)->update(['email' => 'bo@example.test']);
        $this->get("/mail-confirm/{$m2[1]}")->assertRedirect();
        $this->assertSame('bo@example.test', DB::table('users')->where('id', $bo->id)->value('email'));
    }

    /** W-0683: the page does the same work for every address. The lookup and the mail run apart from it. */
    public function test_a_known_and_an_unknown_address_cost_the_page_the_same_work(): void
    {
        $ann = $this->person('ann@example.test', true);
        $this->serverOn($ann);
        Queue::fake();
        $work = [];
        foreach (['ann@example.test', 'nobody@example.test'] as $email) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->postJson('/forgot', ['email' => $email])->assertOk()->assertJsonPath('message', PasswordResetByMail::ANSWER);
            $work[] = array_column(DB::getQueryLog(), 'query');
        }
        DB::disableQueryLog();
        $this->assertSame($work[0], $work[1], 'The page runs the same statements for both.');
        $this->assertSame([], preg_grep('/from "users"/', $work[0]), 'The page looks nobody up.');
        $this->assertSame([], $this->sentMail());
        Queue::assertPushed(SendPasswordLink::class, 2);
        $this->assertInstanceOf(ShouldBeEncrypted::class, new SendPasswordLink('a@example.test', 'x'));

        foreach (Queue::pushed(SendPasswordLink::class) as $job) {
            $job->handle(app(PasswordResetByMail::class));
        }
        $this->assertCount(1, $this->sentMail());
        $this->assertSame(1, DB::table('account_reset_requests')->where('sent', true)->count());
    }

    public function test_old_mail_records_are_removed_and_fresh_ones_stay(): void
    {
        $ann = $this->person('ann@example.test', true);
        foreach ([1, 89, 91, 400] as $days) {
            DB::table('node_mail_log')->insert(['id' => (string) Str::uuid(), 'direction' => 'in', 'outcome' => 'kept', 'bytes' => 1, 'created_at' => now()->subDays($days)]);
        }
        foreach ([0, 6, 8] as $days) {
            DB::table('account_reset_requests')->insert(['id' => (string) Str::uuid(), 'address_hash' => 'a', 'sender_hash' => 'b', 'sent' => false, 'created_at' => now()->subDays($days)]);
            DB::table('account_mail_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'email' => 'ann@example.test', 'token_hash' => hash('sha256', (string) $days),
                'expires_at' => now()->subDays($days)->addHour(), 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->artisan('node:mail-upkeep')->assertSuccessful();
        $this->assertSame([2, 2, 2], [DB::table('node_mail_log')->count(), DB::table('account_reset_requests')->count(), DB::table('account_mail_confirmations')->count()]);
    }

    /** W-0501: a household name under this box takes mail, so the zone names its mail server and its senders. */
    public function test_a_household_name_has_its_mail_records_in_the_zone_and_the_signature_of_the_box(): void
    {
        $ann = $this->person('ann@example.test', true);
        $this->serverOn($ann);
        $this->address('household', (string) Str::uuid(), 'elm-house');
        $this->address('user', (string) $ann->id, 'ann');
        $file = (string) app(ZoneData::class)->zoneFile();
        foreach (['elm-house IN MX 10 mail', 'elm-house IN TXT "v=spf1 mx -all"', '_dmarc.elm-house IN TXT "v=DMARC1; p=quarantine"',
            'elm-house IN A 198.51.100.7', '*.elm-house IN A 198.51.100.7'] as $line) {
            $this->assertStringContainsString("\n".$line."\n", $file);
        }
        $this->assertStringNotContainsString("\nann IN", $file, 'The name of a person is not a name of the zone.');

        $this->actingAs($ann)->postJson('/settings/mail/keys', ['domain' => self::ORIGIN])->assertOk();
        $mail = (new \Symfony\Component\Mime\Email)->from('ann@elm-house.'.self::ORIGIN)->to('sam@outside.example')->subject('S')->text('T');
        $signed = app(\App\Services\NodeMail\NodeMailKeys::class)->sign($mail, 'elm-house.'.self::ORIGIN)->toString();
        $this->assertStringContainsString('d='.self::ORIGIN.';', $signed);

        // With the mail service off the zone names no mail server.
        app(ZoneData::class)->save((string) $ann->id, ['services' => []]);
        $this->assertStringNotContainsString(' MX ', (string) app(ZoneData::class)->zoneFile());
    }

    /** W-0501: the mail server uses the issued certificate of the mail host while the node holds one. */
    public function test_outgoing_mail_can_go_through_a_mail_provider(): void
    {
        (require base_path('database/migrations/2027_01_30_140000_add_relay_to_node_mail_settings.php'))->up();
        $ann = $this->person('ann@example.test', true);
        $this->serverOn($ann);
        $server = new \Tests\Support\FakeMailServer;
        $this->app->bind(\App\Services\Integrations\MailServerCheck::class, fn () => $server->check());
        $store = function (User $u, string $password, string $type = 'smtp'): string {
            $id = (string) Str::uuid();
            DB::table('user_secrets')->insert(\App\Support\CredentialVault::seal('user', (string) $u->id, $id, $password) + ['id' => $id, 'user_id' => $u->id, 'name' => 'Provider '.substr($id, 0, 4), 'provider' => $type,
                'owner_type' => 'user', 'owner_id' => $u->id, 'credential_type' => $type, 'details' => json_encode(['host' => 'smtp.example.test', 'port' => '465', 'username' => 'ann@mail.example.test']), 'created_at' => now(), 'updated_at' => now()]);

            return $id;
        };
        config(['nodemail.dir' => 'framework/testing/mail-'.Str::random(8)]);
        $config = app(NodeMailConfig::class);
        try {
            $good = $store($ann, 'app-password-1');
            $this->actingAs($ann)->postJson('/settings/mail', ['relay_secret_id' => $store($ann, 'wrong')])->assertStatus(422);
            $this->postJson('/settings/mail', ['relay_secret_id' => $store($this->person('bo@example.test'), 'app-password-1')])->assertStatus(422);
            $config->write();
            $this->assertFileDoesNotExist($config->dir().'/relay.env');

            $view = $this->postJson('/settings/mail', ['relay_secret_id' => $good])->assertOk()->assertJsonPath('settings.relay_secret_id', $good);
            $this->assertStringNotContainsString('app-password-1', $view->getContent());
            $this->assertSame(['relay.sasl', 'relay.env'], $config->write());
            $this->assertSame("RELAY_HOST='[smtp.example.test]:465'\nRELAY_WRAP=yes\n", file_get_contents($config->dir().'/relay.env'));
            $this->assertSame("[smtp.example.test]:465 ann@mail.example.test:app-password-1\n", file_get_contents($config->dir().'/relay.sasl'));
            \Illuminate\Support\Facades\Artisan::call('node:mail-config', ['--print' => true]);
            $this->assertStringNotContainsString('app-password-1', \Illuminate\Support\Facades\Artisan::output());

            // The other settings keep the choice. An empty choice takes the files away.
            $this->postJson('/settings/mail', ['enabled' => true])->assertOk()->assertJsonPath('settings.relay_secret_id', $good);
            $this->postJson('/settings/mail', ['relay_secret_id' => null])->assertOk();
            $config->write();
            $this->assertFileDoesNotExist($config->dir().'/relay.sasl');
        } finally {
            \Illuminate\Support\Facades\File::deleteDirectory($config->dir());
        }
    }

    public function test_an_own_domain_of_a_linked_box_goes_by_the_mesh_only_with_a_proof_from_its_dns(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $public = (string) preg_replace('/-----[A-Z ]+-----|\s+/', '', openssl_pkey_get_details($key)['key']);
        $claim = function (string $domain, string $server) use ($key): array {
            openssl_sign("cga-mail-domain-v1\n{$domain}\n{$server}", $sig, $key, OPENSSL_ALGO_SHA256);

            return ['domain' => $domain, 'selector' => 'cga1', 'proof' => base64_encode($sig)];
        };
        $dns = new class implements \App\Services\NodeMail\Dns\MailDnsLookup
        {
            public array $txt = [];

            public int $asked = 0;

            public function records(string $host, string $type): ?array
            {
                $this->asked++;

                return $this->txt[$type.' '.$host] ?? [];
            }
        };
        $this->app->instance(\App\Services\NodeMail\Dns\MailDnsLookup::class, $dns);
        $dns->txt['TXT cga1._domainkey.example.org'] = ['v=DKIM1; k=rsa; p='.$public];
        $peer = function (string $name, array $claims, string $trust = 'trust_established'): string {
            $server = (string) Str::uuid();
            $p = \App\Models\FederationPeer::query()->forceCreate(['server_id' => $server, 'name' => $name, 'url' => "https://{$name}.example.test", 'public_key' => 'key-'.$name, 'status' => $trust,
                'metadata' => ['reach' => ['name' => null, 'datastores' => ['messages'], 'addresses' => [], 'mail_domains' => $claims]]]);

            return (string) $p->server_id;
        };
        $claims = app(\App\Services\NodeMail\MailDomainClaims::class);

        // A box that lists the domain with no proof, or with the proof of another box, gets no mail.
        $honest = $peer('honest', []);
        $peer('copycat', [$claim('example.org', $honest)]);
        $peer('liar', [['domain' => 'example.org', 'selector' => 'cga1', 'proof' => base64_encode('nothing')]]);
        $this->assertSame([], $claims->boxes('example.org'));

        \App\Models\FederationPeer::query()->where('server_id', $honest)->first()->forceFill(['metadata' => ['reach' => ['mail_domains' => [$claim('example.org', $honest)]]]])->save();
        $this->assertSame([$honest], $claims->boxes('example.org'));
        $asked = $dns->asked;
        $found = app(AddressBook::class)->resolve('cy@example.org');
        $this->assertSame([$honest], array_column($found['boxes'], 'server_id'));
        $this->assertSame('domain', $found['kind']);
        $this->assertSame($asked, $dns->asked, 'The answer of the DNS is kept for a while.');

        // The holder of the domain takes the key out of the DNS: the proof ends with the kept answer.
        $dns->txt = [];
        Cache::flush();
        $this->assertSame([], $claims->boxes('example.org'));
        $this->assertSame([], app(AddressBook::class)->resolve('cy@example.org')['boxes']);
    }

    public function test_the_mail_server_gets_the_issued_certificate_of_its_name(): void
    {
        $ann = $this->person('ann@example.test', true);
        $this->serverOn($ann);
        config(['nodemail.dir' => 'framework/testing/mail-'.Str::random(8)]);
        $config = app(NodeMailConfig::class);
        try {
            $config->write();
            $this->assertFileDoesNotExist($config->dir().'/tls.crt');

            $mine = $this->certificate('mail.'.self::ORIGIN, $ann, now()->addDays(60));
            $this->certificate('other.example.test', $ann, now()->addDays(90), self::ORIGIN); // It names another host.
            $this->certificate('mail.'.self::ORIGIN, $ann, now()->subDay()); // It has ended.
            $this->assertSame(['tls.key', 'tls.crt'], $config->write());
            $this->assertSame(trim($mine), trim((string) file_get_contents($config->dir().'/tls.crt')));
            $this->assertTrue(openssl_x509_check_private_key($mine, (string) file_get_contents($config->dir().'/tls.key')));
            $this->assertSame([], $config->write(), 'Nothing changed, so nothing is written.');
            // The key is never printed.
            \Illuminate\Support\Facades\Artisan::call('node:mail-config', ['--print' => true]);
            $this->assertStringNotContainsString('PRIVATE KEY', \Illuminate\Support\Facades\Artisan::output());

            // The certificate ends: the files go, and the server makes its own again.
            $this->travel(61)->days();
            $config->write();
            $this->assertFileDoesNotExist($config->dir().'/tls.key');
            $this->assertFileDoesNotExist($config->dir().'/tls.crt');
        } finally {
            \Illuminate\Support\Facades\File::deleteDirectory($config->dir());
        }
        $script = (string) file_get_contents(base_path('docker/mail/entrypoint.sh'));
        $this->assertStringContainsString('cp "$SRC/tls.crt" /etc/postfix/tls.crt', $script);
        $this->assertStringContainsString('"$SRC/tls.crt" "$SRC/tls.key" 2>/dev/null | md5sum', $script, 'A new certificate reloads the server.');
    }

    /** A certificate asset of the node for a host, signed by itself. Returns the public text. */
    private function certificate(string $host, User $by, \DateTimeInterface $ends, ?string $keptAs = null): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => $host], $key), null, $key, 365), $pem);
        openssl_pkey_export($key, $private);
        $id = (string) Str::uuid();
        DB::table('user_secrets')->insert(CredentialVault::seal('user', (string) $by->id, $id, $private) + ['id' => $id, 'user_id' => $by->id, 'name' => 'c'.$id, 'provider' => 'certificate',
            'owner_type' => 'user', 'owner_id' => $by->id, 'kind' => 'asset', 'credential_type' => 'certificate', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('credential_assets')->insert(['credential_id' => $id, 'asset_type' => 'certificate', 'domain' => $keptAs ?? $host, 'state' => 'issued', 'expires_at' => $ends,
            'certificate_pem' => $pem, 'created_at' => now(), 'updated_at' => now()]);

        return $pem;
    }

    public function test_a_message_with_bytes_that_are_no_text_is_kept_as_clean_text(): void
    {
        $ann = $this->person('ann@example.test', true);
        $this->address('user', (string) $ann->id, 'ann');
        $this->serverOn($ann);
        $to = 'ann@'.self::ORIGIN;
        $raw = "From: =?x-none?Q?S=FF=00m?= <sam@outside.example>\r\nTo: {$to}\r\nSubject: Caf\xE9\r\nMessage-ID: <bad@outside.example>\r\nContent-Type: text/plain; charset=x-none\r\n\r\nCaf\xE9\x00 ok\r\n";
        $this->deliver($raw, 'sam@outside.example', $to)->assertOk();
        $row = DB::table('mail_messages')->where('user_id', $ann->id)->first();
        foreach ([$row->from_name, $row->subject, $row->body, $row->preview] as $text) {
            $this->assertTrue(mb_check_encoding((string) $text, 'UTF-8') && ! str_contains((string) $text, "\0"));
        }
        $this->assertStringContainsString('ok', $row->body);
    }
}
