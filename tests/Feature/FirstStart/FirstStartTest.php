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
use Tests\TestCase;

/**
 * Lane S1 - the first start: when it starts, resume, answer storage, and each step address.
 * Runs on the sqlite fixture connection with minimal users, settings and choices tables.
 */
class FirstStartTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('first_start_runs');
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
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        (require base_path('database/migrations/2026_12_17_100000_instance_settings_first_run.php'))->up();
        (require base_path('database/migrations/2027_01_09_130000_add_box_choices_to_instance_settings.php'))->up();
        (require base_path('database/migrations/2026_11_04_200000_create_node_choices_table.php'))->up();
        (require base_path('database/migrations/2027_01_12_100000_create_first_start_runs_table.php'))->up();
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        FirstStart::forget();

        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('first_start_runs');
        FirstStart::forget();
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
        return DB::table('first_start_runs')->where('holder', $holder)->first();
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
            ->component('FirstStart/Flow', false)
            ->where('run.mode', 'box')
            ->where('run.at', null)
            ->where('run.finished', false)
            ->where('signed_in', false));
    }

    public function test_a_box_with_an_owner_or_finished_setup_is_never_forced(): void
    {
        $this->person('owner@example.test', true);
        $this->assertFalse(FirstStart::forced($this->guestRequest('/civic')));
        // A guest on a box that has an owner signs in first; the API refuses.
        $this->get('/first-start')->assertRedirect('/login');
        $this->getJson('/api/first-start')->assertForbidden();
        $this->putJson('/api/first-start/position', ['at' => 'language'])->assertForbidden();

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
        $this->actingAs($ann)->getJson('/api/first-start')->assertOk()->assertJsonPath('mode', 'person');
        $this->actingAs($owner)->getJson('/api/first-start')->assertOk()->assertJsonPath('mode', 'owner');
        $this->assertNotNull($this->runRow('person:'.$ann->id));
        $this->assertNotNull($this->runRow('person:'.$owner->id));
        $this->assertFalse(FirstStart::forced(tap($this->guestRequest(), fn ($r) => $r->setUserResolver(fn () => $ann))));
    }

    public function test_the_position_resumes_after_a_reload(): void
    {
        $this->putJson('/api/first-start/position', ['at' => 'size'])->assertOk()->assertJsonPath('at', 'size');
        $this->getJson('/api/first-start')->assertOk()->assertJsonPath('at', 'size');
        $this->get('/first-start')->assertOk()->assertInertia(fn (Assert $p) => $p->where('run.at', 'size'));
        $this->putJson('/api/first-start/position', ['at' => 'Not A Step'])->assertStatus(422);
        $this->assertSame(1, DB::table('first_start_runs')->count());
    }

    public function test_answers_of_steps_without_a_server_class_are_kept(): void
    {
        $this->putJson('/api/first-start/answer', ['step' => 'welcome', 'answer' => ['seen' => true]])->assertOk()
            ->assertJsonPath('answers.welcome.seen', true);
        $this->putJson('/api/first-start/answer', ['step' => 'find', 'answer' => ['joined' => true]])->assertOk();
        $this->getJson('/api/first-start')->assertJsonPath('answers.welcome.seen', true)->assertJsonPath('answers.find.joined', true);
        // A step with a server class saves only through its own address.
        $this->putJson('/api/first-start/answer', ['step' => 'look', 'answer' => ['theme' => 'dark']])->assertStatus(422);
        $this->putJson('/api/first-start/answer', ['step' => 'start', 'answer' => ['choice' => 'new']])->assertStatus(422);
        $this->putJson('/api/first-start/answer', ['step' => 'x', 'answer' => ['big' => str_repeat('a', 9000)]])->assertStatus(422);
    }

    public function test_language_sets_the_session_and_the_first_run_record(): void
    {
        $this->getJson('/api/first-start/steps/language')->assertOk()->assertJsonStructure(['locales' => [['code', 'name']], 'current']);
        $this->putJson('/api/first-start/steps/language', ['locale' => 'fr'])->assertOk()->assertJsonPath('answer.locale', 'fr');
        $this->assertSame('fr', session('locale'));
        $this->assertSame('fr', FirstRun::record(FirstRun::peek())['language'] ?? null);
        $this->putJson('/api/first-start/steps/language', ['locale' => 'xx-none'])->assertStatus(422);

        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->putJson('/api/first-start/steps/language', ['locale' => 'es'])->assertOk();
        $this->assertSame('es', $ann->fresh()->locale);
    }

    public function test_look_colours_and_size_keep_the_box_default_before_a_person_and_the_person_after(): void
    {
        $this->putJson('/api/first-start/steps/look', ['theme' => 'dark', 'contrast' => 'high'])->assertOk();
        $this->putJson('/api/first-start/steps/colours', ['scheme' => 'shades'])->assertOk();
        $this->putJson('/api/first-start/steps/size', ['text' => 'largest'])->assertOk()->assertJsonPath('answer.text', 'largest');
        $this->assertEqualsCanonicalizing(['theme' => 'dark', 'contrast' => 'high', 'scheme' => 'shades', 'text' => 'largest'], Appearance::box());
        $this->putJson('/api/first-start/steps/colours', ['scheme' => 'rg'])->assertStatus(422);

        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->putJson('/api/first-start/steps/look', ['theme' => 'light'])->assertOk();
        $this->assertSame('light', Appearance::personal($ann->id)['theme']);
        $this->assertSame('dark', Appearance::box()['theme'], 'a person who is not the owner leaves the box default');
    }

    public function test_hearing_assistant_voice_and_sound_write_the_persons_real_settings(): void
    {
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->putJson('/api/first-start/steps/hearing', ['sounds' => false, 'captions' => false, 'volume' => 130])->assertOk();
        $this->assertFalse(app(VoiceConfirm::class)->person($ann->id)['sounds']);
        $this->assertSame(130, app(SpeechStyle::class)->person($ann->id)['volume']);
        $this->assertFalse(app(NodeChoices::class)->one($ann->id, 'voice')['captions']);
        $this->actingAs($ann)->putJson('/api/first-start/steps/hearing', ['sounds' => true, 'captions' => true, 'volume' => 999])->assertStatus(422);

        $this->actingAs($ann)->putJson('/api/first-start/steps/assistant', ['mode' => 'quiet'])->assertOk();
        $this->assertFalse(app(NodeChoices::class)->one($ann->id, 'voice')['read_aloud']);
        $this->actingAs($ann)->putJson('/api/first-start/steps/assistant', ['mode' => 'own'])->assertOk()->assertJsonPath('answer.mode', 'own');
        $this->assertTrue(app(NodeChoices::class)->one($ann->id, 'voice')['read_aloud'], 'own assistant: the box still speaks');
        $this->actingAs($ann)->putJson('/api/first-start/steps/assistant', ['mode' => 'loud'])->assertStatus(422);
        $this->actingAs($ann)->putJson('/api/first-start/steps/assistant', ['mode' => 'quiet'])->assertOk();

        $this->actingAs($ann)->getJson('/api/first-start/steps/voice')->assertOk()->assertJsonCount(count(SpeechStyle::VOICES), 'voices');
        $this->actingAs($ann)->putJson('/api/first-start/steps/voice', ['voice' => 'en_GB-cori-high', 'speed' => 'slower'])->assertOk()
            ->assertJsonPath('answer.speed', 'slower');
        $style = app(SpeechStyle::class)->person($ann->id);
        $this->assertSame(['en_GB-cori-high', 'slower', 130], [$style['voice'], $style['speed'], $style['volume']]);

        $this->actingAs($ann)->putJson('/api/first-start/steps/sound', ['all' => true, 'music' => false])->assertOk();
        $this->assertTrue(app(VoiceConfirm::class)->person($ann->id)['sounds']);
        $this->assertFalse(app(NodeChoices::class)->one($ann->id, 'voice')['welcome_music']);
        $this->actingAs($ann)->getJson('/api/first-start')->assertJsonPath('answers.voice.voice', 'en_GB-cori-high')
            ->assertJsonPath('answers.sound.music', false)->assertJsonPath('answers.assistant.mode', 'quiet');
    }

    public function test_before_a_person_the_box_keeps_the_answers_and_the_owner_adopts_them(): void
    {
        $this->putJson('/api/first-start/steps/look', ['theme' => 'light'])->assertOk();
        $this->putJson('/api/first-start/steps/assistant', ['mode' => 'quiet'])->assertOk();
        $this->putJson('/api/first-start/steps/hearing', ['sounds' => true, 'captions' => true, 'volume' => 75])->assertOk();
        $this->assertSame(0, DB::table('node_choices')->count(), 'no person yet: no person setting');

        $owner = $this->person('owner@example.test', true);
        app(FirstStart::class)->adopt($owner);
        app(FirstStart::class)->adopt($owner); // safe twice
        $this->assertSame('light', Appearance::personal($owner->id)['theme']);
        $this->assertFalse(app(NodeChoices::class)->one($owner->id, 'voice')['read_aloud']);
        $this->assertSame(75, app(SpeechStyle::class)->person($owner->id)['volume']);
        $this->assertSame(1, DB::table('first_start_runs')->where('holder', 'person:'.$owner->id)->count());
        $this->actingAs($owner)->getJson('/api/first-start')->assertJsonPath('mode', 'owner')->assertJsonPath('answers.look.theme', 'light');
    }

    public function test_finishing_the_box_run_hands_over_to_the_setup_path_and_the_owner_can_run_it_again(): void
    {
        $this->postJson('/api/first-start/finish')->assertOk()->assertJsonPath('next', '/setup');
        $this->assertTrue(FirstStart::boxFinished());
        $this->assertFalse(FirstStart::forced($this->guestRequest('/civic')));
        $this->get('/first-start')->assertRedirect('/setup');

        $owner = $this->person('owner@example.test', true);
        $this->actingAs($owner)->postJson('/api/first-start/finish')->assertOk()->assertJsonPath('next', '/workspace');
        $this->actingAs($owner)->get('/first-start')->assertRedirect('/workspace');
        $this->actingAs($owner)->get('/first-start?again=1')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('run.mode', 'owner')->where('run.finished', false)->where('run.at', null));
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
        $r = $this->post('/api/first-start/speak', ['text' => 'Hello.'], ['Accept' => 'audio/wav']);
        $r->assertOk();
        $this->assertSame('audio/wav', $r->headers->get('Content-Type'));
        $this->postJson('/api/first-start/speak', ['text' => str_repeat('a', 401)])->assertStatus(422);
        $this->postJson('/api/first-start/speak', ['sample' => true, 'voice' => 'not-a-voice'])->assertStatus(422);

        $this->app->instance(Synthesizer::class, new class implements Synthesizer
        {
            public function synthesize(string $text): array
            {
                throw new \RuntimeException('no service');
            }
        });
        $this->postJson('/api/first-start/speak', ['text' => 'Hello.'])->assertStatus(503);

        $this->person('owner@example.test', true);
        $this->postJson('/api/first-start/speak', ['text' => 'Hello.'])->assertForbidden();
    }
}
