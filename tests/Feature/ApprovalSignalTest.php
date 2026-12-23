<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\Approvals;
use App\Services\Assistant\Voice\VoiceConfirm;
use App\Services\Notifications\NotificationSettings;
use App\Services\Notifications\WebPushService;
use App\Services\Notifier\Notifier;
use App\Services\Notifier\NotifierJoinSettings;
use App\Services\Notifier\NotifierPush;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Work row W-0916: tell the phone when an approval card waits.
 *
 *   - A new card raises one P2 signal to the person, through the one notifier, and the phone gets it.
 *   - The phone notice opens the assistant drawer on that card (/workspace?assistant_card=<id>), and the
 *     drawer reads the card by its id. Another person's card, or a decided card, is not found.
 *   - The signal names the tool and never the words of the card: a ballot choice never reaches it.
 *
 * Runs on the sqlite fixture connection. No outside service is reached.
 */
class ApprovalSignalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['web_push_deliveries', 'web_push_subscriptions', 'web_push_keys', 'notification_settings', 'assistant_approvals', 'jurisdictions', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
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
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name')->nullable();
        });
        foreach ([
            '2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_12_140000_owned_credentials', '2026_12_13_120000_create_households', '2026_09_21_100000_create_web_push_tables',
            '2026_12_19_120000_phone_app_notifications', '2026_12_19_140000_create_display_shell_tables',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_23_160000_assistant_approvals_carry_a_seal',
            '2027_01_02_140000_create_notifier_tables', '2027_01_02_190000_notifier_join',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        NotificationSettings::reset();
        WebPushService::reset();
        Notifier::reset();
        NotifierJoinSettings::reset();
        VoiceConfirm::forget();
        Cache::flush();
        Queue::fake();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->travelTo(Carbon::parse('2027-01-04 12:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        NotificationSettings::reset();
        WebPushService::reset();
        Notifier::reset();
        NotifierJoinSettings::reset();
        parent::tearDown();
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function phone(User $u): string
    {
        $id = (string) Str::uuid();
        DB::table('web_push_subscriptions')->insert([
            'id' => $id, 'user_id' => $u->id, 'endpoint_hash' => hash('sha256', $id), 'session_hash' => hash('sha256', 's'.$id),
            'subscription' => Crypt::encryptString(json_encode(['endpoint' => 'https://push.example.test/send/'.$id, 'keys' => ['p256dh' => 'x', 'auth' => 'y']])),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /** The words the phone shows for the newest notice of one device, as the outbox makes them at sending. */
    private function phoneWords(string $device): ?array
    {
        $out = DB::table('web_push_deliveries')->where('subscription_id', $device)->orderByDesc('id')->first();
        $this->assertNotNull($out, 'The phone has a notice in the outbox.');

        return app(NotifierPush::class)->payload($out, DB::table('web_push_subscriptions')->find($device), json_decode($out->context, true));
    }

    public function test_a_new_card_raises_one_p2_signal_whose_phone_notice_opens_the_drawer_on_the_card(): void
    {
        $a = $this->person('ann@example.test');
        $device = $this->phone($a);
        $card = app(Approvals::class)->create($a->id, ['kind' => 'tool', 'tool' => 'schedule', 'title' => 'Run: Scheduling', 'detail' => 'Lunch with Sam']);

        $signals = DB::table('notifier_signals')->where('source', 'assistant')->get();
        $this->assertCount(1, $signals, 'one signal for one card');
        $this->assertSame(2, (int) $signals[0]->priority);
        $this->assertSame('approval:'.$card->id, $signals[0]->correlation_key);
        $this->assertSame('schedule', DB::table('assistant_approvals')->where('id', $card->id)->value('tool'), 'the card carries its tool');
        $this->assertSame('sent', DB::table('notifier_deliveries')->where('user_id', $a->id)->where('channel', 'push')->value('decision'), 'the phone gets it');

        $words = $this->phoneWords($device);
        $this->assertSame('A request waits for your approval', $words['title']);
        $this->assertStringContainsString('Scheduling', $words['body'], 'the signal names the tool');
        $this->assertSame('/workspace?assistant_card='.$card->id, $words['url'], 'the notice opens the drawer on the card');

        // The drawer reads the card by its id. Another person does not find it; a decided card is gone.
        $this->actingAs($a)->getJson('/workspace/overlay/card/'.$card->id)->assertOk()->assertJsonPath('id', $card->id)->assertJsonPath('title', 'Run: Scheduling');
        $b = $this->person('bo@example.test');
        $this->actingAs($b)->getJson('/workspace/overlay/card/'.$card->id)->assertNotFound();
        app(Approvals::class)->decide($a->id, $card->id, false, 'screen');
        $this->actingAs($a)->getJson('/workspace/overlay/card/'.$card->id)->assertNotFound();
    }

    public function test_the_signal_of_a_ballot_card_names_the_tool_and_never_a_choice(): void
    {
        $a = $this->person('ann@example.test');
        $device = $this->phone($a);
        $card = app(Approvals::class)->create($a->id, ['kind' => 'ballot', 'risk' => 'high', 'tool' => 'blt_cast_ballot',
            'title' => 'Cast your ballot: Mayor of Riverton', 'detail' => 'First choice Omar Diaz, then Ann Lee.']);

        $signal = DB::table('notifier_signals')->where('source', 'assistant')->first();
        $words = $this->phoneWords($device);
        foreach ([(string) $signal->title, (string) $signal->body, $words['title'], $words['body']] as $text) {
            $this->assertStringNotContainsString('Omar', $text);
            $this->assertStringNotContainsString('Ann Lee', $text);
            $this->assertStringNotContainsString('Riverton', $text);
        }
        $this->assertStringContainsString('Cast my ballot', (string) $signal->body, 'the signal names the tool');
        $this->assertSame('/workspace?assistant_card='.$card->id, $words['url']);
        // The ballot tools name their tool when they file the card (BallotTools::file, the referendum card and the kept card of BallotTools::keep).
        $src = (string) file_get_contents(app_path('Services/Assistant/BallotTools.php'));
        $this->assertSame(3, substr_count($src, "'kind' => 'ballot', 'risk' => 'high', 'minutes' => self::MINUTES, 'tool' =>"));
    }

    public function test_a_card_with_no_tool_is_named_by_its_kind_and_quiet_hours_hold_the_phone(): void
    {
        $a = $this->person('ann@example.test');
        $this->phone($a);
        app(NotificationSettings::class)->save($a->id, ['quiet_on' => true, 'quiet_from' => '11:00', 'quiet_until' => '13:00']);
        app(Approvals::class)->create($a->id, ['kind' => 'page', 'title' => 'Press this control on the page: endorse', 'minutes' => 5]);

        $signal = DB::table('notifier_signals')->where('source', 'assistant')->first();
        $this->assertStringContainsString('a control of a page', (string) $signal->body);
        $this->assertStringNotContainsString('endorse', (string) $signal->body);
        $this->assertSame('held', DB::table('notifier_deliveries')->where('user_id', $a->id)->where('channel', 'push')->value('decision'));
        $this->assertSame(0, DB::table('web_push_deliveries')->count(), 'nothing reaches the phone in quiet hours');
    }
}
