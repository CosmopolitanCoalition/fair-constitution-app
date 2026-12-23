<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Services\Assistant\VoiceCommands;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Mail read aloud by spoken command: the place in the unread list, the read and flag marks,
 * a dictated reply that waits in the approval list, and the wall between two people's mail.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class MailAloudTest extends TestCase
{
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
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
        Http::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function person(string $email): string
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** One stored message. Returns its id. */
    private function letter(string $uid, string $from, string $subject, string $at, bool $read = false, ?string $body = null): string
    {
        $id = (string) Str::uuid();
        DB::table('mail_messages')->insert([
            'id' => $id, 'user_id' => $uid, 'account' => 'test', 'external_id' => 'x-'.$id, 'from_name' => $from, 'from_email' => strtolower($from).'@example.test',
            'subject' => $subject, 'preview' => $body ?? 'Words about '.$subject, 'body' => $body, 'received_at' => $at, 'is_read' => $read, 'is_flagged' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function say(string $uid, string $words): ?string
    {
        return app(VoiceCommands::class)->handle($uid, $words, 'UTC');
    }

    public function test_reading_keeps_a_place_in_the_unread_list(): void
    {
        $a = $this->person('a@example.test');
        $this->letter($a, 'Ann', 'Oldest', '2027-03-01 08:00:00');
        $this->letter($a, 'Bea', 'Middle', '2027-03-02 08:00:00', false, '<p>Hello&nbsp;there. Lunch on <b>Friday</b>?</p>');
        $this->letter($a, 'Cara', 'Newest', '2027-03-03 08:00:00');
        $this->letter($a, 'Dee', 'Already read', '2027-03-04 08:00:00', true);

        $first = $this->say($a, 'Read my mail.');
        $this->assertStringContainsString('3 unread messages', $first);
        $this->assertStringContainsString('From Cara. Newest. Words about Newest', $first);

        $second = $this->say($a, 'Read the next one');
        $this->assertStringStartsWith('From Bea. Middle. ', $second);
        $this->assertStringContainsString('Lunch on Friday?', $second, 'Markup is taken out of the words.');
        $this->assertStringNotContainsString('<', $second);
        $this->assertSame($second, $this->say($a, 'read it again'));

        $this->assertStringStartsWith('From Ann. Oldest. ', $this->say($a, 'read the next one'));
        $this->assertSame('That was the last unread message.', $this->say($a, 'read the next one'));
        $this->assertSame(3, DB::table('mail_messages')->where('user_id', $a)->where('is_read', false)->count(), 'Reading aloud marks nothing.');
    }

    /** W-0568: "get my new mail" starts a copy of the connected mailboxes. */
    public function test_getting_new_mail_starts_a_copy_of_each_running_mailbox(): void
    {
        foreach (['2026_12_12_140000_owned_credentials', '2027_01_30_100000_create_connected_mailboxes'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        \Illuminate\Support\Facades\Queue::fake();
        $a = $this->person('a@example.test');
        $this->assertSame('You have no connected mailbox. Connect one on the mail page.', $this->say($a, 'Get my new mail'));
        foreach (['one' => true, 'two' => false] as $name => $on) {
            DB::table('connected_mailboxes')->insert(['id' => (string) Str::uuid(), 'user_id' => $a, 'account' => 'mailbox.'.$name, 'name' => $name, 'address' => $name.'@mail.example.test',
                'imap_secret_id' => (string) Str::uuid(), 'enabled' => $on, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->assertStringStartsWith('I am getting your new mail.', $this->say($a, 'Check for new mail'));
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\CopyMailbox::class, 1);
    }

    public function test_getting_new_mail_copies_a_signed_in_google_account_too(): void
    {
        \Illuminate\Support\Facades\Bus::fake();
        $a = $this->person('ann@example.test');
        foreach (['google' => 'tok', 'google.family' => 'tok', 'microsoft' => null, 'media' => 'tok'] as $provider => $token) {
            DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $a, 'provider' => $provider, 'config' => json_encode(array_filter(['_token_id' => $token])), 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->assertStringContainsString('getting your new mail', (string) $this->say($a, 'get my new mail'));
        \Illuminate\Support\Facades\Bus::assertDispatchedTimes(\App\Jobs\CopyAccount::class, 2);
    }

    public function test_mark_it_read_and_flag_it_act_on_the_message_just_read(): void
    {
        $a = $this->person('a@example.test');
        $old = $this->letter($a, 'Ann', 'Older', '2027-03-01 08:00:00');
        $new = $this->letter($a, 'Bea', 'Newer', '2027-03-02 08:00:00');

        $this->assertSame('Say read my mail first.', $this->say($a, 'mark it read'));
        $this->say($a, 'read my mail');
        $this->assertSame('Marked as read.', $this->say($a, 'Mark it as read.'));
        $this->assertSame('Flagged.', $this->say($a, 'flag it'));
        $row = DB::table('mail_messages')->find($new);
        $this->assertTrue((bool) $row->is_read);
        $this->assertTrue((bool) $row->is_flagged);
        $other = DB::table('mail_messages')->find($old);
        $this->assertFalse((bool) $other->is_read);
        $this->assertFalse((bool) $other->is_flagged);

        $this->assertStringContainsString('1 unread message. From Ann.', $this->say($a, 'read my mail'));
        $this->assertSame('Flag removed.', $this->say($a, 'unflag it'), 'The place moved to the older message, which had no flag.');
        $this->assertTrue((bool) DB::table('mail_messages')->where('id', $new)->value('is_flagged'));
    }

    public function test_a_dictated_reply_waits_in_the_approval_list_and_is_not_sent(): void
    {
        $a = $this->person('a@example.test');
        $id = $this->letter($a, 'Bea', 'Lunch', '2027-03-02 08:00:00');
        $this->say($a, 'read my mail');

        $this->assertSame('What should the reply say?', $this->say($a, 'Reply.'));
        $back = $this->say($a, 'I will be there at noon.');
        $this->assertStringContainsString('Your reply to Bea says: I will be there at noon.', $back);
        $this->assertSame(0, DB::table('mail_drafts')->count(), 'Nothing is filed before "send it".');
        $this->assertStringContainsString('I will be there at noon.', $this->say($a, 'read it back'));

        $this->assertStringContainsString('approval list', $this->say($a, 'Send it.'));
        $d = DB::table('mail_drafts')->where('user_id', $a)->first();
        $this->assertSame('pending', $d->status);
        $this->assertSame(['bea@example.test'], json_decode($d->to_addresses, true));
        $this->assertSame('Re: Lunch', $d->subject);
        $this->assertSame('I will be there at noon.', $d->body);
        $this->assertSame('x-'.$id, $d->in_reply_to);
        $this->assertNull($d->approved_at);
        $this->assertNull($d->sent_at);
        Http::assertNothingSent();

        // A reply given in one breath is read back the same way, and "cancel" drops it.
        $this->assertStringContainsString('says: no thanks.', $this->say($a, 'Reply saying no thanks'));
        $this->assertSame('Reply dropped. Nothing was sent.', $this->say($a, 'cancel'));
        $this->assertNull($this->say($a, 'send it'), 'With no reply waiting, "send it" is not a mail command.');
        $this->assertSame(1, DB::table('mail_drafts')->count());

        // The read-back asks a question. A plain no drops the reply, and a plain yes files it.
        $this->say($a, 'reply with see you then');
        $this->assertSame('Reply dropped. Nothing was sent.', $this->say($a, 'No.'));
        $this->assertSame(1, DB::table('mail_drafts')->count());
        $this->say($a, 'reply with see you then');
        $this->assertStringContainsString('approval list', $this->say($a, 'Yes.'));
        $this->assertSame(2, DB::table('mail_drafts')->where('status', 'pending')->count());
        Http::assertNothingSent();
    }

    public function test_another_persons_mail_is_never_read_marked_or_answered(): void
    {
        $a = $this->person('a@example.test');
        $b = $this->person('b@example.test');
        $theirs = $this->letter($b, 'Zed', 'Private', '2027-03-02 08:00:00');

        $this->assertSame('You have no unread mail.', $this->say($a, 'read my mail'));
        $this->assertSame('That was the last unread message.', $this->say($a, 'read the next one'));
        $this->assertSame('You have no mail.', $this->say($a, 'read my newest mail'));

        // Even a place in the list that points at the other person's message reaches nothing.
        Cache::put('jarvis:mail:'.$a, ['id' => $theirs, 'at' => '2027-03-02 08:00:00'], 600);
        foreach (['read it again', 'mark it read', 'flag it', 'reply hello'] as $words) {
            $this->assertSame('Say read my mail first.', $this->say($a, $words), $words);
        }
        Cache::put('jarvis:reply:'.$a, ['mail' => $theirs, 'body' => 'Hello'], 600);
        $this->assertSame('That message is gone. Nothing was sent.', $this->say($a, 'send it'));

        $row = DB::table('mail_messages')->find($theirs);
        $this->assertFalse((bool) $row->is_read);
        $this->assertFalse((bool) $row->is_flagged);
        $this->assertSame(0, DB::table('mail_drafts')->count());
    }

    public function test_a_contact_line_and_tomorrow_are_said_from_the_persons_own_rows(): void
    {
        $a = $this->person('a@example.test');
        $b = $this->person('b@example.test');
        $contact = fn (string $uid, string $name, ?string $phone, ?string $email) => DB::table('crm_contacts')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $uid, 'name' => $name, 'phone' => $phone, 'email' => $email, 'created_at' => now(), 'updated_at' => now()]);
        $contact($a, 'Ann Lee', '+15550100', 'ann@example.test');
        $contact($a, 'Bob Ray', null, null);
        $contact($b, 'Ann Other', '+15550199', 'other@example.test');

        $this->assertSame("Ann Lee's number is plus 1 5 5 5 0 1 0 0.", $this->say($a, "What is Ann's number?"));
        $this->assertSame("Ann Lee's email is ann@example.test.", $this->say($a, "what's ann lee's email address"));
        $this->assertSame('Bob Ray has no phone number saved.', $this->say($a, 'what is bob rays phone number'));
        $this->assertSame('I have no contact called zed.', $this->say($a, 'what is zeds number'));
        $this->assertNull($this->say($a, 'what is the best phone'), 'A general question goes on to the assistant.');

        Carbon::setTestNow('2027-03-04 15:00:00');
        $event = function (string $uid, string $title, string $at): void {
            $cal = (string) Str::uuid();
            DB::table('personal_calendars')->insert(['id' => $cal, 'user_id' => $uid, 'name' => 'Calendar', 'source' => 'native', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('personal_events')->insert(['id' => (string) Str::uuid(), 'user_id' => $uid, 'calendar_id' => $cal, 'title' => $title,
                'starts_at' => $at, 'ends_at' => $at, 'status' => 'confirmed', 'created_at' => now(), 'updated_at' => now()]);
        };
        $this->assertSame('Nothing is on your calendar tomorrow.', $this->say($a, 'what is on tomorrow'));
        $event($a, 'Lunch', '2027-03-05 12:00:00');
        $event($a, 'Later this week', '2027-03-06 12:00:00');
        $event($b, 'Not mine', '2027-03-05 09:00:00');
        $this->assertSame('Tomorrow you have 1 thing: Lunch at 12:00 PM.', $this->say($a, "What's on tomorrow?"));
    }
}
