<?php

namespace Tests\Support;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\Assistant\Modes\ModeVoice;
use App\Services\Assistant\Modes\RoomModes;
use App\Services\Assistant\Network\NetworkTools;
use App\Services\Assistant\VoiceCommands;
use App\Services\AuditService;
use App\Services\Monitoring\MonitorSources;
use App\Services\Notifications\NotificationSettings;
use App\Services\Notifications\WebPushService;
use App\Services\Notifier\Notifier;
use App\Services\Watches\Watches;
use App\Support\ApiKeys;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * One box with the tables the spoken commands read, on the sqlite fixture connection, with a
 * person and a voice key. Every outside service is faked. The tests of the order of the commands
 * (VoicePhraseOrderTest) and of the sentences of other languages (SpokenLanguagesTest) use it.
 */
trait SpokenCommandBox
{
    /** The audit entries written in the test: [module, event, payload, actor]. */
    private object $audit;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['web_push_deliveries', 'web_push_subscriptions', 'web_push_keys', 'notification_settings', 'person_watches', 'jurisdictions', 'instance_settings', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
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
        // The smallest form of the table a push subscription points to.
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name')->nullable();
        });
        // The one settings row of the node, with only the columns the node kits read.
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->text('hosted_node_types')->nullable();
            $t->text('node_scopes')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_09_14_120000_user_media_prefs', '2026_11_02_120000_create_personal_workspace_tables', '2026_11_02_130000_create_dock_states_table',
            '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table', '2026_12_03_130000_create_assistant_conversations_and_questions',
            '2026_12_03_140000_create_user_integrations_table', '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials',
            '2026_12_12_160000_signin_providers_and_two_factor', '2026_12_13_100000_conversation_role_usage_summary', '2026_12_13_120000_create_households',
            '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_14_140000_create_display_pins_table', '2026_12_15_160000_create_routines',
            '2026_12_15_170000_create_display_settings_table', '2026_12_16_110000_create_assistant_refusals_table', '2026_12_16_120000_create_assistant_tool_switches',
            '2026_12_16_140000_create_node_assistant_tables', '2026_12_17_120000_create_device_pairings', '2026_12_18_100000_create_item_audiences',
            '2026_09_21_100000_create_web_push_tables', '2026_12_19_120000_phone_app_notifications', '2026_12_19_130000_add_layout_to_device_pairings',
            '2026_12_19_140000_create_display_shell_tables', '2026_12_22_100000_one_conversation_turns', '2026_12_27_110000_create_person_timers',
            '2026_12_27_170000_create_display_places_and_voice_prints', '2026_12_27_190000_create_home_rooms', '2027_01_02_100000_add_voice_confirmations_to_home_rooms',
            '2027_01_02_120000_create_assistant_modes', '2027_01_02_130000_create_display_layouts_and_undo', '2027_01_02_140000_create_notifier_tables',
            '2027_01_02_150000_create_person_watches', '2027_01_02_160000_create_monitoring_tables', '2027_01_02_170000_monitor_problems_acknowledged',
            '2027_01_02_200000_add_default_mode_to_home_rooms'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // No model is connected: typed words go to the phrase router. No device service is set.
        config(['assistant.endpoint' => null, 'assistant.model' => null, 'assistant.api_key' => null, 'services.device.url' => null,
            'display.layout_tile_min_width' => 320, 'display.layout_tile_min_height' => 220, 'display.undo_seconds' => 120, 'display.mode_idle_minutes' => 30]);
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        }
        NotificationSettings::reset();
        WebPushService::reset();
        Notifier::reset();
        MonitorSources::reset();
        NetworkTools::reset();
        Watches::reset();
        RoomModes::forget();
        Cache::flush();
        Queue::fake();
        // Home Assistant, UniFi, Zabbix and every other outside service: nothing answers.
        Http::fake(fn () => Http::response([], 404));
        // The audit chain is a PostgreSQL statement. Here an append is kept in a list the test reads.
        $this->audit = new class extends AuditService
        {
            public array $rows = [];

            public function append(string $module, string $event, array $payload, ?string $ref = null, ?string $actorId = null, ?string $jurisdictionId = null, bool $rejected = false, ?string $blockedReason = null): AuditEntry
            {
                $this->rows[] = [$module, $event, $payload, $actorId];

                return (new AuditEntry)->forceFill(['id' => (string) Str::uuid(), 'module' => $module, 'event' => $event, 'rejected' => $rejected]);
            }
        };
        $this->app->instance(AuditService::class, $this->audit);
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->travelTo(Carbon::parse('2027-01-04 12:00:00', 'UTC'));
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** @return array{0: array<string, string>, 1: string} the request headers of a voice key and the key's id */
    private function voiceKey(User $u): array
    {
        $k = ApiKeys::issue($u->id, 'room', ['assistant:voice']);

        return [['Authorization' => 'Bearer '.$k['key'], 'Accept' => 'application/json'], (string) $k['id']];
    }

    /**
     * The spoken command that takes the words, in the order the voice route asks: the mode words
     * first (ModeVoice), then the commands (VoiceCommands). Null: the words go on to the assistant.
     */
    private function takes(User $u, string $keyId, string $words): ?string
    {
        $turn = app(ModeVoice::class)->turn((string) $u->id, $keyId, $words);
        if ($turn['reply'] !== null) {
            return 'modes';
        }
        $commands = app(VoiceCommands::class);
        $commands->handle((string) $u->id, (string) $turn['message'], 'UTC');

        return $commands->by;
    }
}
