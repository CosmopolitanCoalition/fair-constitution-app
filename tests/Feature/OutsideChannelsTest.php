<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Credentials\PersonalSecrets;
use App\Services\Outside\OutsideTextProvider;
use App\Services\Outside\OutsideThreads;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Older channels (W-0547): email and the telephone for people who have no node.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class OutsideChannelsTest extends TestCase
{
    private const SECRET = 'tel-signing-secret-9f2c41aa';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['org_memberships', 'organizations', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_12_140000_owned_credentials', '2026_12_19_110000_create_outside_channels_and_threads'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
    }

    private function user(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A telephone channel for $u, with its key stored as an owned credential. Returns the channel row. */
    private function telephone(User $u): object
    {
        $secretId = PersonalSecrets::keep((string) $u->id, 'Telephone key', 'telephone', self::SECRET);
        $this->actingAs($u)->postJson('/outside/channels', [
            'kind' => 'telephone', 'secret_id' => $secretId,
            'config' => ['provider' => 'Example Tel', 'send_url' => 'https://tel.example.test/send', 'from_number' => '+1 555 000 1111'],
        ])->assertOk();

        return DB::table('outside_channels')->where('user_id', $u->id)->where('kind', 'telephone')->first();
    }

    /** Posts one inbound text to a channel's webhook, signed with $secret. A null secret sends no signature. */
    private function inbound(object $channel, array $fields, ?string $secret = self::SECRET)
    {
        $body = json_encode($fields);
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        if ($secret !== null) {
            $server['HTTP_X_SIGNATURE'] = hash_hmac('sha256', $body, $secret);
        }

        return $this->call('POST', '/api/v1/outside/hook/'.$channel->hook_token, [], [], [], $server, $body);
    }

    private function contact(User $u, string $name, ?string $phone, ?string $email = null, string $class = 'standard'): string
    {
        $id = (string) Str::uuid();
        DB::table('crm_contacts')->insert(['id' => $id, 'user_id' => $u->id, 'name' => $name, 'phone' => $phone, 'email' => $email, 'contact_class' => $class, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    public function test_a_webhook_with_a_bad_signature_is_refused_and_a_good_one_is_stored_once(): void
    {
        $a = $this->user('ann@example.test');
        $channel = $this->telephone($a);
        $text = ['from' => '+15550100', 'text' => 'Are you home?', 'id' => 'msg-1'];

        $this->inbound($channel, $text, 'a-wrong-secret')->assertForbidden();
        $this->inbound($channel, $text, null)->assertForbidden();
        $this->assertSame(0, DB::table('outside_messages')->count(), 'A refused request stores nothing.');
        $this->assertSame(0, DB::table('outside_threads')->count());
        $this->call('POST', '/api/v1/outside/hook/'.str_repeat('x', 40), [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')->assertNotFound();

        $this->inbound($channel, $text)->assertOk()->assertJson(['ok' => true, 'stored' => 1]);
        // The provider sends the same message again: it is stored once.
        $this->inbound($channel, $text)->assertOk()->assertJson(['stored' => 0]);
        $this->assertSame(1, DB::table('outside_messages')->count());

        // A channel that is switched off takes nothing.
        DB::table('outside_channels')->where('id', $channel->id)->update(['enabled' => false]);
        $this->inbound($channel, ['from' => '+15550100', 'text' => 'Hello?', 'id' => 'msg-2'])->assertNotFound();
    }

    public function test_a_thread_is_matched_to_the_contact_card(): void
    {
        $a = $this->user('ann@example.test');
        $channel = $this->telephone($a);
        $card = $this->contact($a, 'Bo Reed', '+15550100');
        $this->contact($a, 'Loud Seller', '+15550666', null, 'blocked');

        $this->inbound($channel, ['from' => '+1 (555) 0100', 'text' => 'Are you home?', 'id' => 'm1'])->assertOk()->assertJson(['stored' => 1]);
        $this->inbound($channel, ['from' => '+15550777', 'text' => 'Wrong number, sorry.', 'id' => 'm2'])->assertOk()->assertJson(['stored' => 1]);
        $this->inbound($channel, ['from' => '+15550666', 'text' => 'Buy now.', 'id' => 'm3'])->assertOk()->assertJson(['stored' => 0]);

        $threads = OutsideThreads::for($a);
        $this->assertCount(2, $threads);
        $known = $threads->firstWhere('address', '+15550100');
        $this->assertSame('Bo Reed', $known['name']);
        $this->assertSame($card, $known['contact_id']);
        $this->assertSame('telephone', $known['kind']);
        $this->assertSame(1, $known['unread']);
        $this->assertSame('Are you home?', $known['last_preview']);
        $unknown = $threads->firstWhere('address', '+15550777');
        $this->assertNull($unknown['contact_id']);
        $this->assertNull($unknown['name']);

        // Email: mail from a contact becomes a thread. Mail from anyone else stays in the inbox only.
        $mailCard = $this->contact($a, 'Cy Park', null, 'Cy@Example.test');
        foreach ([['m-1', 'cy@example.test', 'Lunch on Friday'], ['m-2', 'news@shop.example.test', 'Sale']] as [$ext, $from, $subject]) {
            DB::table('mail_messages')->insert(['id' => (string) Str::uuid(), 'user_id' => $a->id, 'account' => 'google', 'external_id' => $ext, 'from_email' => $from,
                'subject' => $subject, 'body' => 'Hello Ann.', 'received_at' => now()->subHour(), 'created_at' => now(), 'updated_at' => now()]);
        }
        $view = $this->actingAs($a)->postJson('/outside/channels', ['kind' => 'email', 'account' => 'google'])->assertOk()->json();
        $mail = collect($view['threads'])->where('kind', 'email')->values();
        $this->assertCount(1, $mail);
        $this->assertSame('cy@example.test', $mail[0]['address']);
        $this->assertSame('Cy Park', $mail[0]['name']);
        $this->assertSame($mailCard, $mail[0]['contact_id']);
        // Reading the list again does not store the same mail twice.
        $this->actingAs($a)->getJson('/outside/list')->assertOk();
        $this->assertSame(1, DB::table('outside_messages')->where('thread_id', $mail[0]['id'])->count());
    }

    public function test_a_reply_waits_for_the_owners_yes_before_it_is_sent(): void
    {
        Http::fake(['tel.example.test/*' => Http::response(['id' => 'out-1'], 200)]);
        $a = $this->user('ann@example.test');
        $channel = $this->telephone($a);
        $this->inbound($channel, ['from' => '+15550100', 'text' => 'Are you home?', 'id' => 'm1'])->assertOk();
        $thread = OutsideThreads::for($a)->first();

        $view = $this->actingAs($a)->postJson("/outside/threads/{$thread['id']}/reply", ['body' => 'Yes, come over.'])->assertOk()->json();
        $held = collect($view['messages'])->firstWhere('direction', 'out');
        $this->assertSame('pending', $held['status']);
        $this->assertSame(1, $view['thread']['waiting']);
        Http::assertNothingSent();

        $view = $this->actingAs($a)->postJson("/outside/messages/{$held['id']}/send")->assertOk()->json();
        $this->assertSame('sent', collect($view['messages'])->firstWhere('id', $held['id'])['status']);
        Http::assertSent(fn ($r) => $r->url() === 'https://tel.example.test/send' && $r->hasHeader('Authorization', 'Bearer '.self::SECRET)
            && $r['to'] === '+15550100' && $r['from'] === '+15550001111' && $r['text'] === 'Yes, come over.');
        Http::assertSentCount(1);
        // A second press does not send again.
        $this->actingAs($a)->postJson("/outside/messages/{$held['id']}/send")->assertStatus(409);
        Http::assertSentCount(1);

        // A discarded reply is never sent.
        $view = $this->actingAs($a)->postJson("/outside/threads/{$thread['id']}/reply", ['body' => 'Never mind.'])->assertOk()->json();
        $second = collect($view['messages'])->firstWhere('body', 'Never mind.');
        $this->actingAs($a)->postJson("/outside/messages/{$second['id']}/discard")->assertOk();
        $this->actingAs($a)->postJson("/outside/messages/{$second['id']}/send")->assertStatus(409);
        Http::assertSentCount(1);
    }

    public function test_an_email_reply_goes_through_the_mail_approval_list(): void
    {
        Http::fake();
        $a = $this->user('ann@example.test');
        $this->contact($a, 'Cy Park', null, 'cy@example.test');
        // This person runs their own mail program: its key delivers approved mail, so a Google account can answer.
        \App\Support\ApiKeys::issue((string) $a->id, 'Mail program', ['mail:send']);
        DB::table('mail_messages')->insert(['id' => (string) Str::uuid(), 'user_id' => $a->id, 'account' => 'google', 'external_id' => 'prov-77', 'from_email' => 'cy@example.test',
            'subject' => 'Lunch on Friday', 'body' => 'Are you free?', 'received_at' => now()->subHour(), 'created_at' => now(), 'updated_at' => now()]);
        $view = $this->actingAs($a)->postJson('/outside/channels', ['kind' => 'email', 'account' => 'google'])->assertOk()->json();
        $thread = $view['threads'][0];

        // The reply is filed as a pending draft: the mail approval list that already exists.
        $view = $this->actingAs($a)->postJson("/outside/threads/{$thread['id']}/reply", ['body' => 'Yes, at noon.'])->assertOk()->json();
        $first = collect($view['messages'])->firstWhere('direction', 'out');
        $draft = DB::table('mail_drafts')->where('user_id', $a->id)->first();
        $this->assertSame('pending', $draft->status);
        $this->assertSame(['cy@example.test'], json_decode($draft->to_addresses, true));
        $this->assertSame('Re: Lunch on Friday', $draft->subject);
        $this->assertSame('prov-77', $draft->in_reply_to);
        $this->assertSame('pending', $first['status']);

        // A yes given on the approval list of the connections page counts.
        $this->actingAs($a)->postJson("/connections/drafts/{$draft->id}/approve")->assertNoContent();
        $view = $this->actingAs($a)->getJson("/outside/threads/{$thread['id']}")->assertOk()->json();
        $this->assertSame('approved', collect($view['messages'])->firstWhere('id', $first['id'])['status']);

        // A yes given on this page moves the draft to approved. The mail sender delivers it from there.
        $view = $this->actingAs($a)->postJson("/outside/threads/{$thread['id']}/reply", ['body' => 'I will bring the papers.'])->assertOk()->json();
        $second = collect($view['messages'])->firstWhere('body', 'I will bring the papers.');
        $this->assertSame(1, DB::table('mail_drafts')->where('user_id', $a->id)->where('status', 'pending')->count());
        $this->actingAs($a)->postJson("/outside/messages/{$second['id']}/send")->assertOk();
        $this->assertSame(2, DB::table('mail_drafts')->where('user_id', $a->id)->where('status', 'approved')->count());
        $this->assertSame(0, DB::table('mail_drafts')->where('user_id', $a->id)->where('status', 'sent')->count(), 'This node sends no mail itself.');
        Http::assertNothingSent();
    }

    public function test_a_reply_on_an_account_that_only_reads_says_so_and_is_not_left_waiting(): void
    {
        Http::fake();
        $a = $this->user('ann@example.test');
        $this->contact($a, 'Cy Park', null, 'cy@example.test');
        DB::table('mail_messages')->insert(['id' => (string) Str::uuid(), 'user_id' => $a->id, 'account' => 'google', 'external_id' => 'prov-77', 'from_email' => 'cy@example.test',
            'subject' => 'Lunch on Friday', 'body' => 'Are you free?', 'received_at' => now()->subHour(), 'created_at' => now(), 'updated_at' => now()]);
        $view = $this->actingAs($a)->postJson('/outside/channels', ['kind' => 'email', 'account' => 'google'])->assertOk()
            ->assertJsonPath('channels.0.sends', false)->assertJsonPath('senders', [])->json();
        $view = $this->postJson("/outside/threads/{$view['threads'][0]['id']}/reply", ['body' => 'Yes, at noon.'])->assertOk()->json();
        $id = collect($view['messages'])->firstWhere('direction', 'out')['id'];
        $view = $this->postJson("/outside/messages/{$id}/send")->assertOk()->json();
        $out = collect($view['messages'])->firstWhere('id', $id);
        $this->assertSame('failed', $out['status']);
        $this->assertStringContainsString('This account only reads mail.', $out['error']);
        // The approval list gives the same answer, and the mail keeps waiting there.
        $draft = DB::table('mail_drafts')->value('id');
        $this->postJson("/connections/drafts/{$draft}/approve")->assertStatus(422);
        $this->assertSame('pending', DB::table('mail_drafts')->value('status'));
        // No account can send, so a new mail cannot name one.
        $this->postJson('/outside/threads', ['kind' => 'email', 'address' => 'new@example.test', 'body' => 'Hello', 'from' => 'google'])->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_the_credential_is_never_returned(): void
    {
        $a = $this->user('ann@example.test');
        $channel = $this->telephone($a);
        $this->inbound($channel, ['from' => '+15550100', 'text' => 'Hello.', 'id' => 'm1'])->assertOk();
        $thread = OutsideThreads::for($a)->first();

        $list = $this->actingAs($a)->getJson('/outside/list')->assertOk();
        $one = $this->actingAs($a)->getJson("/outside/threads/{$thread['id']}")->assertOk();
        foreach ([$list->getContent(), $one->getContent()] as $json) {
            $this->assertStringNotContainsString(self::SECRET, $json);
            $this->assertStringNotContainsString('ciphertext', $json);
            $this->assertStringNotContainsString('wrapped_key', $json);
        }
        $shown = $list->json('channels.0');
        $this->assertSame('Telephone key', $shown['credential'], 'The credential is named.');
        $this->assertSame('ready', $shown['state']);
        $this->assertStringContainsString('/api/v1/outside/hook/'.$channel->hook_token, $shown['hook_url']);
        $this->assertSame('Telephone key', $list->json('credentials.0.name'));
        $this->assertSame(['id', 'name', 'owner'], array_keys($list->json('credentials.0')));
        // The channel row holds a pointer to the credential and no secret.
        $this->assertStringNotContainsString(self::SECRET, json_encode(DB::table('outside_channels')->get()));
    }

    public function test_one_person_cannot_read_or_use_another_persons_thread_or_credential(): void
    {
        Http::fake();
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $channel = $this->telephone($a);
        $this->inbound($channel, ['from' => '+15550100', 'text' => 'For Ann only.', 'id' => 'm1'])->assertOk();
        $thread = OutsideThreads::for($a)->first();
        $held = $this->actingAs($a)->postJson("/outside/threads/{$thread['id']}/reply", ['body' => 'Held by Ann.'])->assertOk()->json();
        $message = collect($held['messages'])->firstWhere('direction', 'out');

        $this->assertCount(0, OutsideThreads::for($b));
        $this->assertSame([], $this->actingAs($b)->getJson('/outside/list')->assertOk()->json('threads'));
        $this->actingAs($b)->getJson("/outside/threads/{$thread['id']}")->assertNotFound();
        $this->actingAs($b)->postJson("/outside/threads/{$thread['id']}/reply", ['body' => 'Not mine.'])->assertNotFound();
        $this->actingAs($b)->postJson("/outside/threads/{$thread['id']}/call")->assertNotFound();
        $this->actingAs($b)->postJson("/outside/messages/{$message['id']}/send")->assertNotFound();
        $this->actingAs($b)->postJson("/outside/messages/{$message['id']}/discard")->assertNotFound();
        $this->actingAs($b)->deleteJson("/outside/channels/{$channel->id}")->assertNotFound();
        // Another person's stored credential cannot be attached to a channel.
        $this->actingAs($b)->postJson('/outside/channels', [
            'kind' => 'telephone', 'secret_id' => $channel->secret_id,
            'config' => ['send_url' => 'https://tel.example.test/send', 'from_number' => '+15550002222'],
        ])->assertStatus(422);
        $this->assertSame('pending', DB::table('outside_messages')->where('id', $message['id'])->value('status'));
        $this->assertSame(2, DB::table('outside_messages')->where('thread_id', $thread['id'])->count(), 'Another person adds nothing to the thread.');
        Http::assertNothingSent();
    }

    public function test_a_call_is_not_placed_and_a_spoken_text_is_held(): void
    {
        Http::fake();
        $a = $this->user('ann@example.test');
        $provider = app(OutsideTextProvider::class);
        $this->assertFalse($provider->ready((string) $a->id), 'No telephone channel yet.');

        $channel = $this->telephone($a);
        $this->inbound($channel, ['from' => '+15550100', 'text' => 'Call me.', 'id' => 'm1'])->assertOk();
        $thread = OutsideThreads::for($a)->first();
        $view = $this->actingAs($a)->postJson("/outside/threads/{$thread['id']}/call")->assertOk()->json();
        $this->assertSame('needs_service', $view['call']);
        $call = collect($view['messages'])->firstWhere('kind', 'call');
        $this->assertSame('needs_service', $call['status']);

        $this->assertTrue($provider->ready((string) $a->id));
        $said = $provider->hold((string) $a->id, '+15550100', 'Bo Reed', 'I am on my way');
        $this->assertStringContainsString('is held', $said);
        $this->assertSame('pending', DB::table('outside_messages')->where('thread_id', $thread['id'])->where('body', 'I am on my way')->value('status'));
        Http::assertNothingSent();
    }
}
