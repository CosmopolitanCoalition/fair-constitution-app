<?php

namespace Tests\Feature\FirstStart;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\Voice\SpeechStyle;
use App\Services\Assistant\Voice\Synthesizer;
use App\Services\Assistant\Voice\VoiceConfirm;
use App\Services\FirstStart\FirstStart;
use App\Services\Node\FirstRun;
use App\Services\Node\NodeChoices;
use App\Support\Appearance;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\FirstStart\Concerns\OnTheFlowEngine;
use Tests\TestCase;

/**
 * Lane S1 - the first start: when it starts, resume, answer storage, and each step address.
 * Lane GF7 - the same pins on the guided-flow engine: the page is the flow page, the API is the
 * flow API (/api/flows/first-start), the runs are rows of flow_runs.
 * Runs on the sqlite fixture connection with minimal users, settings and choices tables.
 */
class FirstStartTest extends TestCase
{
    use OnTheFlowEngine;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('node_choices');
        Schema::dropIfExists('operator_accounts');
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
            $t->string('locale')->default('en');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('instance_settings');
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->default('Unnamed Instance');
            $t->string('map_mode')->nullable();
            $t->string('time_mode')->nullable();
            $t->integer('setup_step_completed')->default(0);
            $t->string('setup_mode')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->text('setup_completion_notes')->nullable();
            $t->text('hosted_node_types')->nullable();
            $t->text('node_scopes')->nullable();
            $t->boolean('federation_enabled')->default(false);
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        (require base_path('database/migrations/2026_12_17_100000_instance_settings_first_run.php'))->up();
        (require base_path('database/migrations/2027_01_09_130000_add_box_choices_to_instance_settings.php'))->up();
        (require base_path('database/migrations/2026_11_04_200000_create_node_choices_table.php'))->up();
        $this->fsTables();
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);

        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function tearDown(): void
    {
        $this->fsDropTables();
        parent::tearDown();
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function guestRequest(string $path = '/'): Request
    {
        return Request::create($path, 'GET');
    }

    private function runRow(string $holder): ?object
    {
        return $this->fsRun($holder);
    }

    public function test_a_box_with_no_account_is_forced_into_the_first_start(): void
    {
        $this->assertTrue(FirstStart::forced($this->guestRequest('/civic')));
        $this->assertTrue(FirstStart::openPath($this->guestRequest('/first-start')));
        $this->assertTrue(FirstStart::openPath($this->guestRequest('/login')));
        $this->assertFalse(FirstStart::openPath($this->guestRequest('/setup/personal')));
        $this->assertFalse(FirstStart::openPath($this->guestRequest('/')));

        $this->get('/setup')->assertRedirect('/first-start');
        $this->get('/setup/personal')->assertRedirect('/first-start');
        $this->get('/first-start')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Flows/Run', false)
            ->where('definition.id', 'first-start')
            ->where('definition.presentation', 'welcome')
            ->where('run.mode', 'real')
            ->where('run.variant', 'box')
            ->where('run.at', 'welcome')
            ->where('run.finished', false)
            ->where('signed_in', false));
        // The deep link of the flow page opens the same address.
        $this->get('/flows/first-start')->assertRedirect('/first-start');
    }

    /**
     * W-0813: a box installed from the USB stick has no account. Its screen opens /pair
     * (scripts/install-kiosk-display.sh). That address leads to the first start, and the first
     * screen of the first start is the Statecraft intro (the welcome presentation).
     */
    public function test_the_screen_of_a_box_from_the_usb_installer_opens_on_the_statecraft_intro(): void
    {
        $this->assertStringContainsString('SCREEN_URL="$url/pair?', (string) file_get_contents(base_path('scripts/install-kiosk-display.sh')));
        $pair = Request::create('/pair', 'GET', [], [], [], ['HTTP_ACCEPT' => 'text/html']);
        $this->assertTrue(FirstStart::forced($pair));
        $this->assertFalse(FirstStart::openPath($pair));
        // The page guard sends that address to the first start. The guard lets a console request
        // pass, so for this one call the app answers as it does for a browser.
        $flag = new \ReflectionProperty(app(), 'isRunningInConsole');
        $before = $flag->getValue(app());
        $flag->setValue(app(), false);
        try {
            $sent = (new RedirectIfSetupIncomplete)->handle($pair, fn () => response('the pairing page'));
        } finally {
            $flag->setValue(app(), $before);
        }
        $this->assertSame(302, $sent->getStatusCode());
        $this->assertStringEndsWith(FirstStart::PATH, (string) $sent->headers->get('Location'));
        $this->assertSame('/first-start', FirstStart::PATH);

        $flow = json_decode((string) file_get_contents(resource_path('flows/first-start.json')), true);
        $this->assertSame('welcome', $flow['presentation']);
        $this->assertSame(['tap', 'welcome'], array_slice(array_column($flow['steps'], 'id'), 0, 2));
        $this->get('/first-start')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Flows/Run', false)->where('definition.presentation', 'welcome')->where('run.variant', 'box')->where('run.at', 'welcome'));
    }

    public function test_an_owner_who_leaves_the_first_start_half_way_comes_back_to_it(): void
    {
        $owner = $this->person('owner@example.test', true);
        $ann = $this->person('ann@example.test');
        $where = function (?User $user, string $page = '/records'): ?string {
            $r = Request::create($page, 'GET', [], [], [], ['HTTP_ACCEPT' => 'text/html']);
            $r->setUserResolver(fn () => $user);
            $flag = new \ReflectionProperty(app(), 'isRunningInConsole');
            $before = $flag->getValue(app());
            $flag->setValue(app(), false);
            try {
                $to = (new RedirectIfSetupIncomplete)->handle($r, fn () => response('the page'))->headers->get('Location');

                return $to === null ? null : parse_url($to, PHP_URL_PATH);
            } finally {
                $flag->setValue(app(), $before);
            }
        };
        $this->actingAs($owner)->fsState()->assertOk();
        $this->assertSame('/first-start', $where($owner), 'a wrong click or a restart leads back to the first start');
        $this->assertSame('/setup', $where($ann), 'another person has no part in it');
        foreach (['/setup', '/setup/personal', '/setup/personal/finish'] as $older) {
            $this->assertSame('/first-start', $where($owner, $older), $older.' does the same work: its owner goes back to the question too');
            $this->assertNull($where($ann, $older));
        }
        $this->assertNull($where($owner, '/setup/people/join'), 'the other setup pages stay open');
        DB::table('instance_settings')->update(['setup_mode' => 'solo']);
        $this->assertNull($where($owner, '/setup'), 'the community wizard keeps its pages');
        DB::table('instance_settings')->update(['setup_mode' => null]);

        $this->actingAs($owner)->fsFinish()->assertOk();
        $this->assertSame('/setup', $where($owner), 'after its end the setup path takes over');
        $this->assertNull($where($owner, '/setup/personal'), 'and its pages open');
        DB::table('instance_settings')->update(['setup_completed_at' => now()]);
        $this->assertNull($where($owner), 'a finished box opens the page');
    }

    public function test_a_box_with_an_owner_or_finished_setup_is_never_forced(): void
    {
        $this->person('owner@example.test', true);
        $this->assertFalse(FirstStart::forced($this->guestRequest('/civic')));
        // A guest on a box that has an owner signs in first; the API refuses.
        $this->get('/first-start')->assertRedirect('/login');
        $this->fsState()->assertForbidden();
        $this->fsAt('language')->assertForbidden();
        $this->fsAnswer('look', ['theme' => 'dark'])->assertForbidden();

        DB::table('users')->delete();
        DB::table('instance_settings')->update(['setup_completed_at' => now()]);
        $this->assertFalse(FirstStart::forced($this->guestRequest('/civic')), 'a finished box is never forced');

        DB::table('instance_settings')->update(['setup_completed_at' => null, 'setup_mode' => 'solo']);
        $this->assertFalse(FirstStart::forced($this->guestRequest('/civic')), 'the community wizard is running');
    }

    public function test_the_owner_and_a_new_person_get_their_own_mode(): void
    {
        $owner = $this->person('owner@example.test', true);
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->fsState()->assertOk()->assertJsonPath('variant', 'person');
        $this->actingAs($owner)->fsState()->assertOk()->assertJsonPath('variant', 'owner');
        $this->assertNotNull($this->runRow('person:'.$ann->id));
        $this->assertNotNull($this->runRow('person:'.$owner->id));
        $this->assertFalse(FirstStart::forced(tap($this->guestRequest(), fn ($r) => $r->setUserResolver(fn () => $ann))));
    }

    public function test_the_position_resumes_after_a_reload(): void
    {
        $this->fsAt('size')->assertOk()->assertJsonPath('at', 'size');
        $this->fsState()->assertOk()->assertJsonPath('at', 'size');
        $this->get('/first-start')->assertOk()->assertInertia(fn (Assert $p) => $p->where('run.at', 'size'));
        $this->fsAt('Not A Step')->assertStatus(422);
        // The engine keeps a position only on the run's path: a step of another branch is refused.
        $this->fsAt('find')->assertStatus(409);
        $this->fsState()->assertJsonPath('at', 'size');
        $this->assertSame(1, DB::table('flow_runs')->count());
    }

    public function test_answers_of_steps_without_a_server_class_are_kept(): void
    {
        $this->fsAnswer('welcome', ['seen' => true])->assertOk()->assertJsonPath('answers.welcome.seen', true);
        // A step shows on the run's path before it takes an answer: "find" belongs to the join branch.
        $this->fsAnswer('find', ['joined' => true])->assertStatus(409);
        $this->fsAnswer('start', ['choice' => 'join'])->assertOk()->assertJsonPath('answers.start.choice', 'join');
        $this->fsAnswer('find', ['joined' => true])->assertOk();
        $this->fsState()->assertJsonPath('answers.welcome.seen', true)->assertJsonPath('answers.find.joined', true);
        // A step with a server class is checked by its class at the same address.
        $this->fsAnswer('look', ['theme' => 'dark'])->assertOk()->assertJsonPath('answers.look.theme', 'dark');
        $this->fsAnswer('look', ['theme' => 'pink'])->assertStatus(422);
        $this->fsAnswer('start', ['choice' => 'sideways'])->assertStatus(422);
        $this->fsState()->assertJsonPath('answers.start.choice', 'join')->assertJsonPath('answers.look.theme', 'dark');
        $this->fsAnswer('no-such-step', ['a' => 1])->assertStatus(404);
        $this->fsAnswer('welcome', ['big' => str_repeat('a', 9000)])->assertStatus(422);
    }

    public function test_language_sets_the_session_and_the_first_run_record(): void
    {
        $this->fsData('language')->assertOk()->assertJsonStructure(['locales' => [['code', 'name']], 'current']);
        $this->fsAnswer('language', ['locale' => 'fr'])->assertOk()->assertJsonPath('answers.language.locale', 'fr');
        $this->assertSame('fr', session('locale'));
        $this->assertSame('fr', FirstRun::record(FirstRun::peek())['language'] ?? null);
        $this->fsAnswer('language', ['locale' => 'xx-none'])->assertStatus(422);

        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->fsAnswer('language', ['locale' => 'es'])->assertOk();
        $this->assertSame('es', $ann->fresh()->locale);
    }

    public function test_look_colours_and_size_keep_the_box_default_before_a_person_and_the_person_after(): void
    {
        $this->fsAnswer('look', ['theme' => 'dark', 'contrast' => 'high'])->assertOk();
        $this->fsAnswer('colours', ['scheme' => 'shades'])->assertOk();
        $this->fsAnswer('size', ['text' => 'largest'])->assertOk()->assertJsonPath('answers.size.text', 'largest');
        $this->assertEqualsCanonicalizing(['theme' => 'dark', 'contrast' => 'high', 'scheme' => 'shades', 'text' => 'largest'], Appearance::box());
        $this->fsAnswer('colours', ['scheme' => 'rg'])->assertStatus(422);

        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->fsAnswer('look', ['theme' => 'light'])->assertOk();
        $this->assertSame('light', Appearance::personal($ann->id)['theme']);
        $this->assertSame('dark', Appearance::box()['theme'], 'a person who is not the owner leaves the box default');
    }

    public function test_hearing_assistant_voice_and_sound_write_the_persons_real_settings(): void
    {
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->fsAnswer('hearing', ['sounds' => false, 'captions' => false, 'volume' => 130])->assertOk();
        $this->assertFalse(app(VoiceConfirm::class)->person($ann->id)['sounds']);
        $this->assertSame(130, app(SpeechStyle::class)->person($ann->id)['volume']);
        $this->assertFalse(app(NodeChoices::class)->one($ann->id, 'voice')['captions']);
        $this->actingAs($ann)->fsAnswer('hearing', ['sounds' => true, 'captions' => true, 'volume' => 999])->assertStatus(422);

        $this->actingAs($ann)->fsAnswer('assistant', ['mode' => 'quiet'])->assertOk();
        $this->assertFalse(app(NodeChoices::class)->one($ann->id, 'voice')['read_aloud']);
        $this->actingAs($ann)->fsAnswer('assistant', ['mode' => 'own'])->assertOk()->assertJsonPath('answers.assistant.mode', 'own');
        $this->assertTrue(app(NodeChoices::class)->one($ann->id, 'voice')['read_aloud'], 'own assistant: the box still speaks');
        $this->actingAs($ann)->fsAnswer('assistant', ['mode' => 'loud'])->assertStatus(422);
        // The voice step shows only after "talk with me": before that the engine takes no answer for it.
        $this->actingAs($ann)->fsAnswer('assistant', ['mode' => 'quiet'])->assertOk();
        $this->actingAs($ann)->fsAnswer('voice', ['voice' => 'en_GB-cori-high', 'speed' => 'slower'])->assertStatus(409);
        $this->actingAs($ann)->fsAnswer('assistant', ['mode' => 'voice'])->assertOk();

        $this->actingAs($ann)->fsData('voice')->assertOk()->assertJsonCount(count(SpeechStyle::VOICES), 'voices');
        $this->actingAs($ann)->fsAnswer('voice', ['voice' => 'en_GB-cori-high', 'speed' => 'slower'])->assertOk()
            ->assertJsonPath('answers.voice.speed', 'slower');
        $style = app(SpeechStyle::class)->person($ann->id);
        $this->assertSame(['en_GB-cori-high', 'slower', 130], [$style['voice'], $style['speed'], $style['volume']]);

        $this->actingAs($ann)->fsAnswer('sound', ['all' => true, 'music' => false])->assertOk();
        $this->assertTrue(app(VoiceConfirm::class)->person($ann->id)['sounds']);
        $this->assertFalse(app(NodeChoices::class)->one($ann->id, 'voice')['welcome_music']);
        $this->actingAs($ann)->fsState()->assertJsonPath('answers.voice.voice', 'en_GB-cori-high')
            ->assertJsonPath('answers.sound.music', false)->assertJsonPath('answers.assistant.mode', 'voice');
    }

    public function test_before_a_person_the_box_keeps_the_answers_and_the_owner_adopts_them(): void
    {
        $this->fsAnswer('look', ['theme' => 'light'])->assertOk();
        $this->fsAnswer('assistant', ['mode' => 'quiet'])->assertOk();
        $this->fsAnswer('hearing', ['sounds' => true, 'captions' => true, 'volume' => 75])->assertOk();
        $this->assertSame(0, DB::table('node_choices')->count(), 'no person yet: no person setting');

        $owner = $this->person('owner@example.test', true);
        app(FirstStart::class)->adopt($owner);
        app(FirstStart::class)->adopt($owner); // safe twice
        $this->assertSame('light', Appearance::personal($owner->id)['theme']);
        $this->assertFalse(app(NodeChoices::class)->one($owner->id, 'voice')['read_aloud']);
        $this->assertSame(75, app(SpeechStyle::class)->person($owner->id)['volume']);
        $this->assertSame(1, DB::table('flow_runs')->where('holder', 'person:'.$owner->id)->count());
        // Lane GF7: the run itself went over. The box holds no run now, and the owner keeps the box list.
        $this->assertNull($this->fsRun('box'));
        $this->assertSame(1, DB::table('flow_runs')->count());
        $this->actingAs($owner)->fsState()->assertJsonPath('variant', 'box')->assertJsonPath('signed_in', true)
            ->assertJsonPath('answers.look.theme', 'light');
    }

    public function test_finishing_the_box_run_hands_over_to_the_setup_path_and_the_owner_can_run_it_again(): void
    {
        $this->fsFinish()->assertOk()->assertJsonPath('next', '/setup');
        $this->assertTrue(FirstStart::boxFinished());
        $this->assertFalse(FirstStart::forced($this->guestRequest('/civic')));
        $this->get('/first-start')->assertRedirect('/setup');

        $owner = $this->person('owner@example.test', true);
        $this->actingAs($owner)->fsFinish()->assertOk()->assertJsonPath('next', '/workspace');
        $this->actingAs($owner)->get('/first-start')->assertRedirect('/workspace');
        $this->actingAs($owner)->get('/first-start?again=1')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('run.variant', 'owner')->where('run.finished', false)->where('run.at', 'welcome'));
    }

    public function test_only_the_newest_line_waits_for_the_voice_and_a_replaced_one_is_not_made(): void
    {
        $speech = app(\App\Services\Flows\FlowSpeech::class);
        $made = [];
        // While the first line is made, a newer one comes: it waits its turn. A third one replaces it.
        $first = $speech->turn('run-a', function () use (&$made) {
            $made[] = 'first';
            \Illuminate\Support\Facades\Cache::put('flow-speech:last:run-a', 'a newer line', 600);

            return 'sound';
        });
        $this->assertSame('sound', $first);
        $lock = \Illuminate\Support\Facades\Cache::lock('flow-speech:turn:run-a', 60);
        $this->assertTrue($lock->get(), 'the turn is free after the line');
        $replaced = new class extends \App\Services\Flows\FlowSpeech { public const WAIT = 0; };
        $this->assertNull($replaced->turn('run-a', function () use (&$made) { $made[] = 'late'; return 'x'; }), 'a line that finds no turn is not made');
        $this->assertSame('other', $speech->turn('run-b', fn () => 'other'), 'another person does not wait');
        $lock->release();
        $this->assertSame(['first'], $made);
        try {
            $speech->turn('run-a', fn () => throw new \RuntimeException('no service'));
            $this->fail('a fault of the service goes on to the page');
        } catch (\RuntimeException) {
            $this->assertSame('next', $speech->turn('run-a', fn () => 'next'), 'and it frees the turn');
        }
    }

    public function test_speak_returns_the_box_voice_and_503_without_a_speech_service(): void
    {
        $this->app->instance(Synthesizer::class, new class implements Synthesizer
        {
            public function synthesize(string $text): array
            {
                return ['pcm' => str_repeat("\0", 64), 'rate' => 22050, 'width' => 2, 'channels' => 1];
            }
        });
        $r = $this->post(self::FS.'/speak', ['text' => 'Hello.'], ['Accept' => 'audio/wav']);
        $r->assertOk();
        $this->assertSame('audio/wav', $r->headers->get('Content-Type'));
        $this->postJson(self::FS.'/speak', ['text' => str_repeat('a', 401)])->assertStatus(422);
        $this->postJson(self::FS.'/speak', ['sample' => true, 'voice' => 'not-a-voice'])->assertStatus(422);

        $this->app->instance(Synthesizer::class, new class implements Synthesizer
        {
            public function synthesize(string $text): array
            {
                throw new \RuntimeException('no service');
            }
        });
        $this->postJson(self::FS.'/speak', ['text' => 'Hello.'])->assertStatus(503)->assertExactJson(['message' => 'The speech service of this box did not answer.']);

        $this->person('owner@example.test', true);
        $this->postJson(self::FS.'/speak', ['text' => 'Hello.'])->assertForbidden();
    }
}
