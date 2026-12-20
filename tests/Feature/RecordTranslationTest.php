<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\PublicRecord;
use App\Models\User;
use App\Services\AuditService;
use App\Services\PublicRecordService;
use App\Services\RecordTranslation\RecordTranslationEngine;
use App\Services\RecordTranslation\RecordTranslations;
use App\Services\RecordTranslation\RecordTranslationSweep;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane record-translation (W-0705). Public records translated into the languages of the node.
 * Runs on the sqlite fixture connection with hand-made users and public_records tables.
 */
class RecordTranslationTest extends TestCase
{
    /** The segments the fake engine was asked to translate, call by call. */
    private array $calls = [];

    /** When true the fake engine does not answer. */
    private bool $engineDown = false;

    /** When true the fake engine answers with empty strings. */
    private bool $engineEmpty = false;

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
            $t->string('timezone')->default('UTC');
            $t->string('locale')->nullable();
            $t->text('languages')->nullable();
            $t->boolean('is_operator')->default(false);
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('public_records');
        Schema::create('public_records', function ($t) {
            $t->bigIncrements('seq');
            foreach (['id', 'kind', 'title', 'body', 'actor_user_id', 'actor_display', 'jurisdiction_id', 'legislature_id', 'via_form', 'via_workflow', 'via_clock',
                'subject_type', 'subject_id', 'translations', 'supersedes_record_id', 'source_server_id'] as $column) {
                $t->text($column)->nullable();
            }
            $t->integer('audit_seq')->nullable();
            $t->timestampTz('published_at')->nullable();
            $t->timestampTz('created_at')->nullable();
        });
        (require base_path('database/migrations/2027_01_04_180000_create_record_translation_memory.php'))->up();
        (require base_path('database/migrations/2027_01_25_110000_record_translation_backfill.php'))->up();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);

        $audit = $this->createMock(AuditService::class);
        $audit->method('append')->willReturnCallback(fn () => (new AuditEntry)->forceFill(['seq' => 1]));
        $this->app->instance(AuditService::class, $audit);
        $this->app->instance(PublicRecordService::class, new PublicRecordService($audit));
        config(['app.locale' => 'en']);
    }

    private function person(string $email, array $languages = [], bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert([
            'id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'),
            'languages' => json_encode($languages), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return User::query()->findOrFail($id);
    }

    /** The node translates records into these languages. */
    private function languages(array $codes): void
    {
        app(RecordTranslations::class)->save($this->person('op'.Str::random(4).'@example.test', [], true), $codes, false);
    }

    /** A fake engine: it puts the target language in front of each segment and keeps each call. */
    private function fakeEngine(): void
    {
        $test = $this;
        $this->app->instance(RecordTranslationEngine::class, new class($test) implements RecordTranslationEngine
        {
            public function __construct(private readonly RecordTranslationTest $test) {}

            public function translate(array $segments, string $from, string $to): ?array
            {
                return $this->test->engineCall($segments, $to);
            }

            public function name(): string
            {
                return 'fake';
            }
        });
    }

    /** Called by the fake engine. */
    public function engineCall(array $segments, string $to): ?array
    {
        $this->calls[] = $segments;
        if ($this->engineDown) {
            return null;
        }
        if ($this->engineEmpty) {
            return array_map(fn () => '', $segments);
        }

        return array_map(fn ($s) => '['.$to.'] '.$s, $segments);
    }

    private function publish(string $title, string $body, string $kind = 'act', array $attrs = []): PublicRecord
    {
        return app(PublicRecordService::class)->publish($kind, $title, $body, $attrs);
    }

    private function pending(?string $lang = null): int
    {
        return DB::table('record_translation_memory')->where('state', 'pending')->when($lang, fn ($q) => $q->where('target_lang', $lang))->count();
    }

    private function sweepOnce(?int $batches = null): array
    {
        return app(RecordTranslationSweep::class)->sweep(null, $batches);
    }

    public function test_publishing_makes_pending_entries_for_each_language(): void
    {
        $this->languages(['es', 'fr']);
        $this->publish('Act 1 - Parks', "The parks open at dawn.\n\nThe parks close at dusk.");
        // A title and two paragraphs, in two languages.
        $this->assertSame(3, $this->pending('es'));
        $this->assertSame(3, $this->pending('fr'));
        // The source language is never a target, and a per-member vote is not a text to translate.
        $this->assertSame(0, $this->pending('en'));
        $this->publish('Vote cast', 'Yes', 'vote');
        $this->assertSame(6, $this->pending());
        // With no languages chosen, nothing is queued.
        $this->languages([]);
        $this->publish('Act 2 - Roads', 'Roads are kept open.');
        $this->assertSame(6, $this->pending());
    }

    public function test_one_sweep_fills_the_memory_and_the_reader_sees_the_mark_and_the_original(): void
    {
        $this->fakeEngine();
        $this->languages(['es', 'fr']);
        $record = $this->publish('Act 1 - Parks', "The parks open at dawn.\n\nThe parks close at dusk.");
        $result = $this->sweepOnce();
        $this->assertSame(6, $result['filled']);
        $this->assertSame(0, $this->pending());

        $reader = $this->person('ana@example.test', ['es']);
        $page = $this->actingAs($reader)->getJson("/records/{$record->seq}/read")->assertOk()->json();
        // The reader's own language is chosen without asking.
        $this->assertSame('es', $page['language']);
        $this->assertTrue($page['complete']);
        $this->assertSame('machine', $page['segments'][1]['state']);
        $this->assertSame('[es] The parks open at dawn.', $page['segments'][1]['text']);
        // The original is always there to show.
        $this->assertSame('The parks open at dawn.', $page['segments'][1]['original']);
        // The original language shows the original, with no mark.
        $original = $this->actingAs($reader)->getJson("/records/{$record->seq}/read?lang=en")->assertOk()->json();
        $this->assertSame('original', $original['segments'][1]['state']);
        $this->assertSame('The parks open at dawn.', $original['segments'][1]['text']);
        // A visitor reads the record too.
        app('auth')->forgetGuards();
        $this->getJson("/records/{$record->seq}/read?lang=fr")->assertOk()->assertJsonPath('segments.0.text', '[fr] Act 1 - Parks');
    }

    public function test_a_missing_segment_shows_in_the_original_and_the_record_is_not_complete(): void
    {
        $this->fakeEngine();
        $this->languages(['es']);
        config(['record_translation.batch' => 1]);
        $record = $this->publish('Act 1 - Parks', "The parks open at dawn.\n\nThe parks close at dusk.");
        $this->sweepOnce(1);
        $page = $this->getJson("/records/{$record->seq}/read?lang=es")->assertOk()->json();
        $this->assertFalse($page['complete']);
        $this->assertSame(1, $page['translated']);
        $states = array_column($page['segments'], 'state');
        $this->assertSame(2, count(array_keys($states, 'original', true)));
        foreach ($page['segments'] as $segment) {
            if ($segment['state'] === 'original') {
                $this->assertSame($segment['original'], $segment['text']);
            }
        }
    }

    public function test_a_changed_paragraph_is_translated_again_and_nothing_else(): void
    {
        $this->fakeEngine();
        $this->languages(['es']);
        $first = $this->publish('Act 1 - Parks', "The parks open at dawn.\n\nThe parks close at dusk.");
        $this->sweepOnce();
        $this->calls = [];
        // A correction keeps the title and the first paragraph and changes the second.
        $this->publish('Act 1 - Parks', "The parks open at dawn.\n\nThe parks close at ten at night.", 'correction', ['supersedes_record_id' => $first->id]);
        $this->assertSame(1, $this->pending('es'));
        $this->sweepOnce();
        $this->assertSame([['The parks close at ten at night.']], $this->calls);
    }

    public function test_with_no_engine_the_promise_is_the_true_sentence(): void
    {
        $this->languages(['es']);
        $records = app(RecordTranslations::class);
        // The default provider of this node is the stub, which is no engine.
        $this->assertNull($records->engineKind());
        $this->assertFalse($records->promise()['active']);
        $this->publish('Act 1 - Parks', 'The parks open at dawn.');
        $result = $this->sweepOnce();
        $this->assertSame(0, $result['filled']);
        $this->assertSame(2, $this->pending('es'));
        $catalog = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_personal.json')), true);
        $this->assertSame('Public records are shown in the language they were written in. This box does not translate them yet.', $catalog['rtr_promise_none']);
        foreach (['js/Pages/Auth/Register.vue', 'js/Pages/Civic/MyRecord.vue'] as $page) {
            $this->assertStringNotContainsString('Records are translated per your selection', (string) file_get_contents(resource_path($page)));
        }
        // With an engine the promise holds.
        $this->fakeEngine();
        $this->assertTrue(app(RecordTranslations::class)->promise()['active']);
    }

    public function test_a_reviewed_segment_keeps_its_mark_and_its_history(): void
    {
        $this->fakeEngine();
        $this->languages(['es']);
        $record = $this->publish('Act 1 - Parks', 'The parks open at dawn.');
        $this->sweepOnce();
        $page = $this->getJson("/records/{$record->seq}/read?lang=es")->json();
        $memoryId = $page['segments'][1]['memory_id'];

        // A person who does not read the language cannot review it.
        $stranger = $this->person('bo@example.test', ['fr']);
        $this->actingAs($stranger)->postJson("/records/translations/{$memoryId}/review", ['text' => 'Otra cosa.'])->assertStatus(422);
        $reader = $this->person('ana@example.test', ['es']);
        $this->actingAs($reader)->postJson("/records/translations/{$memoryId}/review", ['text' => 'Los parques abren al amanecer.'])->assertOk()
            ->assertJsonPath('history.0.new', 'Los parques abren al amanecer.')
            ->assertJsonPath('history.0.previous', '[es] The parks open at dawn.');

        // The same paragraph in a later record reuses the reviewed translation. Nothing new is queued for it.
        $later = $this->publish('Act 2 - Parks again', 'The parks open at dawn.');
        $this->assertSame(1, $this->pending('es'));
        $this->sweepOnce();
        $again = $this->getJson("/records/{$later->seq}/read?lang=es")->json();
        $this->assertSame('reviewed', $again['segments'][1]['state']);
        $this->assertSame('Los parques abren al amanecer.', $again['segments'][1]['text']);
        $this->assertSame('machine', $again['segments'][0]['state']);
    }

    public function test_the_sweep_resumes_and_a_broken_engine_marks_failed_parts(): void
    {
        $this->fakeEngine();
        $this->languages(['es']);
        config(['record_translation.batch' => 2, 'record_translation.attempts' => 2]);
        $this->publish('Act 1', "One.\n\nTwo.\n\nThree.\n\nFour.");
        $this->assertSame(5, $this->pending('es'));
        $first = $this->sweepOnce(1);
        $this->assertSame(2, $first['filled']);
        $this->assertSame(3, $this->pending('es'));
        // The next sweep goes on where the last one stopped.
        $this->sweepOnce();
        $this->assertSame(0, $this->pending('es'));

        // An engine that does not answer: each sweep adds one attempt and stops. At the limit the parts are failed.
        $this->publish('Act 2', 'Five.');
        $this->engineDown = true;
        $this->sweepOnce();
        $this->assertSame(2, $this->pending('es'));
        $this->sweepOnce();
        $this->assertSame(0, $this->pending('es'));
        $this->assertSame(2, DB::table('record_translation_memory')->where('state', 'failed')->count());
        // The operator sends them back.
        $this->assertSame(2, app(RecordTranslations::class)->retryFailed());
        $this->engineDown = false;
        $this->sweepOnce();
        $this->assertSame(0, DB::table('record_translation_memory')->whereIn('state', ['pending', 'failed'])->count());
    }

    public function test_empty_answers_count_as_attempts_and_do_not_loop(): void
    {
        $this->fakeEngine();
        $this->languages(['es']);
        config(['record_translation.attempts' => 2]);
        $this->publish('Act 1', 'One.');
        $this->engineEmpty = true;
        $result = $this->sweepOnce();
        // One call only: the run stops when a batch fills nothing.
        $this->assertCount(1, $this->calls);
        $this->assertSame(0, $result['filled']);
        $this->assertSame(2, $this->pending('es'));
        $this->sweepOnce();
        $this->assertSame(2, DB::table('record_translation_memory')->where('state', 'failed')->count());
    }

    public function test_a_reader_who_lists_the_source_language_first_reads_the_original(): void
    {
        $this->fakeEngine();
        $this->languages(['es']);
        $record = $this->publish('Act 1 - Parks', 'The parks open at dawn.');
        $this->sweepOnce();
        $reader = $this->person('ana@example.test', ['en', 'es']);
        $this->actingAs($reader)->getJson("/records/{$record->seq}/read")->assertOk()->assertJsonPath('language', 'en');
    }

    public function test_only_the_operator_changes_the_settings_and_everyone_reads_them(): void
    {
        $person = $this->person('ana@example.test');
        $this->actingAs($person)->getJson('/settings/record-translation/data')->assertOk()->assertJsonPath('can_manage', false);
        $this->actingAs($person)->putJson('/settings/record-translation', ['languages' => ['es'], 'use_node_model' => false])->assertForbidden();
        $operator = $this->person('op@example.test', [], true);
        $this->actingAs($operator)->putJson('/settings/record-translation', ['languages' => ['es', 'en', 'xx'], 'use_node_model' => true])->assertOk()
            ->assertJsonPath('languages', ['es'])
            ->assertJsonPath('use_node_model', true);
    }

    /**
     * W-0705: records published before a language was chosen are queued too. The sweep walks the
     * older records from the newest to the oldest in bounded steps and keeps its place.
     */
    public function test_records_published_before_a_language_was_chosen_are_translated_by_later_sweeps(): void
    {
        $this->fakeEngine();
        $old = $this->publish('Act 1 - Parks', 'The parks open at dawn.');
        $older = $this->publish('Act 0 - Roads', 'Roads are kept open.');
        $this->publish('Vote cast', 'Yes', 'vote');
        $this->assertSame(0, $this->pending(), 'No language is chosen yet, so nothing is queued.');

        $records = app(RecordTranslations::class);
        $this->assertFalse($records->backfillOpen(), 'With no language there is nothing to walk.');
        $this->languages(['es']);
        $this->assertTrue($records->backfillOpen());
        $this->assertTrue($records->summary(null)['older_records_waiting']);

        // One record at a step, the newest first. A stop after one step keeps the place.
        config(['record_translation.batch' => 1]);
        $step = $records->backfillStep(1);
        $this->assertSame(['records' => 1, 'queued' => 2, 'done' => false], $step);
        $this->assertSame((int) $older->seq, (int) DB::table('record_translation_settings')->value('backfill_seq'), 'The per-member vote is skipped; the newest act is queued first.');
        config(['record_translation.batch' => null]);

        // One sweep finishes the walk and translates what it queued.
        $this->sweepOnce();
        $this->assertFalse($records->backfillOpen());
        $this->assertSame(0, $this->pending());
        foreach ([$old, $older] as $record) {
            $page = $this->getJson("/records/{$record->seq}/read?lang=es")->assertOk()->json();
            $this->assertTrue($page['complete']);
            $this->assertSame('machine', $page['segments'][0]['state']);
        }
        // A finished walk reads no record again.
        $this->calls = [];
        $this->sweepOnce();
        $this->assertSame([], $this->calls);

        // A second language starts the walk again for that language only: Spanish is in the memory already.
        $this->languages(['es', 'fr']);
        $this->assertTrue($records->backfillOpen());
        $this->assertNull(DB::table('record_translation_settings')->value('backfill_seq'));
        $this->sweepOnce();
        $this->assertFalse($records->backfillOpen());
        $this->getJson("/records/{$old->seq}/read?lang=fr")->assertOk()->assertJsonPath('complete', true)->assertJsonPath('segments.1.text', '[fr] The parks open at dawn.');
        $this->assertSame(4, DB::table('record_translation_memory')->where('target_lang', 'es')->count(), 'Nothing was queued twice.');
        // Saving the same languages again does not start the walk.
        $this->languages(['fr', 'es']);
        $this->assertFalse($records->backfillOpen());
    }

    /** With no engine the walk does not run, so the memory does not fill with rows nobody translates. */
    public function test_the_walk_over_older_records_waits_for_an_engine(): void
    {
        $this->publish('Act 1 - Parks', 'The parks open at dawn.');
        $this->languages(['es']);
        $this->sweepOnce();
        $this->assertSame(0, $this->pending());
        $this->assertTrue(app(RecordTranslations::class)->backfillOpen());
    }

    /**
     * W-0705, the whole done-when with the node's shared model as the engine. The model is an outside
     * program, so its HTTP answer is a double. Everything on this side of the call is the real code:
     * the engine class, the request it sends, the sweep, the memory and the reader's page.
     */
    public function test_a_record_published_in_english_shows_in_the_second_language_after_one_sweep_through_the_node_model(): void
    {
        $sent = [];
        \Illuminate\Support\Facades\Http::fake(function ($request) use (&$sent) {
            $sent[] = $request;
            $lines = json_decode((string) $request['messages'][1]['content'], true);

            return \Illuminate\Support\Facades\Http::response(['choices' => [['message' => ['content' => json_encode(array_map(fn ($l) => 'ES: '.$l, $lines))]]]]);
        });
        $engine = new \App\Services\RecordTranslation\NodeModelRecordEngine(
            ['endpoint' => 'https://model.example.org/v1', 'model' => 'test-model', 'key' => ''],
            app(\App\Services\RecordTranslation\RecordSegmentTranslator::class),
        );
        $this->app->instance(RecordTranslationEngine::class, $engine);

        // A node with two languages: English, the language of its records, and Spanish.
        $this->languages(['es']);
        $this->assertSame('en', app(RecordTranslations::class)->sourceLanguage());
        $this->assertTrue(app(RecordTranslations::class)->promise()['active']);
        $record = $this->publish('Act 7 - Markets', "The market opens on Friday.\n\nStalls are free for residents.");
        $result = $this->sweepOnce();
        $this->assertSame(3, $result['filled']);
        $this->assertSame(0, $result['left']);

        // One request went to the model: the address, the model, and the three parts as a list.
        $this->assertCount(1, $sent);
        $this->assertSame('https://model.example.org/v1/chat/completions', $sent[0]->url());
        $this->assertSame('test-model', $sent[0]['model']);
        $this->assertStringContainsString('public government records', $sent[0]['messages'][0]['content']);
        $asked = json_decode($sent[0]['messages'][1]['content'], true);
        sort($asked);
        $this->assertSame(['Act 7 - Markets', 'Stalls are free for residents.', 'The market opens on Friday.'], $asked);

        // A reader who chose Spanish sees the record in Spanish with the machine mark.
        $reader = $this->person('ana@example.test', ['es']);
        $page = $this->actingAs($reader)->getJson("/records/{$record->seq}/read")->assertOk()->json();
        $this->assertSame('es', $page['language']);
        $this->assertTrue($page['complete']);
        $this->assertSame(['machine', 'machine', 'machine'], array_column($page['segments'], 'state'));
        $this->assertSame('ES: The market opens on Friday.', $page['segments'][1]['text']);
        $this->assertSame('node_model:test-model', DB::table('record_translation_memory')->value('engine'));
        // The words of the two marks on the page.
        $words = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_personal.json')), true);
        $reading = (string) file_get_contents(resource_path('js/Pages/System/RecordReader.vue'));
        $this->assertStringContainsString("s.state === 'machine') return { tone: 'info', icon: 'languages', label: t('c_personal.rtr_mark_machine') }", $reading);
        $this->assertStringContainsString("s.state === 'reviewed') return { tone: 'ok', icon: 'check', label: t('c_personal.rtr_mark_reviewed') }", $reading);
        $this->assertSame(['Machine translated', 'Reviewed'], [$words['rtr_mark_machine'], $words['rtr_mark_reviewed']]);

        // A model that answers with a list of the wrong length translates nothing.
        \Illuminate\Support\Facades\Http::swap(new \Illuminate\Http\Client\Factory);
        \Illuminate\Support\Facades\Http::fake(fn () => \Illuminate\Support\Facades\Http::response(['choices' => [['message' => ['content' => '["only one"]']]]]));
        $this->publish('Act 8 - Lamps', 'Lamps are lit at dusk.');
        $bad = $this->sweepOnce();
        $this->assertSame(0, $bad['filled']);
        $this->assertSame(2, $this->pending('es'));
    }
}
