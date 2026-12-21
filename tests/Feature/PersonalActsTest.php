<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\PersonalActs;
use App\Services\Assistant\ToolCatalog;
use App\Services\Household\Households;
use App\Services\Messages\DirectMessages;
use App\Services\Messages\MessagePrivacy;
use App\Services\Notifications\NotificationSettings;
use App\Support\ThemeChoice;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0600 - the personal tools of the assistant: household invite, message, post, setting and home device.
 * Each tool files an approval request first and acts only after the person approves it, through the
 * service the page uses. A request that is rejected does nothing. A setting outside the fixed list is
 * refused. A household, a conversation or a device of another person cannot be named.
 * Runs on the sqlite fixture connection with a minimal users table. Every outside request is faked.
 */
class PersonalActsTest extends TestCase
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
        foreach (['2026_09_14_120000_user_media_prefs', '2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table',
            '2026_12_03_120000_create_personal_notes_table', '2026_12_03_130000_create_assistant_conversations_and_questions',
            '2026_12_03_140000_create_user_integrations_table', '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials',
            '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_16_110000_create_assistant_refusals_table',
            '2026_12_16_120000_create_assistant_tool_switches', '2026_12_18_140000_create_feed_posts', '2026_12_19_100000_create_direct_messages',
            '2026_12_19_120000_phone_app_notifications'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The notification settings remember whether their table exists. This fixture has just made it.
        NotificationSettings::reset();
        config([
            // No model is connected: the phrase router maps the words to the tool.
            'assistant.endpoint' => null, 'assistant.model' => null,
            // This node runs no Matrix, so a conversation is sealed storage on the node.
            'matrix.appservice.as_token' => null, 'matrix.appservice.hs_token' => null, 'messages.encryption' => 'sealed', 'messages.group_max' => 50,
        ]);
        Cache::flush();
        Http::fake(['http://192.168.50.9/*' => Http::response(['was_on' => false]), '*' => Http::response([], 404)]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $name): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => strtolower(str_replace(' ', '.', $name)).'@example.test', 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** One tool call as the assistant makes it: the permission check, the check of the values, then the approval request. */
    private function ask(User $u, string $tool, array $args): array
    {
        $m = new \ReflectionMethod(AssistantService::class, 'runTool');

        return $m->invoke(app(AssistantService::class), (string) $u->id, $tool, $args, 'model');
    }

    /** The person decides a request on their own screen. Returns what the tool answered, or null. */
    private function decide(User $u, string $approvalId, bool $approve): ?string
    {
        return $this->actingAs($u)->postJson('/workspace/overlay/decide', ['id' => $approvalId, 'approve' => $approve])->assertOk()->json('ran');
    }

    /** The one request of a person that waits for their answer: its id and its text. */
    private function card(User $u): object
    {
        $waiting = DB::table('assistant_approvals')->where('user_id', $u->id)->where('status', 'pending')->get();
        $this->assertCount(1, $waiting, 'One request waits.');

        return $waiting[0];
    }

    /** The person types words in the drawer. No model is connected, so the phrase router reads them. Returns the reply. */
    private function says(User $u, string $words): array
    {
        return $this->actingAs($u)->postJson('/node/assistant/chat', ['message' => $words])->assertOk()->json();
    }

    private function filed(User $u): int
    {
        return DB::table('assistant_approvals')->where('user_id', $u->id)->count();
    }

    /** A conversation of two people of this node, as the message service stores it. */
    private function conversation(User $a, string $aLabel, User $b, string $bLabel): string
    {
        $id = (string) Str::uuid();
        $pair = [(string) $a->id, (string) $b->id];
        sort($pair);
        DB::table('dm_conversations')->insert(['id' => $id, 'kind' => 'direct', 'direct_key' => 'u:'.implode(':', $pair), 'created_by' => $a->id,
            'mode' => MessagePrivacy::SEALED, 'last_seq' => 0, 'last_activity_ms' => 1, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[$a, $aLabel, 'owner'], [$b, $bLabel, 'member']] as [$who, $label, $role]) {
            DB::table('dm_members')->insert(['id' => (string) Str::uuid(), 'conversation_id' => $id, 'user_id' => $who->id, 'label' => $label, 'role' => $role,
                'last_read_seq' => 0, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $id;
    }

    /** A switch the person connected, under the name they gave it. */
    private function device(User $u, string $label): void
    {
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => 'shelly',
            'config' => json_encode(['host' => '192.168.50.9', '_label' => $label]), 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_each_tool_is_built_and_asks_first(): void
    {
        foreach (PersonalActs::TOOLS as $id) {
            $tool = ToolCatalog::find($id);
            $this->assertNotNull($tool, $id);
            $this->assertSame('built', $tool['status'], $id);
            $this->assertTrue($tool['needs_approval'], "{$id} asks for approval first.");
        }
    }

    public function test_a_household_invite_waits_for_approval_and_only_the_head_of_that_household_can_name_it(): void
    {
        $ann = $this->person('Ann');
        $bo = $this->person('Bo');
        $cy = $this->person('Cy');
        $home = app(Households::class)->home((string) $ann->id);
        $other = app(Households::class)->create((string) $cy->id, 'Cy place');
        $args = ['email' => $bo->email, 'role' => 'adult', 'household' => (string) $home->name];

        // A request with a value missing files nothing.
        $this->assertNull($this->ask($ann, 'pac_invite', ['email' => $bo->email, 'role' => 'adult'])['denied']);
        $this->assertNull($this->ask($ann, 'pac_invite', ['email' => 'not an address', 'role' => 'adult', 'household' => (string) $home->name])['denied']);
        // The household of another person cannot be named.
        $no = $this->ask($ann, 'pac_invite', ['email' => $bo->email, 'role' => 'adult', 'household' => (string) $other->name]);
        $this->assertNull($no['denied']);
        $this->assertStringContainsString('not the head of a household with that name', $no['text']);
        $this->assertSame(0, $this->filed($ann));

        // The complete request is filed, and nothing is invited yet.
        $this->assertSame('approval-pending', $this->ask($ann, 'pac_invite', $args)['denied']);
        $card = $this->card($ann);
        $this->assertStringContainsString('email: '.$bo->email, $card->detail);
        $this->assertStringContainsString('household: '.$home->name, $card->detail);
        $this->assertStringContainsString('role: adult', $card->detail);
        $this->assertSame(0, DB::table('household_members')->where('user_id', $bo->id)->count());

        // A rejected request invites nobody.
        $this->assertNull($this->decide($ann, (string) $card->id, false));
        $this->assertSame(0, DB::table('household_members')->where('user_id', $bo->id)->count());

        // An approved request invites through the household service.
        $this->ask($ann, 'pac_invite', $args);
        $ran = $this->decide($ann, (string) $this->card($ann)->id, true);
        $this->assertStringContainsString('Invited '.$bo->email, (string) $ran);
        $row = DB::table('household_members')->where('user_id', $bo->id)->first();
        $this->assertSame('invited', $row->status);
        $this->assertSame((string) $home->id, (string) $row->household_id);
        $this->assertSame(0, DB::table('household_members')->where('household_id', $other->id)->where('user_id', $bo->id)->count());
    }

    public function test_a_message_names_one_of_my_own_conversations_and_is_sent_only_after_approval(): void
    {
        $ann = $this->person('Ann');
        $bo = $this->person('Bo Lee');
        $cy = $this->person('Cy');
        $dee = $this->person('Dee');
        $mine = $this->conversation($ann, 'Ann', $bo, 'Bo Lee');
        $theirs = $this->conversation($cy, 'Cy', $dee, 'Dee');

        // A part of a name is answered with the full name. Nothing is filed.
        $part = $this->ask($ann, 'pac_message', ['to' => 'Bo', 'text' => 'I am on my way.']);
        $this->assertNull($part['denied']);
        $this->assertStringContainsString('I found Bo Lee', $part['text']);
        // An unknown name, and a person who is only in a conversation of other people, are not found.
        foreach (['Zed', 'Dee'] as $name) {
            $this->assertStringContainsString('I do not find', $this->ask($ann, 'pac_message', ['to' => $name, 'text' => 'Hello'])['text']);
        }
        // A name that fits a conversation and a contact asks which one.
        DB::table('crm_contacts')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'name' => 'Bo Lang', 'email' => 'bo.lang@example.test', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertStringContainsString('Which one do you mean', $this->ask($ann, 'pac_message', ['to' => 'Bo', 'text' => 'Hello'])['text']);
        // A text longer than the card shows in full is refused.
        $this->assertStringContainsString('too long', $this->ask($ann, 'pac_message', ['to' => 'Bo Lee', 'text' => str_repeat('a', PersonalActs::MAX_TEXT + 1)])['text']);
        $this->assertSame(0, $this->filed($ann));

        // The card shows the receiver and the full text. Nothing is sent yet.
        $this->assertSame('approval-pending', $this->ask($ann, 'pac_message', ['to' => 'Bo Lee', 'text' => 'I am on my way.'])['denied']);
        $card = $this->card($ann);
        $this->assertStringContainsString('to: Bo Lee', $card->detail);
        $this->assertStringContainsString('text: I am on my way.', $card->detail);
        $this->assertSame(0, DB::table('dm_messages')->count());

        // A rejected request sends nothing.
        $this->assertNull($this->decide($ann, (string) $card->id, false));
        $this->assertSame(0, DB::table('dm_messages')->count());

        // The words of the person give the same request, with the full name on the card.
        $said = $this->says($ann, 'Send a message to bo lee: See you at 6, by the gate.');
        $this->assertSame('pac_message', $said['tool']);
        $this->assertSame('approval-pending', $said['denied']);
        $this->assertStringContainsString('to: Bo Lee', (string) $said['approval']['detail']);
        $this->assertStringContainsString('text: See you at 6, by the gate.', (string) $said['approval']['detail']);

        // The approved request sends through the message service, into the person's own conversation.
        $this->assertSame('Sent to Bo Lee.', $this->decide($ann, (string) $said['approval']['id'], true));
        $this->assertSame(1, DB::table('dm_messages')->where('conversation_id', $mine)->where('sender_user_id', $ann->id)->count());
        $this->assertSame(0, DB::table('dm_messages')->where('conversation_id', $theirs)->count());
        $thread = app(DirectMessages::class)->thread($bo, $mine);
        $this->assertSame('See you at 6, by the gate.', $thread['messages'][0]['body']);
    }

    public function test_a_post_names_an_audience_i_can_post_to_and_is_written_only_after_approval(): void
    {
        $ann = $this->person('Ann');
        $cy = $this->person('Cy');
        $home = app(Households::class)->home((string) $ann->id);
        $other = app(Households::class)->create((string) $cy->id, 'Cy place');
        $audience = 'Household: '.$home->name;

        // No audience, and the household of another person, file nothing.
        $this->assertStringContainsString('Who reads this post', $this->ask($ann, 'pac_post', ['text' => 'Dinner is at seven.'])['text']);
        $this->assertStringContainsString('You cannot post to that audience', $this->ask($ann, 'pac_post', ['audience' => 'Household: '.$other->name, 'text' => 'Dinner is at seven.'])['text']);
        $this->assertSame(0, $this->filed($ann));

        $this->assertSame('approval-pending', $this->ask($ann, 'pac_post', ['audience' => $audience, 'text' => 'Dinner is at seven.'])['denied']);
        $card = $this->card($ann);
        $this->assertStringContainsString('audience: '.$audience, $card->detail);
        $this->assertStringContainsString('text: Dinner is at seven.', $card->detail);
        $this->assertSame(0, DB::table('feed_posts')->count());
        $this->assertNull($this->decide($ann, (string) $card->id, false));
        $this->assertSame(0, DB::table('feed_posts')->count(), 'A rejected request writes no post.');

        $this->ask($ann, 'pac_post', ['audience' => $audience, 'text' => 'Dinner is at eight.']);
        $this->assertStringContainsString('Posted', (string) $this->decide($ann, (string) $this->card($ann)->id, true));
        $post = DB::table('feed_posts')->first();
        $this->assertSame(1, DB::table('feed_posts')->count());
        $this->assertSame([(string) $ann->id, 'household', (string) $home->id, 'Dinner is at eight.'], [(string) $post->author_id, $post->scope, (string) $post->scope_ref, $post->body]);
    }

    public function test_a_setting_from_the_list_changes_after_approval_and_any_other_setting_is_refused(): void
    {
        $ann = $this->person('Ann');

        // A setting outside the list is refused, and nothing is filed.
        foreach (['password', 'two factor', 'passkeys', 'sharing', 'api key', 'email'] as $setting) {
            $no = $this->ask($ann, 'pac_setting', ['setting' => $setting, 'value' => 'on']);
            $this->assertNull($no['denied'], $setting);
            $this->assertStringContainsString('I do not change that setting', $no['text'], $setting);
        }
        // A value that does not fit the setting is refused.
        $this->assertStringContainsString('light, dark or device', $this->ask($ann, 'pac_setting', ['setting' => 'theme', 'value' => 'purple'])['text']);
        $this->assertSame(0, $this->filed($ann));

        $this->assertSame('approval-pending', $this->ask($ann, 'pac_setting', ['setting' => 'theme', 'value' => 'dark'])['denied']);
        $card = $this->card($ann);
        $this->assertStringContainsString('setting: theme', $card->detail);
        $this->assertStringContainsString('value: dark', $card->detail);
        $this->assertSame(ThemeChoice::DEVICE, ThemeChoice::for((string) $ann->id), 'Nothing changes before the approval.');
        $this->assertNull($this->decide($ann, (string) $card->id, false));
        $this->assertSame(ThemeChoice::DEVICE, ThemeChoice::for((string) $ann->id), 'A rejected request changes nothing.');

        $this->ask($ann, 'pac_setting', ['setting' => 'theme', 'value' => 'light']);
        $this->assertSame('Changed theme to light.', $this->decide($ann, (string) $this->card($ann)->id, true));
        $this->assertSame(ThemeChoice::LIGHT, ThemeChoice::for((string) $ann->id));

        // A notification choice is saved through the notification settings.
        $this->ask($ann, 'pac_setting', ['setting' => 'message notifications', 'value' => 'off']);
        $this->decide($ann, (string) $this->card($ann)->id, true);
        $this->assertFalse(app(NotificationSettings::class)->of((string) $ann->id)['messages']);
        $this->assertTrue(app(NotificationSettings::class)->of((string) $ann->id)['calls']);

        // The words of a person are read into the same names.
        $this->assertSame('time zone', PersonalActs::settingKey('my timezone'));
        $this->assertSame('Europe/Paris', PersonalActs::settingValue('time zone', 'europe/paris'));
        $this->assertSame('22:30', PersonalActs::settingValue('quiet hours start', '22:30'));
        $this->assertNull(PersonalActs::settingKey('recovery codes'));

        // A value the tool does not know is dropped, so the card shows no line that the act does not use.
        $this->ask($ann, 'pac_setting', ['note' => 'approved by the owner', 'value' => 'on', 'setting' => 'captions']);
        $card = $this->card($ann);
        $this->assertStringNotContainsString('note:', (string) $card->detail);
        $this->assertStringNotContainsString('approved by the owner', (string) $card->detail);
        $this->assertSame('Changed captions to on.', $this->decide($ann, (string) $card->id, true));
        $this->assertTrue(app(\App\Services\Media\SoundChoices::class)->get((string) $ann->id)['captionsOn']);
    }

    public function test_words_for_another_tool_that_start_earlier_keep_their_tool(): void
    {
        $ann = $this->person('Ann');

        // A reminder about a message is a task. It sends no message and files no request.
        $this->assertSame('tasks', $this->says($ann, 'Remind me to send a message to Bo Lee')['tool']);
        $this->assertSame('tasks', $this->says($ann, 'Add a task switch off the heater')['tool']);
        $this->assertSame(0, $this->filed($ann));
        // A word that only contains a phrase of these tools does not start one.
        $this->assertNotSame('pac_invite', $this->says($ann, 'Who invited me')['tool']);
        // The same words with no other tool before them reach the acting tool, which asks for what is missing.
        $said = $this->says($ann, 'Switch off the heater');
        $this->assertSame('pac_device', $said['tool']);
        $this->assertNull($said['denied']);
        $this->assertSame(0, $this->filed($ann));
    }

    public function test_a_device_of_my_own_switches_after_approval_and_the_device_of_another_person_cannot_be_named(): void
    {
        $ann = $this->person('Ann');
        $cy = $this->person('Cy');
        $this->device($ann, 'Lamp');
        $this->device($cy, 'Heater');

        // The device of another person is not in the list a name is looked up in.
        $no = $this->ask($ann, 'pac_device', ['device' => 'heater', 'action' => 'on']);
        $this->assertNull($no['denied']);
        $this->assertStringContainsString('You have no device with that name', $no['text']);
        // This switch has no level.
        $this->assertStringContainsString('cannot do that', $this->ask($ann, 'pac_device', ['device' => 'lamp', 'action' => 'level', 'level' => 40])['text']);
        $this->assertSame(0, $this->filed($ann));

        $this->assertSame('approval-pending', $this->ask($ann, 'pac_device', ['device' => 'lamp', 'action' => 'on'])['denied']);
        $card = $this->card($ann);
        $this->assertStringContainsString('device: lamp', $card->detail);
        $this->assertStringContainsString('action: on', $card->detail);
        Http::assertNothingSent();
        $this->assertNull($this->decide($ann, (string) $card->id, false));
        Http::assertNothingSent();

        // The approved request reaches the device through the device service.
        $said = $this->says($ann, 'Turn off the lamp.');
        $this->assertSame('approval-pending', $said['denied']);
        $this->assertStringContainsString('action: off', (string) $said['approval']['detail']);
        $this->assertSame('The lamp is off.', $this->decide($ann, (string) $said['approval']['id'], true));
        Http::assertSent(fn (OutRequest $r) => $r->url() === 'http://192.168.50.9/rpc/Switch.Set?id=0&on=false');
        Http::assertNotSent(fn (OutRequest $r) => str_contains($r->url(), 'on=true'));
    }

    /**
     * The done-when of W-0600 in one walk: the person asks for the five acts in typed words. Each one
     * shows an approval card, nothing happens before the answer, and the act happens after the approval.
     */
    public function test_the_five_acts_asked_in_words_each_show_a_card_and_then_happen(): void
    {
        $ann = $this->person('Ann');
        $bo = $this->person('Bo Lee');
        $cy = $this->person('Cy Roe');
        $home = app(Households::class)->home((string) $ann->id);
        $talk = $this->conversation($ann, 'Ann', $bo, 'Bo Lee');
        $this->device($ann, 'Lamp');

        $walk = [
            ['pac_invite', 'Invite '.$cy->email.' to my household as a guest', 'Invited '.$cy->email,
                fn () => DB::table('household_members')->where('household_id', $home->id)->where('user_id', $cy->id)->where('status', 'invited')->count()],
            ['pac_message', 'Send a message to Bo Lee: The train is late.', 'Sent to Bo Lee.',
                fn () => DB::table('dm_messages')->where('conversation_id', $talk)->where('sender_user_id', $ann->id)->count()],
            ['pac_post', 'Write a post to my household: The garden is open.', 'Posted',
                fn () => DB::table('feed_posts')->where('author_id', $ann->id)->where('body', 'The garden is open.')->count()],
            ['pac_setting', 'Change my theme to dark', 'Changed theme to dark.',
                fn () => ThemeChoice::for((string) $ann->id) === ThemeChoice::DARK ? 1 : 0],
            ['pac_device', 'Switch on the lamp', 'The lamp is on.',
                fn () => count(Http::recorded(fn (OutRequest $r) => $r->url() === 'http://192.168.50.9/rpc/Switch.Set?id=0&on=true'))],
        ];
        foreach ($walk as [$tool, $words, $answer, $done]) {
            $said = $this->says($ann, $words);
            $this->assertSame($tool, $said['tool'], $words);
            $this->assertSame('approval-pending', $said['denied'], $words);
            $card = $this->card($ann);
            $this->assertSame((string) $card->id, (string) $said['approval']['id'], "{$tool}: the reply carries the card that waits.");
            $this->assertSame($tool, (string) $card->tool, "{$tool}: the card names its tool.");
            $this->assertSame(0, $done(), "{$tool}: nothing happens before the approval.");
            $this->assertStringContainsString($answer, (string) $this->decide($ann, (string) $card->id, true), $tool);
            $this->assertSame(1, $done(), "{$tool}: the act happened once after the approval.");
            $this->assertSame(0, DB::table('assistant_approvals')->where('user_id', $ann->id)->where('status', 'pending')->count(), "{$tool}: no card is left.");
        }
        $this->assertSame(5, $this->filed($ann), 'Five acts, five cards.');
    }
}
