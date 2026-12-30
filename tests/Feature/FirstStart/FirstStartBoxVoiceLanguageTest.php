<?php

namespace Tests\Feature\FirstStart;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Http\Middleware\SetLocale;
use App\Services\Assistant\Voice\LanguageVoices;
use App\Services\Assistant\Voice\Synthesizer;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\FirstStart\Concerns\OnTheFlowEngine;
use Tests\TestCase;

/**
 * W-0839: in the first start the box voice speaks the language the person chose.
 *
 * The speak address of the first start (/api/flows/first-start/speak) takes the language of the
 * screens. For every language the box has a voice for, the box's speech service is asked with the
 * voice of that language (LanguageVoices); English keeps the box's own voice. For a language with
 * no box voice the answer is 409 with a plain line that names the language. The language step
 * lists the languages the box voice speaks. The speech service is a double that records the voice.
 */
class FirstStartBoxVoiceLanguageTest extends TestCase
{
    use OnTheFlowEngine;

    /** @var list<?string> the voice of each synthesis, in order */
    private array $voices = [];

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('node_choices');
        Schema::dropIfExists('users');
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->string('locale')->default('en');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('instance_settings');
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->default('Unnamed Instance');
            $t->integer('setup_step_completed')->default(0);
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        (require base_path('database/migrations/2026_12_17_100000_instance_settings_first_run.php'))->up();
        (require base_path('database/migrations/2026_11_04_200000_create_node_choices_table.php'))->up();
        $this->fsTables();
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
        config(['assistant.voice.languages' => '']);
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class,
            \Illuminate\Routing\Middleware\ThrottleRequests::class]);
        $voices = &$this->voices;
        $this->app->instance(Synthesizer::class, new class($voices) implements Synthesizer
        {
            public function __construct(private array &$voices) {}

            public function synthesize(string $text): array
            {
                return $this->synthesizeVoice($text, null);
            }

            public function synthesizeVoice(string $text, ?string $voice): array
            {
                $this->voices[] = $voice;

                return ['pcm' => str_repeat("\0", 64), 'rate' => 22050, 'width' => 2, 'channels' => 1];
            }
        });
    }

    protected function tearDown(): void
    {
        $this->fsDropTables();
        parent::tearDown();
    }

    private function speak(string $lang)
    {
        return $this->postJson(self::FS.'/speak', ['text' => 'Hello.', 'lang' => $lang]);
    }

    public function test_every_language_of_the_screens_is_spoken_by_its_box_voice_or_named_as_having_none(): void
    {
        $spoken = 0;
        foreach (SetLocale::supported() as $locale) {
            $this->voices = [];
            if (LanguageVoices::has($locale)) {
                $r = $this->speak($locale);
                $r->assertOk();
                $this->assertSame('audio/wav', $r->headers->get('Content-Type'), $locale);
                $want = LanguageVoices::english($locale) ? null : LanguageVoices::VOICES[LanguageVoices::code($locale)];
                $this->assertSame([$want], $this->voices, $locale.': the voice of the chosen language');
                $spoken++;
            } else {
                $name = (string) config('locales.locales.'.$locale.'.endonym');
                $this->speak($locale)->assertStatus(409)->assertJsonPath('no_voice', true)->assertJsonPath('lang', $locale)
                    ->assertJsonPath('message', __('This box has no voice for :language. The words stay on the screen, and your browser reads them aloud if it has a voice for :language.', ['language' => $name]));
                $this->assertSame([], $this->voices, $locale.': the box does not say it in another language');
            }
        }
        $this->assertSame(count(LanguageVoices::languages()), $spoken, 'every language of the list is a language of the screens');
    }

    public function test_each_voice_belongs_to_its_language(): void
    {
        foreach (LanguageVoices::VOICES as $code => $voice) {
            $this->assertContains($code, SetLocale::supported(), $code);
            $prefix = $code === 'zh-Hans' ? 'zh_' : $code.'_';
            $this->assertStringStartsWith($prefix, $voice, $code);
        }
        $this->assertSame('de_DE-thorsten-medium', LanguageVoices::voiceFor('de-AT'));
        $this->assertNull(LanguageVoices::voiceFor('en-GB'), 'English is the box own voice');
        $this->assertNull(LanguageVoices::voiceFor('am'));
    }

    public function test_english_keeps_the_voice_the_person_chose_and_another_language_takes_its_own(): void
    {
        $this->postJson(self::FS.'/speak', ['text' => 'Hello.', 'lang' => 'en', 'voice' => 'en_US-ryan-medium'])->assertOk();
        $this->postJson(self::FS.'/speak', ['text' => 'Bonjour.', 'lang' => 'fr', 'voice' => 'en_US-ryan-medium'])->assertOk();
        $this->postJson(self::FS.'/speak', ['text' => 'Hello.'])->assertOk();
        $this->assertSame(['en_US-ryan-medium', 'fr_FR-siwis-medium', null], $this->voices);
    }

    public function test_a_screen_in_another_language_offers_and_plays_the_voice_of_that_language(): void
    {
        $this->app->setLocale('de');
        $data = app(\App\Services\FirstStart\Steps\VoiceStep::class)->data(new \App\Services\FirstStart\FirstStartContext('box', null, null));
        $this->assertSame([], $data['voices']);
        $this->assertSame('de_DE-thorsten-medium', $data['box_voice']);
        app(\App\Services\Assistant\Voice\SpeechStyle::class)->hear(null);
        app(\App\Services\Assistant\Voice\SpeechStyle::class)->hear('en_US-ryan-medium');
        $this->app->setLocale('en');
        app(\App\Services\Assistant\Voice\SpeechStyle::class)->hear(null);
        $this->assertSame(['de_DE-thorsten-medium', 'en_US-ryan-medium', null], $this->voices);
    }

    public function test_the_box_limits_its_languages_and_names_the_rest(): void
    {
        config(['assistant.voice.languages' => 'de, fr']);
        $this->assertSame(['en', 'de', 'fr'], LanguageVoices::languages());
        $this->speak('de')->assertOk();
        $this->speak('es')->assertStatus(409)->assertJsonPath('no_voice', true);
        $this->assertSame(['de_DE-thorsten-medium'], $this->voices);
    }

    public function test_the_language_step_lists_the_languages_the_box_voice_speaks(): void
    {
        $this->fsData('language')->assertOk()->assertJsonPath('box_voices', LanguageVoices::languages());
        $this->assertContains('en', LanguageVoices::languages());
        $this->assertContains('fr', LanguageVoices::languages());
    }

    public function test_a_speech_service_that_cannot_take_a_voice_does_not_say_another_language_in_english(): void
    {
        $this->app->instance(Synthesizer::class, new class implements Synthesizer
        {
            public function synthesize(string $text): array
            {
                return ['pcm' => str_repeat("\0", 64), 'rate' => 22050, 'width' => 2, 'channels' => 1];
            }
        });
        $this->speak('en')->assertOk();
        $this->speak('de')->assertStatus(409)->assertJsonPath('no_voice', true);
    }
}
