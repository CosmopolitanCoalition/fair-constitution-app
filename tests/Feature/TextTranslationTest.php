<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Media\Translation\CaptionText;
use App\Services\Media\Translation\CaptionTranslator;
use App\Services\Media\Translation\MediaGlossary;
use App\Services\Media\Translation\TranslationModel;
use App\Services\Media\Worker\FakeMediaRunner;
use App\Services\Media\Worker\MediaRunner;
use App\Services\Media\Worker\MediaWorker;
use App\Services\Media\Worker\MediaWorkerSwitch;
use App\Services\Sharing\Audience;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane text-translation (W-0637): translation of a caption file or a transcript on the media worker,
 * the glossary of an owner, and the page beside the source.
 *
 * A caption file is translated with its times unchanged and the same number of lines. A glossary
 * term is used after it is added. The glossary of another owner is never read. A batch that comes
 * back with a different number of lines is refused and asked once more. A stranger cannot read the
 * result.
 *
 * Runs on the sqlite fixture connection with hand-made users and organization tables. No model is
 * called: a fake translator answers in place of the owner's model connection.
 */
class TextTranslationTest extends TestCase
{
    /** The folders made for one test, removed after it. */
    private array $folders = [];

    /** The fake translator. It records every call and follows a script of bad answers. */
    private $tr;

    private const SRT = "1\n00:00:01,000 --> 00:00:02,500\nWelcome to the node.\n\n2\n00:00:03,000 --> 00:00:05,000\nOpen the node page\nand choose a project.\n\n3\n00:00:06,000 --> 00:00:07,000\nThank you.\n";

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['media_glossary_terms', 'media_jobs', 'media_project_items', 'media_projects', 'media_worker_switch', 'organization_files', 'organization_media_libraries', 'org_staff_grants', 'org_memberships', 'organizations', 'users'] as $table) {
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
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_13_120000_create_households', '2026_12_18_100000_create_item_audiences', '2026_12_24_100000_organizations_own_assets',
            '2026_12_29_100000_create_media_worker_and_content_projects', '2026_12_29_130000_create_media_glossary_terms'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The organization tables, with only the columns the ownership facts read.
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('status')->default('active');
            $t->uuid('agent_user_id')->nullable();
            $t->uuid('parent_organization_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('org_memberships', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('user_id');
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('org_staff_grants', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('grantee_user_id');
            $t->string('task');
            $t->string('status')->default('active');
            $t->uuid('granted_by_user_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Storage::fake('local');
        Queue::fake();
        $this->app->instance(MediaRunner::class, new FakeMediaRunner);
        $this->tr = new class extends CaptionTranslator
        {
            /** @var list<array{lines: list<string>, terms: list<array<string, mixed>>, to: string}> */
            public array $calls = [];

            /** The next answers: 'short' gives one line less, 'ok' answers well. Empty means every answer is good. */
            public array $script = [];

            /** False: the fake ignores the glossary, as a careless model would. */
            public bool $useTerms = true;

            public function translate(array $lines, ?string $from, string $to, array $terms, array $llm): ?array
            {
                $this->calls[] = ['lines' => $lines, 'terms' => $terms, 'to' => $to];
                $out = [];
                foreach ($lines as $line) {
                    if ($this->useTerms) {
                        foreach ($terms as $t) {
                            $line = str_ireplace($t['term'], $t['required'], $line);
                        }
                    }
                    $out[] = '['.$to.'] '.$line;
                }
                $next = array_shift($this->script) ?? 'ok';

                return $next === 'short' ? array_slice($out, 0, -1) : $out;
            }
        };
        $this->app->instance(CaptionTranslator::class, $this->tr);
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->folders) as $dir) {
            $this->wipe($dir);
        }
        parent::tearDown();
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────────────

    private function wipe(string $dir): void
    {
        foreach (@scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir.DIRECTORY_SEPARATOR.$name;
            is_dir($path) && ! is_link($path) ? $this->wipe($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'),
            'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A connected media folder for the person. Returns the real folder. */
    private function mediaFolder(User $u): string
    {
        $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ttr-'.Str::lower(Str::random(10));
        mkdir($base);
        $this->folders[] = $base;
        $dir = $base.DIRECTORY_SEPARATOR.'media';
        mkdir($dir);
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => 'media', 'config' => json_encode(['root_path' => $dir]),
            'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);

        return (string) realpath($dir);
    }

    /** The person's own local model connection. It needs no key. */
    private function model(User $u): void
    {
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => 'local_model',
            'config' => json_encode(['endpoint' => 'http://127.0.0.1:11434/v1', 'model' => 'test-model']), 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** A project of the person with talk.srt in it. Returns [project id, caption item id]. */
    private function projectWithCaptions(User $u, string $content = self::SRT): array
    {
        $pid = $this->actingAs($u)->postJson('/workspace/content', ['name' => 'Spring talk'])->assertOk()->json('id');
        $this->postJson("/workspace/content/$pid/captions/upload", ['file' => UploadedFile::fake()->createWithContent('talk.srt', $content), 'lang' => 'en'])
            ->assertOk()->assertJsonPath('sources.0.name', 'talk.srt');
        $item = (string) DB::table('media_project_items')->where('project_id', $pid)->where('kind', 'captions')->value('id');

        return [$pid, $item];
    }

    /** Queues a translation as the person and runs its steps. Returns the job row. */
    private function translateNow(User $u, string $pid, string $item, string $to = 'es'): object
    {
        app(MediaWorkerSwitch::class)->set(true, null);
        $jid = $this->actingAs($u)->postJson("/workspace/content/$pid/translations", ['item_id' => $item, 'to' => $to, 'from' => 'en'])->assertOk()->json('job_id');
        $worker = app(MediaWorker::class);
        for ($i = 0; $i < 20 && DB::table('media_jobs')->where('id', $jid)->value('state') === 'running'; $i++) {
            $worker->step($jid);
        }

        return DB::table('media_jobs')->where('id', $jid)->first();
    }

    private function translated(string $pid, string $jobId): ?object
    {
        return DB::table('media_project_items')->where('project_id', $pid)->where('job_id', $jobId)->where('kind', 'translated_captions')->first();
    }

    // ── Tests ────────────────────────────────────────────────────────────────────────────────

    public function test_a_caption_file_is_translated_with_the_times_unchanged(): void
    {
        $ann = $this->person('ann@example.test');
        $root = $this->mediaFolder($ann);
        $this->model($ann);
        [$pid, $item] = $this->projectWithCaptions($ann);

        $job = $this->translateNow($ann, $pid, $item);
        $this->assertSame('done', $job->state, (string) $job->error);
        // Read the file, one batch, write the file.
        $this->assertSame(3, (int) $job->steps_done);

        $out = $this->translated($pid, $job->id);
        $this->assertNotNull($out);
        $this->assertSame('es', $out->lang);
        $this->assertSame($item, $out->source_item_id);
        $facts = json_decode((string) $out->facts, true);
        $this->assertTrue($facts['machine_translated']);
        $this->assertSame('machine', $facts['review']);
        $this->assertSame(4, $facts['lines']);
        $this->assertStringContainsString('/Translations/talk.es.srt', $out->path);

        $file = (string) file_get_contents($root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $out->path));
        $src = explode("\n", self::SRT);
        $dst = explode("\n", $file);
        $this->assertCount(count($src), $dst, 'The file keeps its number of lines.');
        $units = CaptionText::parse(self::SRT, 'srt')->units;
        foreach ($src as $i => $line) {
            if (in_array($i, $units, true)) {
                $this->assertSame('[es] '.$line, $dst[$i]);
            } else {
                $this->assertSame($line, $dst[$i], 'A number, a time or an empty line is unchanged.');
            }
        }
        $this->assertStringContainsString('00:00:03,000 --> 00:00:05,000', $file);

        // The translation page shows the lines beside the source. The owner corrects one line and marks it reviewed.
        $this->getJson("/workspace/content/$pid/translations/{$out->id}/data")->assertOk()
            ->assertJsonPath('page.rows.1.source', 'Open the node page')->assertJsonPath('page.rows.1.text', '[es] Open the node page')
            ->assertJsonPath('page.review', 'machine')->assertJsonPath('page.can_manage', true);
        $this->patchJson("/workspace/content/$pid/translations/{$out->id}/lines", ['lines' => ['1' => "Abra la página\ndel nodo"]])->assertOk()
            ->assertJsonPath('page.rows.1.text', 'Abra la página del nodo');
        $this->patchJson("/workspace/content/$pid/translations/{$out->id}/lines", ['lines' => ['2' => '  ']])->assertStatus(422);
        $this->patchJson("/workspace/content/$pid/translations/{$out->id}/lines", ['lines' => ['9' => 'x']])->assertStatus(422);
        // A line with a time mark would read as a time line and move the cues. It is refused.
        $this->patchJson("/workspace/content/$pid/translations/{$out->id}/lines", ['lines' => ['2' => 'a --> b']])->assertStatus(422);
        $after = explode("\n", (string) file_get_contents($root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $out->path)));
        $this->assertCount(count($src), $after);
        $this->assertSame('00:00:03,000 --> 00:00:05,000', $after[5]);
        $this->assertSame('Abra la página del nodo', $after[6]);
        $this->postJson("/workspace/content/$pid/translations/{$out->id}/review", ['reviewed' => true])->assertOk()->assertJsonPath('page.review', 'reviewed');
        $this->getJson("/workspace/content/$pid/translations")->assertOk()->assertJsonPath('translations.0.review', 'reviewed');
    }

    public function test_a_glossary_term_is_used_after_it_is_added_and_a_missing_term_is_flagged_not_changed(): void
    {
        $ann = $this->person('ann@example.test');
        $this->mediaFolder($ann);
        $this->model($ann);
        [$pid, $item] = $this->projectWithCaptions($ann);

        $first = $this->translated($pid, $this->translateNow($ann, $pid, $item)->id);
        $this->assertStringNotContainsString('nodo', (string) json_encode($this->tr->calls));

        // The owner adds a term. The next translation gives it to the model and the lines use it.
        $this->actingAs($ann)->postJson('/workspace/content/glossary/terms', ['owner_kind' => 'person', 'owner_id' => $ann->id, 'term' => 'node', 'lang' => 'es', 'required' => 'nodo', 'note' => 'Our word'])
            ->assertOk()->assertJsonPath('terms.0.required', 'nodo');
        $this->tr->calls = [];
        $job = $this->translateNow($ann, $pid, $item);
        $this->assertSame('done', $job->state, (string) $job->error);
        $this->assertSame([['term' => 'node', 'required' => 'nodo', 'note' => 'Our word']], $this->tr->calls[0]['terms']);
        $second = $this->translated($pid, $job->id);
        $this->assertSame(0, json_decode((string) $second->facts, true)['flags']);
        $this->getJson("/workspace/content/$pid/translations/{$second->id}/data")->assertOk()
            ->assertJsonPath('page.rows.0.text', '[es] Welcome to the nodo.')->assertJsonPath('page.flags', 0);
        // A second file into the same language keeps the first one.
        $this->assertNotSame($first->path, $second->path);

        // The first translation was made before the term. Its lines lack the term now, and are flagged, not changed.
        $this->getJson("/workspace/content/$pid/translations/{$first->id}/data")->assertOk()
            ->assertJsonPath('page.flags', 2)->assertJsonPath('page.rows.0.text', '[es] Welcome to the node.')
            ->assertJsonPath('page.rows.0.flags.0.required', 'nodo');

        // A model that ignores the glossary: the job counts the lines for the owner and leaves them as they came.
        $this->tr->useTerms = false;
        $third = $this->translated($pid, $this->translateNow($ann, $pid, $item)->id);
        $this->assertSame(2, json_decode((string) $third->facts, true)['flags']);
        $this->getJson("/workspace/content/$pid/translations/{$third->id}/data")->assertOk()->assertJsonPath('page.rows.1.text', '[es] Open the node page');
    }

    public function test_the_glossary_of_another_owner_is_never_used(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $this->mediaFolder($ann);
        $this->model($ann);
        // Bo keeps a term for himself and for his organization. Ann is in neither.
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Other Club', 'status' => 'active', 'agent_user_id' => $bo->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($bo)->postJson('/workspace/content/glossary/terms', ['owner_kind' => 'person', 'owner_id' => $bo->id, 'term' => 'node', 'lang' => 'es', 'required' => 'NUDO'])->assertOk();
        $this->postJson('/workspace/content/glossary/terms', ['owner_kind' => 'organization', 'owner_id' => $org, 'term' => 'project', 'lang' => 'es', 'required' => 'PROYECTO'])->assertOk();
        // Ann cannot add to or read another owner's glossary.
        $this->actingAs($ann)->postJson('/workspace/content/glossary/terms', ['owner_kind' => 'person', 'owner_id' => $bo->id, 'term' => 'x', 'lang' => 'es', 'required' => 'y'])->assertStatus(422);
        $this->getJson('/workspace/content/glossary/terms?owner_kind=person&owner_id='.$bo->id)->assertNotFound();
        $this->getJson('/workspace/content/glossary/terms?owner_kind=organization&owner_id='.$org)->assertNotFound();
        $this->actingAs($ann)->postJson('/workspace/content/glossary/terms', ['owner_kind' => 'person', 'owner_id' => $ann->id, 'term' => 'thank you', 'lang' => 'es', 'required' => 'gracias'])->assertOk();

        [$pid, $item] = $this->projectWithCaptions($ann);
        $job = $this->translateNow($ann, $pid, $item);
        $this->assertSame('done', $job->state, (string) $job->error);
        foreach ($this->tr->calls as $call) {
            $this->assertSame(['thank you'], array_column($call['terms'], 'term'), 'Only the glossary of the owner of the project is read.');
        }
        $out = $this->translated($pid, $job->id);
        $page = $this->getJson("/workspace/content/$pid/translations/{$out->id}/data")->assertOk()->json('page');
        $text = implode("\n", array_column($page['rows'], 'text'));
        $this->assertStringNotContainsString('NUDO', $text);
        $this->assertStringNotContainsString('PROYECTO', $text);
        $this->assertStringContainsString('gracias', $text);
        $this->assertSame([], app(MediaGlossary::class)->termsFor('person', (string) $ann->id, 'fr'));
    }

    public function test_a_batch_with_the_wrong_number_of_lines_is_refused_and_asked_once_more(): void
    {
        $ann = $this->person('ann@example.test');
        $root = $this->mediaFolder($ann);
        $this->model($ann);
        [$pid, $item] = $this->projectWithCaptions($ann);

        // One wrong answer: the batch is asked once more, and the second answer is kept.
        $this->tr->script = ['short', 'ok'];
        $job = $this->translateNow($ann, $pid, $item);
        $this->assertSame('done', $job->state, (string) $job->error);
        $this->assertCount(2, $this->tr->calls);
        $this->assertSame($this->tr->calls[0]['lines'], $this->tr->calls[1]['lines'], 'The same batch is asked again.');
        $out = $this->translated($pid, $job->id);
        $this->assertSame(count(explode("\n", self::SRT)), count(explode("\n", (string) file_get_contents($root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $out->path)))));

        // Two wrong answers: the step fails and nothing is written. A start asks again from the same batch.
        $this->tr->calls = [];
        $this->tr->script = ['short', 'short', 'short'];
        $job = $this->translateNow($ann, $pid, $item);
        $this->assertSame('failed', $job->state);
        $this->assertCount(2, $this->tr->calls, 'Refused, then asked once more. No third time.');
        $this->assertStringContainsString('different number of lines', (string) $job->error);
        $this->assertSame(1, (int) $job->steps_done);
        $this->assertNull($this->translated($pid, $job->id));

        $this->tr->script = [];
        $this->actingAs($ann)->postJson("/workspace/content/jobs/{$job->id}/resume")->assertOk();
        $worker = app(MediaWorker::class);
        for ($i = 0; $i < 20 && DB::table('media_jobs')->where('id', $job->id)->value('state') === 'running'; $i++) {
            $worker->step($job->id);
        }
        $this->assertSame('done', DB::table('media_jobs')->where('id', $job->id)->value('state'));
        $this->assertNotNull($this->translated($pid, $job->id));
    }

    public function test_a_stranger_cannot_read_the_result(): void
    {
        $ann = $this->person('ann@example.test');
        $cy = $this->person('cy@example.test');
        $this->mediaFolder($ann);
        $this->model($ann);
        [$pid, $item] = $this->projectWithCaptions($ann);
        $out = $this->translated($pid, $this->translateNow($ann, $pid, $item)->id);

        $this->actingAs($cy)->getJson("/workspace/content/$pid/translations")->assertNotFound();
        $this->getJson("/workspace/content/$pid/translations/{$out->id}/data")->assertNotFound();
        $this->get("/workspace/content/$pid/translations/{$out->id}")->assertNotFound();
        $this->patchJson("/workspace/content/$pid/translations/{$out->id}/lines", ['lines' => ['0' => 'mine']])->assertStatus(422);
        $this->postJson("/workspace/content/$pid/translations/{$out->id}/review", ['reviewed' => true])->assertStatus(422);
        $this->postJson("/workspace/content/$pid/translations", ['item_id' => $item, 'to' => 'fr'])->assertStatus(422);
        $this->assertFalse(app(Audience::class)->may((string) $cy->id, 'media_project', $pid));
        $this->assertSame('machine', json_decode((string) DB::table('media_project_items')->where('id', $out->id)->value('facts'), true)['review']);
    }

    public function test_with_no_model_connection_the_page_says_so_and_no_job_is_made(): void
    {
        $ann = $this->person('ann@example.test');
        $this->mediaFolder($ann);
        [$pid, $item] = $this->projectWithCaptions($ann);

        $this->getJson("/workspace/content/$pid/translations")->assertOk()->assertJsonPath('has_model', false)->assertJsonPath('sources.0.id', $item);
        $this->postJson("/workspace/content/$pid/translations", ['item_id' => $item, 'to' => 'es'])
            ->assertStatus(422)->assertJsonPath('message', TranslationModel::NO_MODEL_PERSON);
        $this->assertSame(0, DB::table('media_jobs')->count());
        $this->assertSame([], $this->tr->calls);
        // The same language as the file is refused.
        $this->model($ann);
        $this->postJson("/workspace/content/$pid/translations", ['item_id' => $item, 'to' => 'en'])->assertStatus(422);
    }

    public function test_the_caption_reader_keeps_vtt_headers_and_transcripts(): void
    {
        $vtt = "WEBVTT\n\nNOTE a note\nthat is kept\n\ncue-1\n00:00.000 --> 00:01.000\nHello there\n";
        $text = CaptionText::parse($vtt, 'vtt');
        $this->assertSame(['Hello there'], $text->texts());
        $this->assertSame(str_replace('Hello there', 'Hola', $vtt), $text->render(['Hola']));
        $txt = CaptionText::parse("First line\r\n\r\nSecond line\r\n", 'txt');
        $this->assertSame(['First line', 'Second line'], $txt->texts());
        $this->assertSame("A\r\n\r\nB\r\n", $txt->render(['A', 'B']));
        $this->assertTrue(MediaGlossary::holds('Open the Node page', 'node'));
        $this->assertFalse(MediaGlossary::holds('nodes', 'node'));
    }
}
