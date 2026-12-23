<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Integrations\MailServerCheck;
use App\Services\Mailboxes\MailboxCopy;
use App\Services\Mailboxes\MailboxOut;
use App\Services\Outside\OutsideThreads;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\FakeMailServer;
use Tests\TestCase;

/**
 * W-0568: a person connects a plain mailbox (IMAP and SMTP), reads its mail and writes in it.
 * W-0547: a person without a node is reached by mail from the conversation list, through that mailbox.
 * Runs on the sqlite fixture connection. The mail provider is FakeMailServer. Nothing leaves the machine.
 */
class MailboxTest extends TestCase
{
    private const FORM = ['address' => 'ann@mail.example.test', 'name' => 'Work', 'password' => 'app-password-1', 'imap_host' => 'imap.example.test', 'smtp_host' => 'smtp.example.test'];

    private User $u;

    private FakeMailServer $server;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('users');
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->boolean('is_operator')->default(false);
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_140000_create_user_integrations_table', '2026_12_12_140000_owned_credentials',
            '2026_12_12_230000_credential_types', '2026_12_18_150000_create_addresses_and_credential_assets', '2026_12_19_110000_create_outside_channels_and_threads',
            '2027_01_06_110000_create_node_mail_tables', '2027_01_30_100000_create_connected_mailboxes'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
        Http::preventStrayRequests();
        $this->u = $this->person('a');
        $this->actingAs($this->u);
        $this->server = new FakeMailServer;
        $this->app->bind(MailServerCheck::class, fn () => $this->server->check());
    }

    private function person(string $name): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => $name.'@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function mail(string $id, string $from, string $subject, string $text): string
    {
        return "From: {$from}\r\nTo: ann@mail.example.test\r\nSubject: {$subject}\r\nMessage-ID: <{$id}@far.example.test>\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n{$text}\r\n";
    }

    private function connect(array $form = self::FORM): object
    {
        $this->postJson('/connections/mailboxes', $form)->assertCreated();

        return DB::table('connected_mailboxes')->where('user_id', $this->u->id)->first();
    }

    private function contact(string $email): void
    {
        DB::table('crm_contacts')->insert(['id' => (string) Str::uuid(), 'user_id' => $this->u->id, 'name' => 'Sam Far', 'email' => $email, 'contact_class' => 'standard', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_a_person_connects_a_mailbox_reads_its_mail_and_drafts_in_it(): void
    {
        $this->server->put(3, $this->mail('one', 'Sam Far <sam@far.example.test>', '=?utf-8?B?'.base64_encode('Grüße').'?=', "Line one\r\n.dot line {12}\r\na1 OK not an answer"), '\\Seen');
        $this->server->put(9, "From: x@far.example.test\r\nSubject: Files\r\nMessage-ID: <two@far.example.test>\r\nContent-Type: multipart/mixed; boundary=b\r\n\r\n--b\r\nContent-Type: text/plain\r\n\r\nSee \xFF\x00 file\r\n--b\r\nContent-Type: application/pdf; name=\"plan.pdf\"\r\nContent-Disposition: attachment; filename=\"plan.pdf\"\r\n\r\nAAA\r\n--b--\r\n", '\\Flagged');
        $box = $this->connect();

        // The password is sealed in the vault. No answer and no mailbox row holds it.
        $view = $this->getJson('/connections/mailboxes')->assertOk();
        $this->assertStringNotContainsString('app-password-1', $view->getContent().json_encode(DB::table('connected_mailboxes')->get()).json_encode(DB::table('user_secrets')->get()));
        $view->assertJsonPath('data.0.name', 'Work')->assertJsonPath('data.0.status', 'ok')->assertJsonPath('data.0.message', '2 new messages copied.')
            ->assertJsonPath('senders.0', ['account' => $box->account, 'address' => 'ann@mail.example.test']);

        // Read: both messages are in the inbox of the person, with the marks of the provider.
        $list = $this->getJson('/workspace/api/mail/messages?account='.$box->account)->assertOk()->json('data');
        $this->assertCount(2, $list);
        $one = DB::table('mail_messages')->where('external_id', 'one@far.example.test')->first();
        $this->assertSame(['Grüße', 'Sam Far', 'sam@far.example.test', 1, 0], [$one->subject, $one->from_name, $one->from_email, (int) $one->is_read, (int) $one->is_flagged]);
        $this->assertSame("Line one\n.dot line {12}\na1 OK not an answer", $one->body);
        $this->assertStringStartsWith('2027-01-01 08:00:00', (string) $one->received_at);
        $two = DB::table('mail_messages')->where('external_id', 'two@far.example.test')->first();
        $this->assertSame([0, 1], [(int) $two->is_read, (int) $two->is_flagged]);
        $this->assertStringContainsString('Files in the mailbox: plan.pdf.', $two->body);
        $this->assertTrue(mb_check_encoding($two->body, 'UTF-8') && ! str_contains($two->body, "\0"), 'The database takes only clean text.');

        // Nothing changed at the provider: the inbox was opened read only and each message was read with PEEK.
        $this->assertSame([], preg_grep('/STORE|SELECT|EXPUNGE|BODY\[/', $this->server->commands));

        // Draft: it carries the mailbox and waits.
        $this->postJson('/workspace/api/mail/drafts', ['to_addresses' => ['sam@far.example.test'], 'subject' => 'Hi', 'body' => 'Text', 'account' => $box->account])
            ->assertCreated()->assertJsonPath('data.status', 'draft');
        $this->assertSame(0, app(MailboxOut::class)->sweep());
        $this->assertSame([], $this->server->sent);
    }

    public function test_a_second_copy_takes_only_new_mail_and_keeps_the_marks_of_the_person(): void
    {
        $this->server->put(1, $this->mail('one', 'sam@far.example.test', 'One', 'a'));
        $box = $this->connect();
        DB::table('mail_messages')->update(['is_read' => true, 'is_flagged' => true]);
        $this->server->put(2, $this->mail('two', 'sam@far.example.test', 'Two', 'b'));
        $this->server->commands = [];
        $this->artisan('mailboxes:run', ['what' => 'copy'])->expectsOutputToContain('1 new messages copied.')->assertSuccessful();
        $this->assertCount(1, preg_grep('/^UID FETCH/', $this->server->commands), 'Only the new message is read again.');
        $this->assertSame([1, 0], DB::table('mail_messages')->orderBy('external_id')->pluck('is_read')->map(fn ($v) => (int) $v)->all());

        // The provider numbers its inbox anew: everything is read again and nothing is stored twice.
        $this->server->validity = 8;
        $this->postJson("/connections/mailboxes/{$box->id}/copy")->assertOk()->assertJsonPath('data.0.message', '0 new messages copied.');
        $this->assertSame(2, DB::table('mail_messages')->count());
        $this->assertSame(1, DB::table('mail_messages')->where('is_flagged', true)->count());

        // The server is away: the mail stays and the page says what happened.
        $this->server->imapDown = true;
        $this->postJson("/connections/mailboxes/{$box->id}/copy")->assertOk()->assertJsonPath('data.0.status', 'failed');
        $this->assertSame(2, DB::table('mail_messages')->count());
    }

    public function test_stop_ends_a_running_copy_and_remove_takes_the_password_away(): void
    {
        foreach (range(1, 5) as $i) {
            $this->server->put($i, $this->mail('m'.$i, 'sam@far.example.test', 'M', 'x'));
        }
        $this->server->afterRead = function (int $uid) {
            if ($uid === 3) {
                $id = DB::table('connected_mailboxes')->value('id');
                $this->patchJson("/connections/mailboxes/{$id}", ['enabled' => false])->assertOk();
            }
        };
        $box = $this->connect();
        $this->assertSame(2, DB::table('mail_messages')->count(), 'Nothing more is saved after the stop.');
        $this->assertSame(MailboxCopy::STOPPED, DB::table('connected_mailboxes')->value('last_message'));
        $this->postJson("/connections/mailboxes/{$box->id}/copy")->assertStatus(409);

        // Started again, it goes on from the place it reached.
        $this->server->afterRead = null;
        $this->patchJson("/connections/mailboxes/{$box->id}", ['enabled' => true])->assertOk();
        $this->postJson("/connections/mailboxes/{$box->id}/copy")->assertOk()->assertJsonPath('data.0.message', '3 new messages copied.');

        // Another person cannot see, copy, stop or remove it.
        $this->actingAs($this->person('b'));
        $this->getJson('/connections/mailboxes')->assertOk()->assertJsonPath('data', []);
        $this->postJson("/connections/mailboxes/{$box->id}/copy")->assertNotFound();
        $this->patchJson("/connections/mailboxes/{$box->id}", ['enabled' => false])->assertNotFound();
        $this->deleteJson("/connections/mailboxes/{$box->id}")->assertNotFound();

        $this->actingAs($this->u);
        $this->assertSame(2, DB::table('user_secrets')->count());
        $this->deleteJson("/connections/mailboxes/{$box->id}", ['with_mail' => true])->assertOk()->assertJsonPath('data', []);
        $this->assertSame([0, 0, 0], [DB::table('user_secrets')->count(), DB::table('mail_messages')->count(), DB::table('outside_channels')->count()]);
    }

    public function test_a_mailbox_that_does_not_sign_in_is_not_saved(): void
    {
        $this->postJson('/connections/mailboxes', ['password' => 'wrong'] + self::FORM)->assertStatus(422)->assertJsonPath('reason', 'refused')->assertJsonPath('part', 'imap');
        $this->postJson('/connections/mailboxes', ['imap_host' => 'other.example.test'] + self::FORM)->assertStatus(422)->assertJsonPath('reason', 'unreachable');
        $this->server->smtp = 'down';
        $this->postJson('/connections/mailboxes', self::FORM)->assertStatus(422)->assertJsonPath('part', 'smtp');
        $this->postJson('/connections/mailboxes', ['address' => 'not an address'] + self::FORM)->assertStatus(422);
        $this->assertSame([0, 0], [DB::table('connected_mailboxes')->count(), DB::table('user_secrets')->count()]);

        // Reading alone is enough. A stored credential works too, and stays when the mailbox goes.
        $this->postJson('/connections/secrets', ['name' => 'My reading', 'type' => 'imap', 'value' => 'app-password-1', 'details' => ['host' => 'imap.example.test', 'port' => '993', 'username' => 'ann@mail.example.test']])->assertCreated();
        $secret = (string) DB::table('user_secrets')->value('id');
        $this->getJson('/connections/mailboxes')->assertJsonPath('credentials.imap.0.id', $secret);
        $box = $this->connect(['address' => 'ann@mail.example.test', 'imap_secret_id' => $secret]);
        $this->assertNull($box->smtp_secret_id);
        $this->postJson('/connections/mailboxes', self::FORM)->assertStatus(422);
        $this->deleteJson("/connections/mailboxes/{$box->id}")->assertOk();
        $this->assertSame(1, DB::table('user_secrets')->count());

        // A credential of another person cannot be named.
        $this->actingAs($this->person('b'));
        $this->postJson('/connections/mailboxes', ['address' => 'b@mail.example.test', 'imap_secret_id' => $secret])->assertStatus(422)->assertJsonPath('reason', 'no_credential');
    }

    public function test_a_person_without_a_node_is_reached_by_mail_from_the_conversation_list(): void
    {
        $this->contact('sam@far.example.test');
        $this->server->put(1, $this->mail('hello', 'Sam Far <sam@far.example.test>', 'Dinner', 'Friday?'), '', now()->format('d-M-Y H:i:s O'));
        $this->server->put(2, $this->mail('ad', 'shop@ads.example.test', 'Sale', 'Buy'), '', now()->format('d-M-Y H:i:s O'));
        $box = $this->connect();
        // By voice: the copy of every running mailbox of the person starts.
        $this->assertSame(1, app(\App\Services\Mailboxes\Mailboxes::class)->copyAll((string) $this->u->id));

        // Mail of a contact is a conversation. Mail of a stranger stays in the inbox only.
        $threads = OutsideThreads::for($this->u);
        $this->assertSame(['sam@far.example.test'], $threads->pluck('address')->all());
        $id = $threads[0]['id'];

        // The reply waits. Nothing leaves before the yes.
        $held = $this->postJson("/outside/threads/{$id}/reply", ['body' => "Yes.\n.\n.hidden"])->assertOk()->json('messages');
        $out = collect($held)->firstWhere('direction', 'out');
        $this->assertSame('pending', $out['status']);
        $this->artisan('mailboxes:run', ['what' => 'send'])->assertSuccessful();
        $this->assertSame([], $this->server->sent);

        $this->postJson("/outside/messages/{$out['id']}/send")->assertOk();
        $this->artisan('mailboxes:run', ['what' => 'send'])->expectsOutputToContain('Sent: 1.')->assertSuccessful();
        $this->assertCount(1, $this->server->sent);
        $sent = $this->server->sent[0];
        $this->assertSame(['ann@mail.example.test', ['sam@far.example.test']], [$sent['from'], $sent['to']]);
        $this->assertStringContainsString('In-Reply-To: <hello@far.example.test>', $sent['raw']);
        $this->assertStringContainsString('Subject: Re: Dinner', $sent['raw']);
        $this->assertStringContainsString("Yes.\r\n.\r\n.hidden", $sent['raw'], 'A line with a dot arrives whole.');
        $this->assertSame('sent', collect($this->getJson("/outside/threads/{$id}")->json('messages'))->firstWhere('direction', 'out')['status']);
        // It is sent one time.
        $this->assertSame(0, app(MailboxOut::class)->sweep());

        // The person writes first: a new conversation begins with a held message, and the answer lands in it.
        $new = $this->postJson('/outside/threads', ['kind' => 'email', 'address' => 'Kim@Far.example.test', 'body' => 'Hello Kim'])->assertOk()->json();
        $this->assertSame('kim@far.example.test', $new['thread']['address']);
        $this->postJson("/outside/messages/{$new['messages'][0]['id']}/send")->assertOk();
        $this->assertSame(1, app(MailboxOut::class)->sweep());
        $this->server->put(3, $this->mail('back', 'kim@far.example.test', 'Re: Message', 'Hi'), '', now()->addMinute()->format('d-M-Y H:i:s O'));
        app(MailboxCopy::class)->run($box);
        $this->assertSame(['Hello Kim', 'Hi'], collect($this->getJson("/outside/threads/{$new['thread']['id']}")->json('messages'))->pluck('body')->map(fn ($b) => trim($b))->sort()->values()->all());
        $this->postJson('/outside/threads', ['kind' => 'email', 'address' => 'nobody', 'body' => 'x'])->assertStatus(422);
        $this->postJson('/outside/threads', ['kind' => 'telephone', 'address' => '+15555550100', 'body' => 'x'])->assertStatus(422);
    }

    public function test_mail_of_a_google_account_is_answered_from_the_mailbox_that_sends(): void
    {
        $this->contact('sam@far.example.test');
        $box = $this->connect();
        DB::table('mail_messages')->insert(['id' => (string) Str::uuid(), 'user_id' => $this->u->id, 'account' => 'google', 'external_id' => 'g1', 'from_email' => 'sam@far.example.test', 'from_name' => 'Sam Far',
            'subject' => 'Dinner', 'body' => 'Friday?', 'received_at' => now()->subMinute(), 'created_at' => now(), 'updated_at' => now()]);
        $view = $this->postJson('/outside/channels', ['kind' => 'email', 'account' => 'google'])->assertOk()->json();
        $google = collect($view['channels'])->firstWhere('account', 'google');
        $this->assertSame([true, $box->account], [$google['sends'], $google['sends_from']]);
        $thread = collect($view['threads'])->firstWhere('address', 'sam@far.example.test');
        $view = $this->postJson("/outside/threads/{$thread['id']}/reply", ['body' => 'Yes.'])->assertOk()->json();
        $this->postJson('/outside/messages/'.collect($view['messages'])->firstWhere('direction', 'out')['id'].'/send')->assertOk();
        $this->artisan('mailboxes:run', ['what' => 'send'])->expectsOutputToContain('Sent: 1.')->assertSuccessful();
        $this->assertSame('ann@mail.example.test', $this->server->sent[0]['from']);

        // By voice: the message is read with the name of its account, and the answer goes the same way.
        DB::table('mail_messages')->insert(['id' => (string) Str::uuid(), 'user_id' => $this->u->id, 'account' => $box->account, 'external_id' => 'w1', 'from_email' => 'sam@far.example.test', 'from_name' => 'Sam Far',
            'subject' => 'Work', 'body' => 'Later.', 'is_read' => true, 'received_at' => now()->subDay(), 'created_at' => now(), 'updated_at' => now()]);
        $say = fn (string $w) => (string) app(\App\Services\Assistant\VoiceCommands::class)->handle((string) $this->u->id, $w);
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $this->u->id, 'provider' => 'google', 'config' => json_encode(['_label' => 'Family']), 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertStringContainsString('From Sam Far, in Family.', $say('read my mail'));
        $say('reply saying see you there');
        $this->assertStringContainsString('approval list', $say('send it'));
        $this->assertSame($box->account, DB::table('mail_drafts')->where('status', 'pending')->value('account'));

        // A new mail names the account it goes out from. That account becomes a channel by itself.
        DB::table('outside_channels')->delete();
        $this->postJson('/outside/threads', ['kind' => 'email', 'address' => 'new@far.example.test', 'body' => 'Hello', 'from' => $box->account])->assertOk();
        $this->assertSame($box->account, DB::table('outside_channels')->value('account'));
        $this->assertSame($box->account, DB::table('mail_drafts')->where('to_addresses', json_encode(['new@far.example.test']))->value('account'));
    }

    public function test_a_mail_whose_sender_changed_waits_until_the_person_saw_the_new_sender(): void
    {
        $box = $this->connect();
        $id = (string) Str::uuid();
        DB::table('mail_drafts')->insert(['id' => $id, 'user_id' => $this->u->id, 'account' => 'google', 'to_addresses' => json_encode(['sam@far.example.test']), 'subject' => 'Dinner', 'body' => 'Yes.', 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        $first = $this->postJson("/connections/drafts/{$id}/approve")->assertStatus(422);
        $this->assertStringContainsString('ann@mail.example.test', (string) $first->json('message'));
        $row = DB::table('mail_drafts')->where('id', $id)->first();
        $this->assertSame(['pending', $box->account], [$row->status, $row->account]);
        $this->postJson("/connections/drafts/{$id}/approve")->assertSuccessful();
        $this->assertSame('approved', DB::table('mail_drafts')->where('id', $id)->value('status'));
    }

    private function approved(object $box): object
    {
        $id = (string) Str::uuid();
        DB::table('mail_drafts')->insert(['id' => $id, 'user_id' => $this->u->id, 'account' => $box->account, 'to_addresses' => json_encode(['sam@far.example.test']),
            'subject' => 'S', 'body' => 'B', 'status' => 'approved', 'approved_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('mail_drafts')->find($id);
    }

    public function test_a_mail_that_cannot_leave_is_tried_a_few_times_and_then_goes_back_with_the_reason(): void
    {
        $box = $this->connect();
        $state = fn (object $d) => DB::table('mail_drafts')->where('id', $d->id)->value('status');

        // The server says later: five tries with a growing wait, then the person decides again.
        $this->server->smtp = 'busy';
        $d = $this->approved($box);
        $tries = fn () => count(preg_grep('/^RCPT/', $this->server->commands));
        app(MailboxOut::class)->sweep();
        app(MailboxOut::class)->sweep();
        $this->assertSame([1, 'approved'], [$tries(), $state($d)], 'It waits before the next try.');
        foreach (range(1, 6) as $i) {
            $this->travel(40)->minutes();
            app(MailboxOut::class)->sweep();
        }
        $this->assertSame([MailboxOut::MAX_TRIES, 'pending'], [$tries(), $state($d)]);
        // The mail page says why it came back.
        $this->assertStringContainsString('try later', (string) $this->getJson('/workspace/api/mail/drafts')->json('data.0.failed_note'));

        // A new yes sends it when the server is back.
        $this->server->smtp = 'ok';
        DB::table('mail_drafts')->where('id', $d->id)->update(['status' => 'approved', 'approved_at' => now()->addSecond()]);
        $this->travel(1)->minutes();
        $this->assertSame(1, app(MailboxOut::class)->sweep());

        // A no for good is not tried again.
        $this->server->smtp = 'no';
        $d = $this->approved($box);
        app(MailboxOut::class)->sweep();
        $this->assertSame('pending', $state($d));
        $this->assertStringContainsString('no such person', (string) DB::table('node_mail_log')->where('draft_id', $d->id)->value('note'));

        // No answer after the whole mail: it may have left, so it is not sent a second time by itself.
        $this->server->smtp = 'silent';
        $n = count($this->server->sent);
        $d = $this->approved($box);
        app(MailboxOut::class)->sweep();
        $this->travel(2)->hours();
        app(MailboxOut::class)->sweep();
        $this->assertSame([$n + 1, 'pending'], [count($this->server->sent), $state($d)]);
        $this->assertStringContainsString('may have gone out', (string) DB::table('node_mail_log')->where('draft_id', $d->id)->value('note'));
    }
}
