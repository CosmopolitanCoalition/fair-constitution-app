<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\AssistantTools;
use App\Services\Assistant\CommsTools;
use App\Services\Assistant\ToolCatalog;
use App\Services\Node\NodeChoices;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as SentRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Work row W-0915: draft_mail, texts and phone have handlers in AssistantTools, and each asks for
 * approval before it sends or dials.
 *
 *   - The catalog shows the three as built, of class A.
 *   - A request files an approval card that names the person and the address or number. Nothing is
 *     sent, no mail is queued and nothing is dialled before the yes.
 *   - After the yes: the mail is in the outgoing mail as approved, the text goes to the text service,
 *     the call goes to the softphone. Each runs once.
 *   - A rejected card does nothing. A name with no contact, two contacts that fit and a line that is
 *     not connected file no card.
 * Runs on the sqlite fixture connection with a minimal users table. Every outside request is faked.
 */
class AssistantCommsToolsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('users');
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->boolean('is_operator')->default(false);
            $t->string('timezone')->default('UTC');
            $t->string('locale')->nullable();
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table',
            '2026_12_03_120000_create_personal_notes_table', '2026_12_03_130000_create_assistant_conversations_and_questions',
            '2026_12_03_140000_create_user_integrations_table', '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials',
            '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_16_110000_create_assistant_refusals_table',
            '2026_12_16_120000_create_assistant_tool_switches'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // No model is connected: the phrase router maps the words to the tool.
        config(['assistant.endpoint' => null, 'assistant.model' => null]);
        Cache::flush();
        Http::fake(['https://api.twilio.com/*' => Http::response(['sid' => 'SM1'], 201), 'http://softphone.test/*' => Http::response(['ok' => true]), '*' => Http::response([], 404)]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $name): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => strtolower(str_replace(' ', '.', $name)).'@example.test', 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function contact(User $u, string $name, ?string $email, ?string $phone): void
    {
        DB::table('crm_contacts')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'name' => $name, 'email' => $email, 'phone' => $phone, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** A connected service of the person. The test values are not real accounts. */
    private function connect(User $u, string $provider, array $config): void
    {
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => $provider, 'config' => json_encode($config), 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** One tool call as the assistant makes it: the permission check, the check of the values, then the approval card. */
    private function ask(User $u, string $tool, array $args): array
    {
        $m = new \ReflectionMethod(AssistantService::class, 'runTool');

        return $m->invoke(app(AssistantService::class), (string) $u->id, $tool, $args, 'model');
    }

    /** The person decides a card on their own screen. Returns what the tool answered, or null. */
    private function decide(User $u, string $approvalId, bool $approve): ?string
    {
        return $this->actingAs($u)->postJson('/workspace/overlay/decide', ['id' => $approvalId, 'approve' => $approve])->assertOk()->json('ran');
    }

    private function sent(string $part): int
    {
        return count(Http::recorded(fn (SentRequest $r) => str_contains($r->url(), $part)));
    }

    public function test_the_catalog_shows_the_three_tools_as_built_and_each_asks_first(): void
    {
        $handlers = (new \ReflectionClassConstant(AssistantTools::class, 'HANDLERS'))->getValue();
        foreach (CommsTools::TOOLS as $id) {
            $this->assertContains($id, $handlers, $id);
            $tool = ToolCatalog::find($id);
            $this->assertSame('built', $tool['status'], $id);
            $this->assertSame('A', $tool['class'], $id);
            $this->assertFalse(ToolCatalog::preApprovable($tool), $id.' is never approved in advance');
        }
    }

    public function test_the_words_of_each_tool(): void
    {
        $this->assertSame(['to' => 'Sam Reed', 'subject' => 'Friday', 'body' => 'I will be late.'], CommsTools::words('draft_mail', 'Send an email to Sam Reed about Friday saying I will be late.'));
        $this->assertSame(['to' => 'sam@example.test', 'subject' => '', 'body' => 'See you at noon'], CommsTools::words('draft_mail', 'email sam@example.test saying See you at noon'));
        $this->assertSame(['to' => 'Sam', 'body' => 'I am on my way'], CommsTools::words('texts', 'Text Sam saying I am on my way'));
        $this->assertSame(['to' => 'Sam', 'body' => 'Back at six'], CommsTools::words('texts', 'please send a text message to Sam that says Back at six'));
        $this->assertSame(['to' => 'Sam Reed'], CommsTools::words('phone', 'Call Sam Reed.'));
        $this->assertSame(['to' => '+1 555 010 0199'], CommsTools::words('phone', 'dial +1 555 010 0199'));
        foreach ([['draft_mail', 'what is the email of Sam'], ['texts', 'read my texts'], ['texts', 'what is the context'], ['phone', 'call me'], ['phone', 'recall my notes']] as [$tool, $words]) {
            $this->assertNull(CommsTools::words($tool, $words), $words);
        }
    }

    public function test_a_mail_waits_for_the_yes_then_goes_to_the_outgoing_mail_once(): void
    {
        $ann = $this->person('Ann Lee');
        $this->contact($ann, 'Sam Reed', 'sam.reed@example.test', '+15550100199');
        $args = ['to' => 'Sam', 'subject' => 'Friday', 'body' => 'I will be late.'];
        // By default the assistant only reads the mail. Writing it is refused until the person gives the write right.
        $this->assertSame('missing-right-write', $this->ask($ann, 'draft_mail', $args)['denied']);
        app(NodeChoices::class)->put((string) $ann->id, 'stores', ['stores' => ['inbox' => ['assistant' => ['read', 'write']]]]);

        $asked = $this->ask($ann, 'draft_mail', $args);
        $this->assertSame('approval-pending', $asked['denied']);
        // The card names the contact, the address, the subject and the words.
        foreach (['to: Sam Reed', 'address: sam.reed@example.test', 'subject: Friday', 'body: I will be late.'] as $line) {
            $this->assertStringContainsString($line, (string) $asked['approval']['detail']);
        }
        $this->assertSame(0, DB::table('mail_drafts')->count(), 'Nothing is queued before the yes.');

        $ran = $this->decide($ann, $asked['approval']['id'], true);
        $this->assertSame('Your mail to Sam Reed is approved. It goes out from your outgoing mail.', $ran);
        $d = DB::table('mail_drafts')->first();
        $this->assertSame(['approved', 'node', ['sam.reed@example.test'], 'Friday', 'I will be late.'], [$d->status, $d->account, json_decode($d->to_addresses, true), $d->subject, $d->body]);
        $this->assertNotNull($d->approved_at);
        $this->assertNull(app(AssistantService::class)->runApproved((string) $ann->id, $asked['approval']['id']), 'An approved card runs once.');
        $this->assertSame(1, DB::table('mail_drafts')->count());

        // A rejected card queues nothing.
        $again = $this->ask($ann, 'draft_mail', ['to' => 'Sam', 'body' => 'Second thought']);
        $this->assertNull($this->decide($ann, $again['approval']['id'], false));
        $this->assertSame(1, DB::table('mail_drafts')->count());
    }

    public function test_a_text_is_sent_only_after_the_yes(): void
    {
        $ann = $this->person('Ann Lee');
        $this->contact($ann, 'Sam Reed', null, '+15550100199');
        $args = ['to' => 'Sam Reed', 'body' => 'I am on my way'];
        // No text service is connected: no card is filed.
        $this->assertSame('Texts are not set up. Connect a text service under Connected services.', $this->ask($ann, 'texts', $args)['text']);
        $this->assertSame(0, DB::table('assistant_approvals')->count());

        $this->connect($ann, 'texts', ['account_sid' => 'ACtest', 'from_number' => '+15550100100']);
        $asked = $this->ask($ann, 'texts', $args);
        $this->assertSame('approval-pending', $asked['denied']);
        $this->assertStringContainsString('number: +15550100199', (string) $asked['approval']['detail']);
        $this->assertSame(0, $this->sent('Messages.json'), 'Nothing is sent before the yes.');

        $this->assertSame('Text sent to Sam Reed.', $this->decide($ann, $asked['approval']['id'], true));
        $this->assertSame(1, $this->sent('Messages.json'));
        Http::assertSent(fn (SentRequest $r) => str_contains($r->url(), '/Accounts/ACtest/Messages.json') && $r['To'] === '+15550100199' && $r['From'] === '+15550100100' && $r['Body'] === 'I am on my way');

        // A rejected card sends nothing.
        $again = $this->ask($ann, 'texts', ['to' => 'Sam Reed', 'body' => 'Never mind']);
        $this->decide($ann, $again['approval']['id'], false);
        $this->assertSame(1, $this->sent('Messages.json'));
    }

    public function test_a_call_is_dialled_only_after_the_yes(): void
    {
        $ann = $this->person('Ann Lee');
        $this->contact($ann, 'Sam Reed', null, '+15550100199');
        $this->contact($ann, 'Sam Ortiz', null, '+15550100188');
        $this->connect($ann, 'phone', ['base_url' => 'http://softphone.test', 'sip_domain' => 'sip.example.test']);

        // Two contacts fit: no card.
        $this->assertSame('I found more than one: Sam Ortiz, Sam Reed. Say the full name.', $this->ask($ann, 'phone', ['to' => 'Sam'])['text']);
        // No contact fits: no card.
        $this->assertSame('I do not have a number for Bo.', $this->ask($ann, 'phone', ['to' => 'Bo'])['text']);
        $this->assertSame(0, DB::table('assistant_approvals')->count());

        $asked = $this->ask($ann, 'phone', ['to' => 'Sam Reed']);
        $this->assertSame('approval-pending', $asked['denied']);
        $this->assertStringContainsString('number: +15550100199', (string) $asked['approval']['detail']);
        $this->assertSame(0, $this->sent('/dial'), 'Nothing is dialled before the yes.');

        $this->assertSame('Calling Sam Reed.', $this->decide($ann, $asked['approval']['id'], true));
        Http::assertSent(fn (SentRequest $r) => $r->url() === 'http://softphone.test/dial' && $r['uri'] === 'sip:15550100199@sip.example.test');
        $this->assertSame(1, $this->sent('/dial'));

        // A number said as it is needs no contact.
        $number = $this->ask($ann, 'phone', ['to' => '+1 555 010 0177']);
        $this->assertStringContainsString('number: +15550100177', (string) $number['approval']['detail']);
    }

    public function test_typed_words_reach_the_tool_and_file_the_card(): void
    {
        $ann = $this->person('Ann Lee');
        $this->contact($ann, 'Sam Reed', null, '+15550100199');
        $this->connect($ann, 'texts', ['account_sid' => 'ACtest', 'from_number' => '+15550100100']);

        $reply = $this->actingAs($ann)->postJson('/node/assistant/chat', ['message' => 'Text Sam Reed saying I am on my way'])->assertOk()->json();
        $this->assertSame('texts', $reply['tool']);
        $this->assertSame('approval-pending', $reply['denied']);
        $this->assertSame(0, $this->sent('Messages.json'));
        $card = DB::table('assistant_approvals')->first();
        $this->assertSame(['to' => 'Sam Reed', 'number' => '+15550100199', 'body' => 'I am on my way'], json_decode((string) $card->tool_args, true));
    }
}
