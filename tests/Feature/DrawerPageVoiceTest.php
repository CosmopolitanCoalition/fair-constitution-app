<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\Voice\PageVoice;
use App\Services\Flows\Spoken\SpokenLexicon;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Work row W-1027: the assistant drawer on a phone and a desktop runs the voice commands of the page in front.
 *
 *   - The drawer sends the labelled controls of its page with a typed or spoken turn. A page command
 *     comes back as page_act, which the page runs (press, open, set, focus), as on a box display.
 *   - A control that files makes the approval card. The press comes back only when that card is approved.
 *   - A secret field takes no value. A ballot page is sealed: its words never reach the assistant.
 *   - The report of the controls is held one minute in the cache and is stored nowhere.
 *
 * Runs on the sqlite fixture connection. No model, no outside service.
 */
class DrawerPageVoiceTest extends TestCase
{
    private const BILL = [
        ['n' => 'Text', 'k' => 'tab'], ['n' => 'Amendments', 'k' => 'tab'], ['n' => 'Add a comment', 'k' => 'button'],
        ['n' => 'Endorse this bill', 'k' => 'act'], ['n' => 'Comment', 'k' => 'field'], ['n' => 'Access key', 'k' => 'secret'],
    ];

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
            $t->string('locale')->nullable();
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials',
            '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool',
            '2026_12_23_160000_assistant_approvals_carry_a_seal'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        config(['assistant.endpoint' => null, 'assistant.model' => null]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        SpokenLexicon::forget();
    }

    protected function tearDown(): void
    {
        SpokenLexicon::forget();
        parent::tearDown();
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'Ann', 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** One drawer turn from a device of the given kind, with the report of the page in front. */
    private function turn(User $u, string $words, string $device, array $controls = self::BILL, string $path = '/legislature/bills/1', bool $sealed = false): array
    {
        return $this->actingAs($u)->postJson('/node/assistant/chat', ['message' => $words, 'channel' => 'typed',
            'device' => ['id' => 'b-'.$device, 'kind' => $device],
            'screen' => ['path' => $path, 'title' => 'Bill 12', 'text' => 'The text of the bill.', 'trail' => [],
                'voice' => ['sealed' => $sealed, 'controls' => $controls]]])->assertOk()->json();
    }

    public function test_a_page_command_in_the_drawer_of_a_phone_and_a_desktop_acts_on_the_page_in_front(): void
    {
        $u = $this->person('a@example.test');
        foreach (['phone', 'desktop'] as $device) {
            $press = $this->turn($u, 'Press add a comment', $device);
            $this->assertSame('command', $press['mode'], $device);
            $this->assertNull($press['denied'], $device);
            $this->assertSame(['verb' => 'press', 'name' => 'add a comment', 'kind' => 'button', 'path' => '/legislature/bills/1'], json_decode($press['page_act'], true), $device);

            $tab = $this->turn($u, 'go to the amendments tab', $device);
            $this->assertSame(['press', 'amendments', 'tab'], array_values(array_intersect_key(json_decode($tab['page_act'], true), array_flip(['verb', 'name', 'kind']))));

            $set = $this->turn($u, 'Set comment to I support Section 2', $device);
            $this->assertSame(['verb' => 'set', 'name' => 'comment', 'kind' => 'field', 'value' => 'I support Section 2', 'path' => '/legislature/bills/1'], json_decode($set['page_act'], true));

            $focus = $this->turn($u, 'focus on the comment field', $device);
            $this->assertSame('focus', json_decode($focus['page_act'], true)['verb']);
        }
        // The act goes back to the drawer that asked. No box display is sent it.
        $this->assertNull(Cache::get('jarvis:act:'.$u->id));
    }

    public function test_words_that_name_no_control_go_on_to_the_assistant(): void
    {
        $u = $this->person('a@example.test');
        $reply = $this->turn($u, 'What is the weather like', 'phone');
        $this->assertArrayNotHasKey('page_act', $reply);
        $this->assertNotSame('command', $reply['mode']);
    }

    public function test_a_control_that_files_is_pressed_only_after_its_card_is_approved(): void
    {
        $u = $this->person('a@example.test');
        $reply = $this->turn($u, 'press endorse this bill', 'desktop');
        $this->assertSame('approval-pending', $reply['denied']);
        $this->assertSame(['id', 'title', 'detail', 'risk', 'expires_at'], array_keys($reply['approval']));
        // Only the focus goes to the page now. Nothing is pressed.
        $this->assertSame(['verb' => 'focus', 'name' => 'endorse this bill', 'kind' => 'act', 'path' => '/legislature/bills/1'], json_decode($reply['page_act'], true));
        $id = $reply['approval']['id'];

        // Another person cannot decide it, and gets no press.
        $other = $this->person('b@example.test');
        $this->actingAs($other)->postJson('/workspace/overlay/decide', ['id' => $id, 'approve' => true])->assertStatus(409);

        $decided = $this->actingAs($u)->postJson('/workspace/overlay/decide', ['id' => $id, 'approve' => true])->assertOk()->json();
        $this->assertSame(['verb' => 'press', 'name' => 'endorse this bill', 'path' => '/legislature/bills/1', 'ok' => true], json_decode($decided['page_act'], true));
        // The box display gets no press of a drawer card.
        $this->assertNull(Cache::get('jarvis:act:'.$u->id));

        // A refused card presses nothing.
        $again = $this->turn($u, 'press endorse this bill', 'phone');
        $refused = $this->actingAs($u)->postJson('/workspace/overlay/decide', ['id' => $again['approval']['id'], 'approve' => false])->assertOk()->json();
        $this->assertNull($refused['page_act']);
    }

    public function test_a_secret_field_takes_no_value_and_a_ballot_page_stays_sealed(): void
    {
        $u = $this->person('a@example.test');
        $secret = $this->turn($u, 'set access key to abc123', 'phone');
        $this->assertArrayNotHasKey('page_act', $secret);
        $this->assertStringContainsString('not set by voice', $secret['text']);

        // A ballot page: the address seals it. Its text never reaches the assistant, and no ballot control is reported.
        $election = (string) Str::uuid();
        $path = '/elections/'.$election.'/ranked-ballot';
        $help = $this->turn($u, 'what can I say here', 'phone', [['n' => 'Review my ballot', 'k' => 'button']], $path, true);
        $this->assertStringContainsString('This page shows a ballot', $help['text']);
        $this->assertTrue(Cache::get(PageVoice::DRAWER.$u->id)['voice']['sealed']);
    }

    public function test_the_report_of_the_controls_is_held_one_minute_and_stored_nowhere(): void
    {
        $u = $this->person('a@example.test');
        $this->turn($u, 'press add a comment', 'phone');
        $held = Cache::get(PageVoice::DRAWER.$u->id);
        $this->assertSame('add a comment', collect($held['voice']['controls'])->firstWhere('k', 'button')['n']);
        // One minute, then gone.
        $this->travel(61)->seconds();
        $this->assertNull(Cache::get(PageVoice::DRAWER.$u->id));
        // No table holds a name of a control: the conversation keeps the words and the answer only.
        foreach (DB::getSchemaBuilder()->getTableListing() as $table) {
            $table = str_contains($table, '.') ? substr($table, strrpos($table, '.') + 1) : $table;
            foreach (DB::table($table)->get() as $row) {
                $this->assertStringNotContainsString('access key', strtolower((string) json_encode($row)), "table $table holds no control name");
                $this->assertStringNotContainsString('amendments', strtolower((string) json_encode($row)), "table $table holds no control name");
            }
        }
    }
}
