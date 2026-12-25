<?php

namespace Tests\Feature;

use App\Jobs\AnnounceInstitutionOpeningJob;
use App\Mail\NewArticleMail;
use App\Models\User;
use App\Services\Articles\ArticleMail;
use App\Services\Assistant\Voice\WyomingSpeech;
use App\Services\Display\DisplayAlerts;
use App\Services\Notifications\AppNotificationService;
use App\Services\Notifications\NotificationSettings;
use App\Services\Notifications\WebPushService;
use App\Services\Notifier\Notifier;
use App\Services\Notifier\NotifierPresence;
use App\Services\Notifier\NotifierPush;
use App\Services\Notifier\NotifierSettings;
use App\Services\Outside\TwilioVoice;
use App\Support\ReaderLanguage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane reader-language (wave R): text that is made outside a web request of the reader is in the
 * language of the READER, not of the process that makes it.
 *
 * Ann reads English. Ben reads Spanish. A temporary es.json holds the Spanish of the sentences
 * the tests use: no real catalogue is changed and no translation is made. Each path is proved
 * for Ben: a notice, a spoken line, a digest, a phone notice, a mail, the Twilio language, the
 * line of a model prompt, the speech to text language, a date and a number.
 *
 * The last tests are scan pins. They read the code and fail when a gap comes back: a date format
 * with a day or month name outside the helper, a number_format in a new place, a notice whose
 * title is made before the notifier knows the reader, a key route or a phone hook that sets no
 * language, a prompt builder with no answer language.
 *
 * Runs on the sqlite fixture connection with a small users table. No push service is reached.
 */
class ReaderLanguageTest extends TestCase
{
    private const SPANISH = [
        'A ballot is open' => 'Una votación está abierta',
        'The washer is done' => 'La lavadora terminó',
        'It is ready.' => 'Está lista.',
        'World of Statecraft' => 'Mundo de Statecraft',
        'You have a new message.' => 'Tiene un mensaje nuevo.',
        'New article from :writer: :title' => 'Artículo nuevo de :writer: :title',
        ':writer published a new article.' => ':writer publicó un artículo nuevo.',
        'Open seats in :place' => 'Puestos abiertos en :place',
        ':day at :time' => ':day a las :time',
        'And :count more.' => 'Y :count más.',
        'Goodbye.' => 'Adiós.',
        'Its end time passed.' => 'Pasó su hora de fin.',
        'Nothing else is on your calendar today.' => 'No hay nada más en su calendario hoy.',
    ];

    private string $langDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['web_push_deliveries', 'web_push_subscriptions', 'web_push_keys', 'notification_settings', 'jurisdictions', 'users'] as $table) {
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
            $t->string('locale', 12)->default('en');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name')->nullable();
        });
        foreach ([
            '2026_12_13_120000_create_households', '2026_09_21_100000_create_web_push_tables', '2026_12_19_120000_phone_app_notifications',
            '2026_12_19_140000_create_display_shell_tables', '2026_12_27_190000_create_home_rooms', '2027_01_02_140000_create_notifier_tables',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        NotificationSettings::reset();
        WebPushService::reset();
        Notifier::reset();
        Queue::fake();
        // The route column of a signal (lane notifier-join) holds the text of each language.
        if (! Schema::hasColumn('notifier_signals', 'route')) {
            Schema::table('notifier_signals', fn ($t) => $t->text('route')->nullable());
        }
        Notifier::reset();
        // The temporary Spanish catalogue: a folder with one es.json. The translator of this test reads
        // only that folder, so the real catalogues are not read and not changed. English is the key itself.
        $this->langDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'reader-language-'.Str::random(8);
        mkdir($this->langDir, 0777, true);
        file_put_contents($this->langDir.DIRECTORY_SEPARATOR.'es.json', json_encode(self::SPANISH, JSON_UNESCAPED_UNICODE));
        $translator = new \Illuminate\Translation\Translator(new \Illuminate\Translation\FileLoader(app('files'), [$this->langDir]), 'en');
        $translator->setFallback('en');
        app()->instance('translator', $translator);
        \Illuminate\Support\Facades\Lang::clearResolvedInstance('translator');
        config(['app.locale' => 'en']);
        app()->setLocale('en');
        $this->travelTo(Carbon::parse('2027-01-04 12:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        @unlink($this->langDir.DIRECTORY_SEPARATOR.'es.json');
        @rmdir($this->langDir);
        NotificationSettings::reset();
        WebPushService::reset();
        Notifier::reset();
        parent::tearDown();
    }

    private function person(string $email, string $locale = 'en'): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'),
            'locale' => $locale, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function household(User ...$members): string
    {
        $id = (string) Str::uuid();
        DB::table('households')->insert(['id' => $id, 'name' => 'Home', 'created_by' => $members[0]->id, 'created_at' => now(), 'updated_at' => now()]);
        foreach ($members as $i => $m) {
            DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $id, 'user_id' => $m->id,
                'role' => $i === 0 ? 'head' : 'adult', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }

        return $id;
    }

    private function phone(User $u): string
    {
        $id = (string) Str::uuid();
        DB::table('web_push_subscriptions')->insert([
            'id' => $id, 'user_id' => $u->id, 'endpoint_hash' => hash('sha256', $id), 'session_hash' => hash('sha256', 's'.$id),
            'subscription' => Crypt::encryptString(json_encode(['endpoint' => 'https://fcm.googleapis.com/fcm/send/'.$id, 'keys' => ['p256dh' => 'x', 'auth' => 'y']])),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    // ── The owner class ──────────────────────────────────────────────────────────────────────

    public function test_the_language_of_a_person_is_the_saved_choice_else_the_language_of_the_box(): void
    {
        $ann = $this->person('ann@example.test');
        $ben = $this->person('ben@example.test', 'es');
        $odd = $this->person('odd@example.test', 'xx-not-a-language');

        $this->assertSame('en', ReaderLanguage::of($ann));
        $this->assertSame('es', ReaderLanguage::of($ben));
        $this->assertSame('es', ReaderLanguage::of((string) $ben->id), 'by the id of the person');
        $this->assertSame('es', ReaderLanguage::of(['locale' => 'es']));
        $this->assertSame('en', ReaderLanguage::of($odd), 'a code the box does not serve gives the language of the box');
        $this->assertSame('en', ReaderLanguage::of(null));
        $this->assertSame('en', ReaderLanguage::of('not-an-id'));
        $this->assertSame([(string) $ann->id => 'en', (string) $ben->id => 'es'], ReaderLanguage::ofMany([(string) $ann->id, (string) $ben->id, 'junk']));

        config(['app.locale' => 'es']);
        $this->assertSame('es', ReaderLanguage::boxDefault());
        $this->assertSame('es', ReaderLanguage::of($odd), 'the box default is the fallback');
        $this->assertSame('es', ReaderLanguage::of(null));
    }

    public function test_the_helper_runs_code_in_the_language_and_puts_the_old_one_back(): void
    {
        $ben = $this->person('ben@example.test', 'es');

        $this->assertSame('Una votación está abierta', ReaderLanguage::as($ben, fn () => __('A ballot is open')));
        $this->assertSame('en', app()->getLocale());
        $this->assertSame('A ballot is open', __('A ballot is open'));
        $this->assertSame('Una votación está abierta', ReaderLanguage::in('es', fn () => __('A ballot is open')));

        try {
            ReaderLanguage::as($ben, function () {
                throw new \RuntimeException('stop');
            });
            $this->fail('The fault must pass through.');
        } catch (\RuntimeException) {
            $this->assertSame('en', app()->getLocale(), 'the old language is back after a fault');
        }

        $this->assertSame('es', ReaderLanguage::useFor($ben));
        $this->assertSame('es', app()->getLocale(), 'a key request keeps the language of the person to its end');
    }

    // ── The notifier ─────────────────────────────────────────────────────────────────────────

    public function test_each_person_of_one_signal_reads_and_hears_it_in_their_own_language(): void
    {
        $ann = $this->person('ann@example.test');
        $ben = $this->person('ben@example.test', 'es');
        $home = $this->household($ann, $ben);
        app(NotifierPresence::class)->mark($ann->id, 'home');
        app(NotifierPresence::class)->mark($ben->id, 'home');

        $id = app(Notifier::class)->signal('laundry', 'household', $home, 2, fn () => __('The washer is done'), fn () => __('It is ready.'));

        $signal = DB::table('notifier_signals')->where('id', $id)->first();
        $this->assertSame('The washer is done', $signal->title, 'the stored text is in the language of the box');
        $this->assertSame(['title' => 'La lavadora terminó', 'body' => 'Está lista.'], Notifier::routeOf($signal)['texts']['es']);
        $this->assertArrayNotHasKey('en', Notifier::routeOf($signal)['texts'], 'the language of the stored text is not kept twice');

        $alerts = app(DisplayAlerts::class);
        $this->assertSame('The washer is done', $alerts->queueFor($ann->id)[0]['title']);
        $this->assertSame('La lavadora terminó', $alerts->queueFor($ben->id)[0]['title']);
        $this->assertSame('Está lista.', $alerts->queueFor($ben->id)[0]['body']);

        $this->assertSame([['said' => 'The washer is done', 'priority' => 2]], app(Notifier::class)->unspoken($ann->id));
        $this->assertSame([['said' => 'La lavadora terminó', 'priority' => 2]], app(Notifier::class)->unspoken($ben->id));

        $this->assertSame('The washer is done', app(Notifier::class)->record($ann->id)[0]['title']);
        $this->assertSame('La lavadora terminó', app(Notifier::class)->record($ben->id)[0]['title']);
        $this->assertSame('en', app()->getLocale());
    }

    public function test_a_signal_with_finished_text_is_stored_and_sent_as_before(): void
    {
        $ben = $this->person('ben@example.test', 'es');
        app(NotifierPresence::class)->mark($ben->id, 'home');

        $id = app(Notifier::class)->toPerson($ben->id, 'laundry', 2, 'The dryer is done');
        $signal = DB::table('notifier_signals')->where('id', $id)->first();
        $this->assertSame('The dryer is done', $signal->title);
        $this->assertArrayNotHasKey('texts', Notifier::routeOf($signal));
        $this->assertSame([['said' => 'The dryer is done', 'priority' => 2]], app(Notifier::class)->unspoken($ben->id));
    }

    public function test_the_digest_and_the_phone_notice_are_in_the_language_of_the_person(): void
    {
        $ben = $this->person('ben@example.test', 'es');
        app(NotifierSettings::class)->save($ben->id, ['digest_times' => ['18:00']]);
        app(Notifier::class)->toPerson($ben->id, 'mail', 3, fn () => __('The washer is done'));

        $this->travelTo(Carbon::parse('2027-01-04 18:01:00', 'UTC'));
        app(Notifier::class)->releaseDue();
        $digest = DB::table('notifier_signals')->where('kind', 'digest')->first();
        $this->assertNotNull($digest);
        $this->assertStringContainsString('La lavadora terminó', (string) $digest->body, 'the lines of the digest are in the language of the person');
        $this->assertSame('en', app()->getLocale());

        // A phone notice of the notifier: the words of the signal in the language of the owner of the phone.
        $device = $this->phone($ben);
        app(NotifierPresence::class)->mark($ben->id, 'away');
        app(Notifier::class)->toPerson($ben->id, 'laundry', 2, fn () => __('The washer is done'), fn () => __('It is ready.'), null, ['channels' => ['push']]);
        $out = DB::table('web_push_deliveries')->where('subscription_id', $device)->where('category', 'notifier')->first();
        $this->assertNotNull($out);
        $payload = app(NotifierPush::class)->payload($out, DB::table('web_push_subscriptions')->find($device), json_decode($out->context, true));
        $this->assertSame('La lavadora terminó', $payload['title']);
        $this->assertSame('Está lista.', $payload['body']);
    }

    public function test_a_phone_notice_made_by_a_queue_worker_is_in_the_language_of_the_owner_of_the_phone(): void
    {
        $ann = $this->person('ann@example.test');
        $ben = $this->person('ben@example.test', 'es');
        $service = app(AppNotificationService::class);
        $delivery = (object) ['id' => (string) Str::uuid(), 'category' => 'messages', 'event_key' => 'k', 'context' => json_encode(['path' => '/workspace/tasks'])];

        $forBen = $service->payload($delivery, DB::table('web_push_subscriptions')->find($this->phone($ben)));
        $forAnn = $service->payload($delivery, DB::table('web_push_subscriptions')->find($this->phone($ann)));

        $this->assertSame(['Mundo de Statecraft', 'Tiene un mensaje nuevo.'], [$forBen['title'], $forBen['body']]);
        $this->assertSame(['World of Statecraft', 'You have a new message.'], [$forAnn['title'], $forAnn['body']]);
        $this->assertSame('en', app()->getLocale(), 'the worker keeps its own language');
    }

    public function test_the_words_of_a_scheduled_announcement_are_made_for_each_reader(): void
    {
        $ben = $this->person('ben@example.test', 'es');
        [$title] = ReaderLanguage::as($ben, fn () => AnnounceInstitutionOpeningJob::words('council', 'Riverton', 5));
        $this->assertSame('Puestos abiertos en Riverton', $title);
        $this->assertSame('Open seats in Riverton', AnnounceInstitutionOpeningJob::words('council', 'Riverton', 5)[0]);
    }

    // ── Mail ─────────────────────────────────────────────────────────────────────────────────

    public function test_the_article_mail_is_in_the_language_of_its_reader(): void
    {
        $ben = $this->person('ben@example.test', 'es');
        $this->assertSame('es', ArticleMail::languageOf((object) ['locale' => 'es', 'user_id' => null]), 'the language the reader asked in');
        $this->assertSame('es', ArticleMail::languageOf((object) ['locale' => null, 'user_id' => (string) $ben->id]), 'else the language of the account');
        $this->assertSame('en', ArticleMail::languageOf((object) ['locale' => null, 'user_id' => null]), 'else the language of the box');
        $this->assertSame('en', ArticleMail::languageOf((object) ['locale' => 'xx-none', 'user_id' => null]));

        $mail = (new NewArticleMail('Vesna', 'Water', '', 'https://example.org/articles/water', 'https://example.org/stop'))->locale('es');
        $this->assertStringContainsString('Vesna publicó un artículo nuevo.', $mail->render());
        $subject = ReaderLanguage::in('es', fn () => (new NewArticleMail('Vesna', 'Water', '', 'https://example.org/a', 'https://example.org/s'))->envelope()->subject);
        $this->assertSame('Artículo nuevo de Vesna: Water', $subject);
        $this->assertSame('New article from Vesna: Water', (new NewArticleMail('Vesna', 'Water', '', 'https://example.org/a', 'https://example.org/s'))->envelope()->subject,
            'the English subject is word for word the same as before');

        Mail::fake();
        Mail::to('reader@example.org')->locale('es')->send(new NewArticleMail('Vesna', 'Water', '', 'https://example.org/a', 'https://example.org/s'));
        Mail::assertSent(NewArticleMail::class, fn (NewArticleMail $m) => $m->locale === 'es');
    }

    // ── Work the clock and the queue do for one person ───────────────────────────────────────

    public function test_a_routine_the_clock_starts_speaks_the_language_of_its_person(): void
    {
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_15_160000_create_routines'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $words = [];
        foreach ([$this->person('ann@example.test'), $this->person('ben@example.test', 'es')] as $u) {
            $id = app(\App\Services\Routines\Routines::class)->save((string) $u->id, null, ['name' => 'Morning', 'steps' => [['kind' => 'events']]]);
            $id ??= (string) DB::table('routines')->where('user_id', $u->id)->value('id');
            $words[] = app(\App\Services\Routines\Routines::class)->run((string) $u->id, (string) DB::table('routines')->where('user_id', $u->id)->value('id'), 'schedule');
        }
        $this->assertSame(['Nothing else is on your calendar today.', 'No hay nada más en su calendario hoy.'], $words);
        $this->assertSame('en', app()->getLocale(), 'the clock keeps its own language');
    }

    public function test_the_reason_a_watch_ended_is_kept_in_the_language_of_its_owner(): void
    {
        Schema::dropIfExists('person_watches');
        (require base_path('database/migrations/2027_01_02_150000_create_person_watches.php'))->up();
        \App\Services\Watches\Watches::reset();
        foreach (['ann@example.test' => 'en', 'ben@example.test' => 'es'] as $email => $locale) {
            $u = $this->person($email, $locale);
            DB::table('person_watches')->insert(['id' => $id = (string) Str::uuid(), 'user_id' => $u->id, 'name' => 'WAN', 'source_kind' => 'timer', 'source_ref' => 'x',
                'condition' => 'above', 'status' => 'active', 'ends_at' => now()->subMinute(), 'created_at' => now(), 'updated_at' => now()]);
            app(\App\Services\Watches\Watches::class)->check(DB::table('person_watches')->find($id));
            $this->assertSame($locale === 'es' ? 'Pasó su hora de fin.' : 'Its end time passed.', DB::table('person_watches')->where('id', $id)->value('ended_reason'));
        }
    }

    public function test_pin_work_done_later_for_one_person_is_worded_in_their_language(): void
    {
        foreach ([
            'app/Services/Routines/Routines.php' => ['ReaderLanguage::as($userId, fn () => $this->runIn(', 'ReaderLanguage::as((string) $run->user_id, fn () => $this->resume('],
            'app/Services/Watches/Watches.php' => ['ReaderLanguage::as((string) $w->user_id, fn () => $this->checkIn('],
            'app/Services/Outside/TwilioVoice.php' => ['ReaderLanguage::as((string) $call->user_id, fn () => $seconds ? trans_choice(\'{1} Voicemail'],
            'app/Services/Mailboxes/MailboxOut.php' => ['ReaderLanguage::as((string) $draft->user_id, fn () => $this->deliver('],
            'app/Services/Broadcast/BroadcastSchedules.php' => ['ReaderLanguage::as((string) $s->user_id, fn () => $this->attemptStart('],
            'app/Services/Publishing/PostSender.php' => ['ReaderLanguage::as((string) $row->approved_by, fn () => $this->sendClaimed(', 'ReaderLanguage::as($approvedBy, '],
            'app/Jobs/Media/LookUpMediaDetailsJob.php' => ['ReaderLanguage::as($this->userId, fn () => $details->step('],
            'app/Jobs/Music/ScanMusicLibraryJob.php' => ['ReaderLanguage::as($this->userId, fn () => $library->scanChunk('],
            'app/Services/Media/Worker/MediaWorker.php' => ['ReaderLanguage::as($row->created_by, fn () => $this->stepClaimed('],
        ] as $path => $marks) {
            foreach ($marks as $mark) {
                $this->assertStringContainsString($mark, (string) file_get_contents(base_path($path)), $path);
            }
        }
    }

    public function test_a_browser_session_keeps_the_language_it_already_has(): void
    {
        // The account names a language this box does not serve. The person picked Spanish for this session (SetLocale).
        $odd = $this->person('odd@example.test', 'xx-none');
        app()->setLocale('es');
        $request = \Illuminate\Http\Request::create('/api/ping');
        $request->setLaravelSession(app('session')->driver('array'));
        $request->setUserResolver(fn () => $odd);
        $seen = (new \App\Http\Middleware\AuthenticateApiKey)->handle($request, fn () => response(app()->getLocale()), 'calendar:read');
        $this->assertSame('es', $seen->getContent());
    }

    // ── Voice channels, speech and the model ────────────────────────────────────────────────

    public function test_twilio_speaks_and_hears_the_language_of_the_owner_of_the_number(): void
    {
        $ben = $this->person('ben@example.test', 'es');
        $this->assertSame('', TwilioVoice::lang(), 'English keeps the default of Twilio: the answer is the same as before');
        $this->assertSame('', TwilioVoice::lang('xx'), 'a language Twilio lacks gets no attribute');

        ReaderLanguage::useFor($ben);
        $this->assertSame(' language="es-ES"', TwilioVoice::lang());
        $this->assertSame('Adiós.', __('Goodbye.'));
        $this->assertSame(' language="pt-BR"', TwilioVoice::lang('pt-BR'));
        $this->assertSame(' language="zh-CN"', TwilioVoice::lang('zh-Hans'));
    }

    public function test_speech_to_text_gets_the_language_of_the_person_and_the_setting_is_the_fallback(): void
    {
        config(['assistant.voice.language' => 'en']);
        $this->assertSame('en', WyomingSpeech::hearingLanguage());
        $this->assertSame('es', WyomingSpeech::hearingLanguage('es'));
        $this->assertSame('pt', WyomingSpeech::hearingLanguage('pt-BR'));
        $this->assertSame('zh', WyomingSpeech::hearingLanguage('zh-Hans'));
        $this->assertSame('en', WyomingSpeech::hearingLanguage('xx'), 'a language the engine does not hear');
        config(['assistant.voice.language' => 'de']);
        $this->assertSame('de', WyomingSpeech::hearingLanguage('xx'));
        $this->assertSame('es', ReaderLanguage::in('es', fn () => WyomingSpeech::hearingLanguage()), 'the person wins over the setting');
    }

    public function test_a_recording_with_a_known_language_is_heard_in_it_whatever_the_process_speaks(): void
    {
        // A queue worker of an English box reads the audio of a German meeting. The language of the meeting wins.
        config(['assistant.voice.language' => 'en', 'assistant.voice.named_language' => 'de']);
        $this->assertSame('de', WyomingSpeech::hearingLanguage());
        $this->assertSame('de', ReaderLanguage::in('es', fn () => WyomingSpeech::hearingLanguage()));
        config(['assistant.voice.named_language' => null]);

        $heard = [];
        $stt = new class($heard) implements \App\Services\Assistant\Voice\Transcriber
        {
            public function __construct(private array &$heard) {}

            public function name(): string
            {
                return 'test';
            }

            public function transcribe(string $pcm, int $rate, int $width, int $channels): string
            {
                $this->heard[] = WyomingSpeech::hearingLanguage();

                return 'words';
            }
        };
        app()->instance(\App\Services\Assistant\Voice\Transcriber::class, $stt);
        $hear = new \ReflectionMethod(\App\Services\Transcripts\MeetingTranscripts::class, 'hear');
        $file = base_path('voice-assistant/sounds/error.wav');
        $meeting = fn (string $spoken) => (object) ['spoken_language' => $spoken, 'means' => 'built_in', 'is_private' => false];
        $transcripts = app(\App\Services\Transcripts\MeetingTranscripts::class);
        $this->assertSame('de', $hear->invoke($transcripts, $meeting('de'), $file)[1]);
        config(['assistant.voice.language' => 'fr']);
        $this->assertSame('fr', $hear->invoke($transcripts, $meeting('auto'), $file)[1], 'no named language: the setting of the box, as before');
        $this->assertSame(['de', 'fr'], $heard, 'the engine is told the same language as the line records');
        $this->assertNull(config('assistant.voice.named_language'), 'the name is for that one call');
    }

    public function test_the_streaming_caption_engine_hears_english_speakers_only(): void
    {
        config(['assistant.voice.language' => 'en', 'assistant.voice.live_port' => 10300]);
        $engine = fn (string $name) => new class($name) implements \App\Services\Assistant\Voice\Transcriber
        {
            public function __construct(private string $n) {}

            public function name(): string
            {
                return $this->n;
            }

            public function transcribe(string $pcm, int $rate, int $width, int $channels): string
            {
                return $this->n;
            }
        };
        $speech = new \App\Services\Assistant\Voice\CaptionSpeech($engine('live'), $engine('exact'));
        $this->assertSame('live', $speech->transcribe('x', 16000, 2, 1));
        $this->assertSame('exact', ReaderLanguage::in('es', fn () => $speech->transcribe('x', 16000, 2, 1)));
        $this->assertStringContainsString("ReaderLanguage::as(\$piece['speaker_id'] ?? null", (string) file_get_contents(base_path('app/Services/Transcripts/LiveCaptions.php')));
    }

    public function test_the_prompt_line_names_the_answer_language_of_the_person_in_english(): void
    {
        $ben = $this->person('ben@example.test', 'es');
        $ann = $this->person('ann@example.test');

        $this->assertSame('Answer in Spanish (language code es), the language of this person, unless the person asks for another language.', ReaderLanguage::answerLine($ben));
        $this->assertStringStartsWith('Answer in English (language code en)', ReaderLanguage::answerLine((string) $ann->id));
        $this->assertStringStartsWith('Write the summary in Spanish (language code es)', ReaderLanguage::answerLine($ben, 'Write the summary'));
        $this->assertStringStartsWith('Answer in Spanish', ReaderLanguage::in('es', fn () => ReaderLanguage::answerLine()), 'a guest: the language of the display');
    }

    // ── Dates and numbers ───────────────────────────────────────────────────────────────────

    public function test_a_date_has_the_day_and_month_names_of_the_language_in_use(): void
    {
        $when = Carbon::parse('2027-01-04 15:30:00', 'UTC');
        $this->assertSame('Monday January 4', ReaderLanguage::date($when, 'l F j'));
        $this->assertSame('Mon 4 Jan 15:30', ReaderLanguage::date($when, 'D j M H:i'));
        $this->assertSame($when->format('D j M Y, H:i T'), ReaderLanguage::date($when, 'D j M Y, H:i T'), 'English is the same as before');
        $this->assertSame('lunes enero 4', ReaderLanguage::in('es', fn () => ReaderLanguage::date($when, 'l F j')));
        $this->assertSame('lunes enero 4', ReaderLanguage::date($when, 'l F j', 'es'));
        $this->assertSame('16:30', ReaderLanguage::date($when->copy()->setTimezone('Europe/Madrid'), 'H:i', 'es'), 'the time zone given is kept');
        $this->assertSame('2027-01-04 15:30:00', $when->format('Y-m-d H:i:s'), 'the moment given is not changed');
        $this->assertSame('en', $when->locale, 'the language of the date given is not changed');

        // A whole sentence in place of the hand-built "... at ...". English is word for word the same as before.
        $say = fn () => __(':day at :time', ['day' => ReaderLanguage::date($when, 'l F j'), 'time' => ReaderLanguage::date($when, 'g:i A')]);
        $this->assertSame($when->format('l F j \\a\\t g:i A'), $say());
        $this->assertStringStartsWith('lunes enero 4 a las 3:30', ReaderLanguage::in('es', $say));
    }

    public function test_a_number_has_the_separators_of_the_language_in_use_and_english_is_unchanged(): void
    {
        foreach ([[1234567, 0], [1234.5, 1], [0.125, 2], [2.5, 2], [99.995, 2], [1000, 0]] as [$value, $decimals]) {
            $this->assertSame(number_format($value, $decimals), ReaderLanguage::number($value, $decimals), 'English is PHP number_format');
        }
        $this->assertSame('1234.5', ReaderLanguage::number(1234.5, 2, false, true));
        $this->assertSame('2.5', ReaderLanguage::number(2.50, 2, false, true));
        $this->assertSame('5', ReaderLanguage::number(5.00, 2, false, true));
        $this->assertSame('1200', ReaderLanguage::number(1200, 0, false, true), 'zeros of a whole number stay');

        $intl = class_exists(\NumberFormatter::class);
        $this->assertSame($intl ? '1.234.567' : '1,234,567', ReaderLanguage::number(1234567, 0, true, false, 'de'));
        $this->assertSame($intl ? '2,5' : '2.5', ReaderLanguage::number(2.50, 2, false, true, 'de'));
        $this->assertSame($intl ? '2,5' : '2.5', ReaderLanguage::in('de', fn () => ReaderLanguage::number(2.5, 1)));
    }

    // ── Scan pins: a gap that comes back fails here ─────────────────────────────────────────

    /** Date formats with a day or month name that stay as they are, each with its reason. */
    private const DATE_FORMATS_ALLOWED = [
        'app/Services/Assistant/AssistantService.php' => 'Right now (UTC): a line of the model prompt, which is English.',
        'app/Services/Outside/PhoneAttendant.php' => 'The time now in the prompt of the phone assistant (PhoneAttendantBrain), which is English.',
        'app/Services/Assistant/SpokenTasks.php' => 'The English day name is compared with the English word the person said.',
    ];

    public function test_pin_no_server_date_format_with_a_day_or_month_name_is_outside_the_helper(): void
    {
        $found = [];
        foreach ($this->code(['app', 'resources/views']) as $path => $code) {
            if (str_starts_with($path, 'app/Console/') || $path === 'app/Support/ReaderLanguage.php' || isset(self::DATE_FORMATS_ALLOWED[$path])) {
                continue;
            }
            // The PHP date() call and the long forms of Carbon write English names as well.
            foreach (['toDayDateTimeString', 'toFormattedDateString', 'toFormattedDayDateString'] as $long) {
                if (str_contains($code, $long.'(')) {
                    $found[] = $path.': '.$long.'()';
                }
            }
            preg_match_all("/(?:->format|(?<![\w>:\$])date)\(\s*'((?:[^'\\\\]|\\\\.)*)'/", $code, $m);
            foreach ($m[1] as $format) {
                $bare = (string) preg_replace('/\\\\./', '', $format);
                // An HTTP or mail date header is English by its standard.
                if (preg_match('/[DlMFAa]/', $bare) && ! str_starts_with($bare, 'D, d M Y')) {
                    $found[] = $path.": format('".$format."')";
                }
            }
        }
        $this->assertSame([], $found, "A date a person reads goes through ReaderLanguage::date(\$when, 'format'), which uses the day and month names of the reader.");
        foreach (array_keys(self::DATE_FORMATS_ALLOWED) as $path) {
            $this->assertFileExists(base_path($path), 'an allowed place that is gone leaves the list');
        }
    }

    /**
     * Places where PHP number_format stays, with the most calls each may hold and the reason. A call
     * in a new place, or one more call in a listed place, fails: a number a person reads or hears
     * goes through ReaderLanguage::number().
     */
    private const NUMBER_FORMAT_ALLOWED = [
        'app/Domain/Counting/CountResult.php' => [3, 'The stored record of a count. A record holds one language.'],
        'app/Domain/Forms/Handlers/ManualDistrictDraw.php' => [1, 'A districting file of the operator (not changed in this wave).'],
        'app/Http/Controllers/BuildProgressController.php' => [1, 'The build page of the operator.'],
        'app/Http/Controllers/Civic/PetitionController.php' => [4, 'A value the page gets as data. The page formats it.'],
        'app/Http/Controllers/Legislature/CommitteeController.php' => [1, 'A value the page gets as data.'],
        'app/Http/Controllers/LegislatureController.php' => [3, 'Districting: a tolerance for a query, and a districting message of the operator.'],
        'app/Http/Controllers/RasterTileController.php' => [1, 'A number inside a query.'],
        'app/Jobs/AutoscaleWorkerJob.php' => [1, 'A log label of the engine.'],
        'app/Services/Atlas/AtlasPeople.php' => [1, 'A key, not text.'],
        'app/Services/Demo/CohortBallotExpander.php' => [2, 'The simulation.'],
        'app/Services/Flows/Civic/ShareGuide.php' => [1, 'A value that is also read back as a number.'],
        'app/Services/I18n/LanguagePackageCatalog.php' => [1, 'The report for a translator, in English.'],
        'app/Services/Media/Cuts/CutRange.php' => [1, 'A time for a media program.'],
        'app/Services/Organizations/OrgConversionService.php' => [4, 'The stored text of a finding and a bill. A record holds one language.'],
        'app/Services/Organizations/OrgOwnershipService.php' => [1, 'A stored number.'],
        'app/Services/Outside/PhoneAttendant.php' => [1, 'A price as the owner typed it. The field of the page reads it back as a number.'],
        'app/Services/PetitionService.php' => [2, 'The public record of a petition, and a value the page gets as data.'],
        'app/Support/ReaderLanguage.php' => [2, 'The helper itself: English is written as number_format writes it.'],
    ];

    public function test_pin_no_new_number_format_for_a_person_is_outside_the_helper(): void
    {
        $found = [];
        foreach ($this->code(['app', 'resources/views']) as $path => $code) {
            if (str_starts_with($path, 'app/Console/')) {
                continue;
            }
            $count = preg_match_all('/(?<![A-Za-z_:>])number_format\(/', $code);
            if ($count > (self::NUMBER_FORMAT_ALLOWED[$path][0] ?? 0)) {
                $found[] = $path.': '.$count.' calls of number_format, '.(self::NUMBER_FORMAT_ALLOWED[$path][0] ?? 0).' allowed';
            }
        }
        $this->assertSame([], $found, 'A number a person reads or hears goes through ReaderLanguage::number(). A number for a program or a stored record is added to the list with its reason.');
    }

    public function test_pin_no_notice_is_worded_before_the_notifier_knows_its_reader(): void
    {
        // A notifier call whose title is finished translated text: source, priority, then __( directly.
        $allowed = [
            'app/Services/Flows/Offers/FlowOffers.php' => 'The whole notice is made inside ReaderLanguage::as() for the person.',
        ];
        $found = [];
        foreach ($this->code(['app']) as $path => $code) {
            if (! str_contains($code, 'Notifier') || str_starts_with($path, 'app/Console/')) {
                continue;
            }
            if (preg_match_all('/,\s*[123],\s*(?:mb_substr\()?(?:__|trans_choice)\(/', $code, $m) && ! isset($allowed[$path])) {
                $found[] = $path.': '.count($m[0]).' notifier calls with a finished translated title';
            }
        }
        $this->assertSame([], $found, 'Give the notifier the title and the body as functions: fn () => __(...). It makes them in the language of each reader.');
        $this->assertStringContainsString('ReaderLanguage::as($user', (string) file_get_contents(base_path('app/Services/Flows/Offers/FlowOffers.php')));

        // The senders that run outside a request of the reader make their text in the language of the reader.
        foreach ([
            'app/Services/Notifications/AppNotificationService.php' => 'ReaderLanguage::as((string) $device->user_id',
            'app/Services/Notifier/Notifier.php' => 'ReaderLanguage::as((string) $row->user_id',
            'app/Services/NodeMail/PasswordResetByMail.php' => 'ReaderLanguage::as($person',
            'app/Services/Articles/ArticleMail.php' => '->locale(self::languageOf($reader))',
            'app/Services/Mesh/CarriedFilings.php' => 'ReaderLanguage::as((string) $row->user_id',
            'app/Services/Backup/BackupAlerts.php' => 'ReaderLanguage::as($userId',
            'app/Jobs/AnnounceInstitutionOpeningJob.php' => '$words(0), $words(1)',
        ] as $path => $mark) {
            $this->assertStringContainsString($mark, (string) file_get_contents(base_path($path)), $path.' makes its text in the language of the reader');
        }
    }

    public function test_pin_every_voice_channel_sets_the_language_of_the_person_before_any_text(): void
    {
        // The room loop, a satellite, Alexa and every other key route pass this middleware.
        $key = (string) file_get_contents(base_path('app/Http/Middleware/AuthenticateApiKey.php'));
        $this->assertSame(1, substr_count($key, 'ReaderLanguage::useFor('), 'the key path sets the language; a browser session has it from SetLocale');
        $this->assertLessThan(strpos($key, 'return $next($request);', strpos($key, "attributes->set('api_key_id'")), strpos($key, 'ReaderLanguage::useFor($user)'));

        // The phone: the spoken menu, the call assistant and a text reply.
        $twilio = (string) file_get_contents(base_path('app/Http/Controllers/Personal/TwilioHookController.php'));
        $this->assertLessThan(strpos($twilio, 'app(TwilioVoice::class)'), strpos($twilio, 'ReaderLanguage::useFor('), 'before any text of the call is made');
        $this->assertStringContainsString('ReaderLanguage::useFor(', (string) file_get_contents(base_path('app/Http/Controllers/Personal/OutsideController.php')));

        // No Say and no speech Gather of Twilio without the language of the owner.
        $voice = (string) file_get_contents(base_path('app/Services/Outside/TwilioVoice.php'));
        $this->assertSame(0, substr_count($voice, "'<Say>'"), 'each Say carries self::lang()');
        $this->assertSame(0, preg_match('/<Gather input="speech"(?!\'\.self::lang\(\))/', $voice), 'the speech Gather carries self::lang()');

        // Speech to text and the room voice read the language of the person. The setting is the fallback.
        $speech = (string) file_get_contents(base_path('app/Services/Assistant/Voice/WyomingSpeech.php'));
        $this->assertSame(1, preg_match("/'transcribe', \['language' => \\\$this->sttHost === null \? self::hearingLanguage\(\)/", $speech));
        $this->assertStringContainsString('LanguageVoices::voiceFor(\App\Support\ReaderLanguage::of($userId))', (string) file_get_contents(base_path('app/Services/Assistant/Brain/BrainRoster.php')));
        $compose = (string) file_get_contents(base_path('docker-compose.voice-assistant.yml'));
        $this->assertStringNotContainsString('--language en', $compose, 'the speech services read the fallback language from the settings of the box');
    }

    public function test_pin_each_prompt_builder_names_the_answer_language(): void
    {
        $service = (string) file_get_contents(base_path('app/Services/Assistant/AssistantService.php'));
        $this->assertSame(5, substr_count($service, 'ReaderLanguage::answerLine('), 'the standing instructions, the ones of a shared assistant, the ones in a room, the guest prompt and the summary prompt');
        $this->assertSame(1, preg_match('/Keep answers short and plain\.\'\s*\n\s*\/\/[^\n]*\n\s*\."\\\\n"\.ReaderLanguage::answerLine\(\$userId\)/', $service), 'the line follows the standing instructions of the person');
        $this->assertStringContainsString('ReaderLanguage::answerLine((string) ($turn[\'user_id\'] ?? \'\'))', (string) file_get_contents(base_path('app/Services/Assistant/Brain/AgentQuestionBrain.php')));
        // The prompts stay English: the line is not a catalogue text.
        $this->assertStringNotContainsString('__(', (new \ReflectionMethod(ReaderLanguage::class, 'answerLine'))->getDocComment().$this->body(ReaderLanguage::class, 'answerLine'));
    }

    /** @param list<string> $roots @return iterable<string, string> path => code */
    private function code(array $roots): iterable
    {
        foreach ($roots as $root) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($root), \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $path = str_replace('\\', '/', substr($file->getPathname(), strlen(base_path()) + 1));
                    yield $path => (string) file_get_contents($file->getPathname());
                }
            }
        }
    }

    private function body(string $class, string $method): string
    {
        $m = new \ReflectionMethod($class, $method);
        $lines = file((string) $m->getFileName());

        return implode('', array_slice($lines, $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1));
    }
}
