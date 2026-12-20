<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\Approvals;
use App\Services\Assistant\Voice\CarApprovals;
use App\Services\Assistant\Voice\VoiceConfirm;
use App\Services\Flows\Spoken\SpokenLexicon;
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
 * Work row W-0917: approvals in the car layout.
 *
 *   - A card of normal risk made from a car turn is approved by a spoken yes from the same car inside
 *     a window. After the window, from another device, or typed, a yes decides nothing.
 *   - A high-risk card says "Approve it on your phone"; the phone gets the card (its notice opens the
 *     drawer on it); a yes in the car never approves it.
 *
 * Runs on the sqlite fixture connection. No model, no outside service.
 */
class CarApprovalsTest extends TestCase
{
    private const CAR = ['id' => 'b-car1', 'kind' => 'car'];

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
            '2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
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
        SpokenLexicon::forget();
        Cache::flush();
        Queue::fake();
        config(['assistant.endpoint' => null, 'assistant.model' => null]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->travelTo(Carbon::parse('2027-01-04 09:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        NotificationSettings::reset();
        WebPushService::reset();
        Notifier::reset();
        NotifierJoinSettings::reset();
        SpokenLexicon::forget();
        parent::tearDown();
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'Ann', 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A spoken or typed turn from a device. The car page in front has one control that files. */
    private function turn(User $u, string $words, array $device = self::CAR, string $channel = 'spoken'): array
    {
        return $this->actingAs($u)->postJson('/node/assistant/chat', ['message' => $words, 'channel' => $channel, 'device' => $device,
            'screen' => ['path' => '/car', 'title' => 'Car', 'text' => '', 'trail' => [],
                'voice' => ['sealed' => false, 'controls' => [['n' => 'Send the reply', 'k' => 'act']]]]])->assertOk()->json();
    }

    private function cardStatus(string $id): string
    {
        return (string) DB::table('assistant_approvals')->where('id', $id)->value('status');
    }

    public function test_a_card_of_normal_risk_is_approved_by_a_spoken_yes_inside_the_window(): void
    {
        $u = $this->person('ann@example.test');
        $card = $this->turn($u, 'press send the reply');
        $this->assertSame('approval-pending', $card['denied']);
        $this->assertSame('normal', $card['approval']['risk']);
        $this->assertSame(['approve' => 'voice', 'seconds' => 8], $card['car']);
        $this->assertStringEndsWith('Say yes to approve it, or no.', $card['text']);
        $id = $card['approval']['id'];

        // A typed yes, or a yes from another device, is no answer in the car.
        $this->turn($u, 'yes', self::CAR, 'typed');
        $this->turn($u, 'yes', ['id' => 'b-phone', 'kind' => 'phone']);
        $this->assertSame('pending', $this->cardStatus($id));

        $yes = $this->turn($u, 'Yes.');
        $this->assertSame('Approved.', $yes['text']);
        $this->assertSame('approved', $this->cardStatus($id));
        $this->assertSame('voice', DB::table('assistant_approvals')->where('id', $id)->value('decided_via'));
        // The page presses the control the card stood for, once.
        $this->assertSame(['verb' => 'press', 'name' => 'send the reply', 'path' => '/car', 'ok' => true], json_decode($yes['page_act'], true));
        // One answer closes the window.
        $this->assertStringNotContainsString('Approved', $this->turn($u, 'yes')['text']);
    }

    public function test_a_spoken_no_rejects_and_a_yes_after_the_window_decides_nothing(): void
    {
        $u = $this->person('ann@example.test');
        $first = $this->turn($u, 'press send the reply')['approval']['id'];
        $this->assertSame('Rejected. Nothing was done.', $this->turn($u, 'no')['text']);
        $this->assertSame('rejected', $this->cardStatus($first));

        $second = $this->turn($u, 'press send the reply')['approval']['id'];
        $this->travel(60)->seconds();
        $late = $this->turn($u, 'yes');
        $this->assertStringNotContainsString('Approved', $late['text']);
        $this->assertSame('pending', $this->cardStatus($second), 'a yes after the window is no answer');
    }

    public function test_a_high_risk_card_goes_to_the_phone_and_a_yes_in_the_car_never_approves_it(): void
    {
        $u = $this->person('ann@example.test');
        $phone = (string) Str::uuid();
        DB::table('web_push_subscriptions')->insert([
            'id' => $phone, 'user_id' => $u->id, 'endpoint_hash' => hash('sha256', $phone), 'session_hash' => hash('sha256', 's'.$phone),
            'subscription' => Crypt::encryptString(json_encode(['endpoint' => 'https://push.example.test/send/'.$phone, 'keys' => ['p256dh' => 'x', 'auth' => 'y']])),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $card = app(Approvals::class)->create($u->id, ['kind' => 'tool', 'tool' => 'frm_file_form', 'risk' => 'high', 'title' => 'Run: File a form']);
        $out = app(CarApprovals::class)->after($u->id, self::CAR, ['text' => 'I asked for your approval.', 'mode' => 'model', 'tool' => 'frm_file_form',
            'denied' => 'approval-pending', 'approval' => ['id' => $card->id, 'title' => $card->title, 'detail' => null, 'risk' => 'high', 'expires_at' => (string) $card->expires_at]]);
        $this->assertSame('I asked for your approval. Approve it on your phone.', $out['text']);
        $this->assertSame(['approve' => 'phone'], $out['car']);

        // The phone got the card: its notice opens the drawer on it.
        $sent = DB::table('web_push_deliveries')->where('subscription_id', $phone)->orderByDesc('id')->first();
        $words = app(NotifierPush::class)->payload($sent, DB::table('web_push_subscriptions')->find($phone), json_decode($sent->context, true));
        $this->assertSame('/workspace?assistant_card='.$card->id, $words['url']);

        // No window opened, so a yes in the car decides nothing.
        $this->assertNull(app(CarApprovals::class)->answer($u->id, self::CAR, 'spoken', 'yes'));
        $this->assertSame('pending', $this->cardStatus($card->id));
        // Even a window that names a high-risk card approves nothing in the car.
        Cache::put('car:approval:'.$u->id, ['approval' => $card->id, 'device' => 'b-car1', 'until' => now()->getTimestamp() + 30], 60);
        $this->assertSame('That request is no longer waiting.', app(CarApprovals::class)->answer($u->id, self::CAR, 'spoken', 'yes')['text']);
        $this->assertSame('pending', $this->cardStatus($card->id));
    }

    public function test_a_turn_from_another_device_is_not_changed(): void
    {
        $out = ['text' => 'x', 'denied' => 'approval-pending', 'approval' => ['id' => (string) Str::uuid(), 'risk' => 'normal']];
        $this->assertSame($out, app(CarApprovals::class)->after((string) Str::uuid(), ['id' => 'b-1', 'kind' => 'phone'], $out));
    }
}
