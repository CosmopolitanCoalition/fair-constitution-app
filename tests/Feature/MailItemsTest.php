<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Integrations\MailServerCheck;
use App\Services\Mailboxes\ImapReader;
use App\Services\NodeMail\MimeReader;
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
 * W-0568: the mail page. A draft is changed and deleted by its owner, the files of a mail are opened
 * from the mailbox, and the search and the older pages reach all mail.
 * Runs on the sqlite fixture connection. The mail provider is FakeMailServer. Nothing leaves the machine.
 */
class MailItemsTest extends TestCase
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
            '2027_01_06_110000_create_node_mail_tables', '2027_01_30_100000_create_connected_mailboxes', '2027_02_01_110000_add_file_list_to_mail_messages'] as $m) {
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

    private function files(string $id, string $extra = ''): string
    {
        return "From: Sam <sam@far.example.test>\r\nSubject: Plans\r\n".($id === '' ? '' : "Message-ID: <{$id}@far.example.test>\r\n")
            ."Content-Type: multipart/mixed; boundary=b\r\n\r\n--b\r\nContent-Type: text/plain\r\n\r\nSee the files\r\n"
            ."--b\r\nContent-Type: text/html\r\nContent-Disposition: attachment; filename=\"page.html\"\r\n\r\n<script>1</script>\r\n"
            ."--b\r\nContent-Type: application/pdf\r\nContent-Disposition: attachment; filename*=UTF-8''gr%C3%BCn%20plan.pdf\r\nContent-Transfer-Encoding: base64\r\n\r\n".base64_encode('PDF-BYTES')."\r\n{$extra}--b--\r\n";
    }

    public function test_the_files_of_a_mail_are_listed_and_opened_from_the_mailbox_read_only(): void
    {
        $this->server->put(3, $this->files('one'));
        $this->connect();
        $mail = DB::table('mail_messages')->first();
        // The list is known from the copy, so the mailbox is not asked.
        $this->server->commands = [];
        $this->getJson("/connections/mail/{$mail->id}/files")->assertOk()->assertJsonPath('known', true)->assertJsonCount(2, 'files')
            ->assertJsonPath('files.0.name', 'page.html')->assertJsonPath('files.1.name', 'grün plan.pdf')->assertJsonPath('files.1.bytes', 9);
        $this->assertSame([], $this->server->commands);

        $pdf = $this->get("/connections/mail/{$mail->id}/files/1")->assertOk();
        $this->assertSame('PDF-BYTES', $pdf->streamedContent());
        // A page inside a mail is a download. It never runs on this address.
        $page = $this->get("/connections/mail/{$mail->id}/files/0")->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('application/octet-stream', (string) $page->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment', (string) $page->headers->get('Content-Disposition'));
        $this->get("/connections/mail/{$mail->id}/files/7")->assertNotFound();
        $this->assertSame([], preg_grep('/STORE|SELECT|EXPUNGE|BODY\[/', $this->server->commands), 'Nothing changes at the provider.');

        // Another person, and nobody, get nothing.
        $this->actingAs($this->person('b'));
        $this->getJson("/connections/mail/{$mail->id}/files")->assertNotFound();
        $this->get("/connections/mail/{$mail->id}/files/1")->assertNotFound();
    }

    public function test_a_mail_that_was_copied_before_is_asked_for_and_a_mail_that_is_gone_says_so(): void
    {
        $this->server->put(3, $this->files('one'));
        $this->server->put(4, $this->files(''));
        $this->connect();
        DB::table('mail_messages')->update(['files' => null]);
        [$named, $placed] = [DB::table('mail_messages')->where('external_id', 'one@far.example.test')->first(), DB::table('mail_messages')->where('external_id', 'uid:7:4')->first()];
        foreach ([$named, $placed] as $mail) {
            $this->getJson("/connections/mail/{$mail->id}/files")->assertOk()->assertJson(['known' => false, 'files' => []]);
            $this->getJson("/connections/mail/{$mail->id}/files?ask=1")->assertOk()->assertJsonPath('known', true)->assertJsonCount(2, 'files');
            $this->getJson("/connections/mail/{$mail->id}/files")->assertOk()->assertJsonPath('known', true);
        }
        // The provider numbered its inbox anew: the place names another mail now, so nothing is given.
        $this->server->validity = 8;
        $this->getJson("/connections/mail/{$placed->id}/files/1")->assertStatus(422)->assertJsonPath('message', 'The mailbox does not hold this mail any more.');
        unset($this->server->inbox[3]);
        $this->getJson("/connections/mail/{$named->id}/files/1")->assertStatus(422);
        // The id of a mail is the sender's text. It never becomes a second command.
        $this->server->commands = [];
        DB::table('mail_messages')->where('id', $named->id)->update(['external_id' => "x\"\r\na9 DELETE INBOX"]);
        $this->getJson("/connections/mail/{$named->id}/files/1")->assertStatus(422);
        $this->assertSame([], preg_grep('/DELETE|SEARCH/', $this->server->commands));
        $this->server->imapDown = true;
        $this->getJson("/connections/mail/{$placed->id}/files/1")->assertStatus(422);
    }

    public function test_a_mail_over_the_limit_is_never_given_on_cut(): void
    {
        $this->assertGreaterThan(ImapReader::MAX_BYTES, ImapReader::MAX_WHOLE);
        $this->server->put(3, $this->files('one'));
        $this->connect();
        $this->server->put(3, $this->files('one', str_repeat('x', ImapReader::MAX_WHOLE)));
        $id = DB::table('mail_messages')->value('id');
        $this->getJson("/connections/mail/{$id}/files/1")->assertStatus(422)->assertJsonPath('message', 'This mail is too large to open here. Open it in your mail program.');
    }

    public function test_the_owner_changes_and_deletes_a_draft_until_it_is_approved(): void
    {
        $make = fn () => (string) $this->postJson('/workspace/api/mail/drafts', ['to_addresses' => ['sam@far.example.test'], 'subject' => 'Hi', 'body' => 'Text', 'account' => 'work'])->assertCreated()->json('data.id');
        $id = $make();
        DB::table('mail_drafts')->where('id', $id)->update(['status' => 'pending']);
        $new = ['to_addresses' => ['jo@far.example.test'], 'subject' => 'Hello', 'body' => 'Other text'];
        // The change needs a new yes, whatever was asked for before.
        $this->patchJson("/connections/drafts/{$id}", $new)->assertOk()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.subject', 'Hello')->assertJsonPath('data.account', 'work');
        $this->patchJson("/connections/drafts/{$id}", ['to_addresses' => ['not one']] + $new)->assertStatus(422);

        $this->actingAs($this->person('b'));
        $this->patchJson("/connections/drafts/{$id}", $new)->assertNotFound();
        $this->deleteJson("/connections/drafts/{$id}")->assertNotFound();
        $this->actingAs($this->u);

        foreach (['approved', 'sending', 'sent'] as $status) {
            DB::table('mail_drafts')->where('id', $id)->update(['status' => $status]);
            $this->patchJson("/connections/drafts/{$id}", $new)->assertStatus(409);
            $this->deleteJson("/connections/drafts/{$id}")->assertStatus(409);
        }
        $other = $make();
        $this->deleteJson("/connections/drafts/{$other}")->assertNoContent();
        $this->assertSame([$id], DB::table('mail_drafts')->pluck('id')->all());
    }

    public function test_the_draft_of_a_conversation_stays_in_step_with_the_conversation(): void
    {
        $this->connect();
        $threads = app(OutsideThreads::class);
        $thread = $threads->open((string) $this->u->id, 'email', 'sam@far.example.test');
        $this->postJson("/outside/threads/{$thread->id}/reply", ['body' => 'First words'])->assertOk();
        $held = DB::table('outside_messages')->where('direction', 'out')->first();
        $this->assertNotNull($held->mail_draft_id);
        $this->patchJson("/connections/drafts/{$held->mail_draft_id}", ['to_addresses' => ['jo@far.example.test'], 'subject' => 'S', 'body' => 'B'])->assertStatus(422);
        $this->patchJson("/connections/drafts/{$held->mail_draft_id}", ['to_addresses' => ['sam@far.example.test'], 'subject' => 'S', 'body' => 'Second words'])->assertOk()->assertJsonPath('data.status', 'pending');
        $this->assertSame(['Second words', 'S'], array_values((array) DB::table('outside_messages')->where('id', $held->id)->first(['body', 'subject'])));
        $this->deleteJson("/connections/drafts/{$held->mail_draft_id}")->assertNoContent();
        $this->assertSame(0, DB::table('outside_messages')->whereIn('status', ['pending', 'approved'])->count(), 'Nothing waits in the conversation for a mail that is gone.');
        $this->assertSame([], $this->server->sent);
    }

    public function test_the_search_reads_all_mail_and_the_older_pages_miss_nothing(): void
    {
        $at = now()->startOfMinute();
        foreach (range(1, 7) as $i) {
            // Three of them came in the same second.
            DB::table('mail_messages')->insert(['id' => (string) Str::uuid(), 'user_id' => $this->u->id, 'account' => 'work', 'external_id' => "e{$i}", 'from_name' => $i === 1 ? 'Joana Dias' : 'Sam', 'from_email' => 's@far.example.test',
                'subject' => "Mail {$i}", 'body' => $i === 1 ? 'The key is under the 50% pot' : 'x', 'preview' => '', 'received_at' => $i < 4 ? $at->copy()->subHour() : $at->copy()->subMinutes($i), 'created_at' => now(), 'updated_at' => now()]);
        }
        $seen = [];
        $next = null;
        do {
            $r = $this->getJson('/workspace/api/mail/messages?limit=2'.($next ? '&before='.urlencode($next) : ''))->assertOk();
            $seen = array_merge($seen, array_column($r->json('data'), 'subject'));
            $next = $r->json('next');
        } while ($next !== null && count($seen) < 20);
        $this->assertCount(7, $seen);
        $this->assertCount(7, array_unique($seen));
        $this->assertSame('Mail 4', $seen[0]);

        $find = fn (string $q) => array_column($this->getJson('/workspace/api/mail/messages?limit=2&q='.urlencode($q))->assertOk()->json('data'), 'subject');
        // The oldest mail is found by a word of its text, although it is not on the first page.
        $this->assertSame(['Mail 1'], $find('UNDER joana'));
        $this->assertSame(['Mail 1'], $find('50%'));
        $this->assertSame([], $find('51%'));
        $this->assertSame([], $find('_'), 'A sign of the search language is an ordinary letter.');
        $this->getJson('/workspace/api/mail/messages?before=nonsense')->assertStatus(422);
        $this->actingAs($this->person('b'));
        $this->assertSame([], $find('joana'));
    }

    public function test_a_long_or_foreign_file_name_is_read_in_every_written_form(): void
    {
        $name = fn (string $disposition) => app(MimeReader::class)->read("Content-Type: multipart/mixed; boundary=b\r\n\r\n--b\r\nContent-Type: application/pdf\r\nContent-Disposition: attachment; {$disposition}\r\n\r\nA\r\n--b--\r\n")['files'][0]['name'];
        $this->assertSame('naïve.pdf', $name("filename=\"x.pdf\"; filename*=UTF-8''na%C3%AFve.pdf"));
        $this->assertSame('naïve.pdf', $name("filename*=iso-8859-1'en'na%EFve.pdf"));
        $this->assertSame('a long name.pdf', $name("filename*1*=%20name.pdf; filename*0*=UTF-8''a%20long"));
        $this->assertSame('one two.pdf', $name('filename*0="one "; filename*1="two.pdf"'));
        $this->assertSame('100%25.pdf', $name('filename="100%25.pdf"'));
    }
}
