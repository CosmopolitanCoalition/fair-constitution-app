<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\Approvals;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\Content\ContentTools;
use App\Services\Assistant\ToolCatalog;
use App\Services\Media\Projects\ContentProjects;
use App\Services\Media\Recording\SpeechToText;
use App\Services\Media\Translation\CaptionTranslator;
use App\Services\Media\Translation\TranslationModel;
use App\Services\Media\Worker\FakeMediaRunner;
use App\Services\Media\Worker\MediaRunner;
use App\Services\Media\Worker\MediaRunResult;
use App\Services\Media\Worker\MediaWorker;
use App\Services\Media\Worker\MediaWorkerSwitch;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane content-tools (W-0640): the assistant tools of the content pipeline.
 *
 * "Make a vertical clip of the first minute" and "translate the captions to Spanish" each give an
 * approval card and queue nothing. After the yes, one job is queued with the right range and shape,
 * or the right language. "Where is my video" gives the stage and the job progress and starts
 * nothing. A project of another person is not found. The refusals are plain sentences. On a shared
 * display with nobody signed in the tools are not offered.
 *
 * Runs on the sqlite fixture connection with hand-made users. With no model connected the phrase
 * router reads the words. A translation needs the person's model connection, and then the model
 * makes the tool call, so that test calls the tool as the model does. No real program runs: the fake runner answers in place of ffmpeg and
 * ffprobe, and a fake translator answers in place of the model.
 */
class ContentToolsTest extends TestCase
{
    /** The folders made for one test, removed after it. */
    private array $folders = [];

    private FakeMediaRunner $fake;

    /** The fake translator. It records every call. */
    private $tr;

    private const SRT = "1\n00:00:01,000 --> 00:00:02,500\nWelcome to the node.\n\n2\n00:00:03,000 --> 00:00:05,000\nThank you.\n";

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
            $t->string('locale')->nullable();
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials', '2026_12_13_120000_create_households',
            '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_16_110000_create_assistant_refusals_table', '2026_12_16_120000_create_assistant_tool_switches',
            '2026_12_16_140000_create_node_assistant_tables', '2026_12_18_100000_create_item_audiences', '2026_12_24_100000_organizations_own_assets',
            '2026_12_29_100000_create_media_worker_and_content_projects', '2026_12_29_130000_create_media_glossary_terms'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The organization tables the ownership facts read. No organization is made here.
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
        // No model is connected: the phrase router maps the words to the tool. The vault needs an application key.
        config(['assistant.endpoint' => null, 'assistant.model' => null, 'assistant.api_key' => null]);
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        }
        Cache::flush();
        Http::fake(['*' => Http::response([], 404)]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Storage::fake('local');
        Queue::fake();
        $this->fake = new FakeMediaRunner;
        $this->fake->respond('ffprobe', fn () => new MediaRunResult(0, (string) json_encode([
            'streams' => [['width' => 1920, 'height' => 1080]], 'format' => ['duration' => '120'],
        ])));
        $this->fake->respond('ffmpeg', function (array $argv) {
            file_put_contents((string) end($argv), 'made');

            return new MediaRunResult(0);
        });
        $this->app->instance(MediaRunner::class, $this->fake);
        $this->tr = new class extends CaptionTranslator
        {
            /** @var list<array{lines: list<string>, to: string}> */
            public array $calls = [];

            public function translate(array $lines, ?string $from, string $to, array $terms, array $llm): ?array
            {
                $this->calls[] = ['lines' => $lines, 'to' => $to];

                return array_map(fn ($l) => '['.$to.'] '.$l, $lines);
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
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ctl-'.Str::lower(Str::random(10));
        mkdir($dir);
        $this->folders[] = $dir;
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

    /**
     * A project of the person with a two minute master and an English caption file in it.
     * Returns [project id, master item id, caption item id].
     */
    private function project(User $u, string $root, string $name): array
    {
        $pid = (string) app(ContentProjects::class)->create($u, $name)['id'];
        $dir = $root.DIRECTORY_SEPARATOR.Str::slug($name);
        @mkdir($dir);
        file_put_contents($dir.DIRECTORY_SEPARATOR.'talk master.mp4', str_repeat("\x00", 64));
        file_put_contents($dir.DIRECTORY_SEPARATOR.'talk.srt', self::SRT);
        $mid = (string) Str::uuid();
        DB::table('media_project_items')->insert(['id' => $mid, 'project_id' => $pid, 'kind' => 'master', 'name' => 'talk master.mp4', 'path' => Str::slug($name).'/talk master.mp4',
            'bytes' => 64, 'facts' => json_encode(['seconds' => 120.0]), 'added_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]);
        $cid = (string) Str::uuid();
        DB::table('media_project_items')->insert(['id' => $cid, 'project_id' => $pid, 'kind' => 'captions', 'name' => 'talk.srt', 'path' => Str::slug($name).'/talk.srt',
            'lang' => 'en', 'bytes' => strlen(self::SRT), 'added_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]);

        return [$pid, $mid, $cid];
    }

    /** The person types words in the drawer. No model is connected, so the phrase router reads them. */
    private function says(User $u, string $words, array $chat = []): array
    {
        return app(AssistantService::class)->reply((string) $u->id, $words, [], $chat);
    }

    /** One tool call as a model makes it: the permission check, the check of the values, then the card. */
    private function ask(User $u, string $tool, array $args): array
    {
        $m = new \ReflectionMethod(AssistantService::class, 'runTool');

        return $m->invoke(app(AssistantService::class), (string) $u->id, $tool, $args, 'model');
    }

    /** The person approves a card on their own screen. Returns what the tool answered. */
    private function approve(User $u, string $approvalId): ?string
    {
        $this->assertTrue(app(Approvals::class)->decide((string) $u->id, $approvalId, true, 'screen'));

        return app(AssistantService::class)->runApproved((string) $u->id, $approvalId);
    }

    private function cards(User $u): int
    {
        return DB::table('assistant_approvals')->where('user_id', $u->id)->count();
    }

    // ── The catalog ──────────────────────────────────────────────────────────────────────────

    public function test_the_tools_are_built_and_the_ones_that_start_work_ask_first(): void
    {
        foreach (ContentTools::TOOLS as $id) {
            $tool = ToolCatalog::find($id);
            $this->assertNotNull($tool, $id);
            $this->assertSame('built', $tool['status'], $id);
            $this->assertSame('content', $tool['toolkit'], $id);
            $this->assertSame($id !== ContentTools::STATUS, $tool['needs_approval'], "$id asks first unless it only reads.");
        }
        $this->assertSame('R', ToolCatalog::find(ContentTools::STATUS)['class']);
    }

    // ── A cut ────────────────────────────────────────────────────────────────────────────────

    public function test_a_vertical_clip_of_the_first_minute_waits_for_the_card_and_then_queues_one_job(): void
    {
        $ann = $this->person('ann@example.test');
        $root = $this->mediaFolder($ann);
        [$pid, $mid] = $this->project($ann, $root, 'Spring talk');
        app(MediaWorkerSwitch::class)->set(true, null);

        $said = $this->says($ann, 'Make a vertical clip of the first minute');
        $this->assertSame('ctl_cut', $said['tool']);
        $this->assertSame('approval-pending', $said['denied'], (string) $said['text']);
        $detail = (string) $said['approval']['detail'];
        foreach (['project: Spring talk', 'master: talk master.mp4', 'shape: vertical', 'start: 0:00', 'end: 1:00'] as $line) {
            $this->assertStringContainsString($line, $detail);
        }
        $this->assertSame(0, DB::table('media_jobs')->count(), 'Nothing is queued before the yes.');

        // A rejected card queues nothing.
        app(Approvals::class)->decide((string) $ann->id, (string) $said['approval']['id'], false, 'screen');
        $this->assertNull(app(AssistantService::class)->runApproved((string) $ann->id, (string) $said['approval']['id']));
        $this->assertSame(0, DB::table('media_jobs')->count());

        // The same words again, and the yes: one job with the range and the shape.
        $again = $this->says($ann, 'Make a vertical clip of the first minute');
        $ran = $this->approve($ann, (string) $again['approval']['id']);
        $this->assertStringContainsString('A vertical clip of Spring talk, from 0:00 to 1:00, is in the queue', (string) $ran);
        $this->assertSame(1, DB::table('media_jobs')->count());
        $job = DB::table('media_jobs')->first();
        $this->assertSame('cut_vertical', $job->kind);
        $this->assertSame($pid, (string) $job->project_id);
        $this->assertSame((string) $ann->id, (string) $job->created_by);
        $input = json_decode((string) $job->input, true);
        $this->assertSame($mid, $input['item_id']);
        $this->assertEquals(0, $input['start']);
        $this->assertEquals(60, $input['end']);
        $this->assertSame('vertical', $input['shape']);
        // An approved card runs once.
        $this->assertNull(app(AssistantService::class)->runApproved((string) $ann->id, (string) $again['approval']['id']));
        $this->assertSame(1, DB::table('media_jobs')->count());
    }

    public function test_this_means_the_project_page_in_front(): void
    {
        $ann = $this->person('ann@example.test');
        $root = $this->mediaFolder($ann);
        $this->project($ann, $root, 'Spring talk');
        [$pid] = $this->project($ann, $root, 'Harbour walk');
        app(MediaWorkerSwitch::class)->set(true, null);

        // With two projects and no page in front, the assistant asks which one.
        $which = $this->says($ann, 'Make a square clip from 0:10 to 0:40');
        $this->assertNull($which['denied']);
        $this->assertStringContainsString('Which project?', (string) $which['text']);
        $this->assertSame(0, $this->cards($ann));

        $said = $this->says($ann, 'Make a square clip of this from 0:10 to 0:40', ['screen' => ['path' => "/workspace/content/$pid/cuts", 'title' => 'Harbour walk']]);
        $this->assertSame('approval-pending', $said['denied'], (string) $said['text']);
        foreach (['project: Harbour walk', 'shape: square', 'start: 0:10', 'end: 0:40'] as $line) {
            $this->assertStringContainsString($line, (string) $said['approval']['detail']);
        }
    }

    public function test_two_projects_with_one_name_are_told_apart_and_a_name_names_no_shape(): void
    {
        $ann = $this->person('ann@example.test');
        $root = $this->mediaFolder($ann);
        $this->project($ann, $root, 'Spring talk');
        [$pid, $mid] = $this->project($ann, $root, 'Spring talk');
        app(MediaWorkerSwitch::class)->set(true, null);

        // The page in front names the second of two projects called Spring talk. The yes queues work on that one.
        $said = $this->says($ann, 'Make a vertical clip of this, the first minute', ['screen' => ['path' => "/workspace/content/$pid"]]);
        $this->assertSame('approval-pending', $said['denied'], (string) $said['text']);
        $ran = $this->approve($ann, (string) $said['approval']['id']);
        $this->assertStringContainsString('is in the queue', (string) $ran);
        $job = DB::table('media_jobs')->first();
        $this->assertSame($pid, (string) $job->project_id);
        $this->assertSame($mid, json_decode((string) $job->input, true)['item_id']);

        // The words of a project name are not read as the shape or the crop.
        $short = app(ContentTools::class)->prepared((string) $ann->id, ContentTools::CUT, ['text' => 'Make a vertical clip of the first minute of "My short film on the left"']);
        $this->assertSame('vertical', $short['shape']);
        $this->assertArrayNotHasKey('crop', $short);
    }

    // ── A translation ────────────────────────────────────────────────────────────────────────

    public function test_translate_the_captions_to_spanish_waits_for_the_card_and_then_queues_one_job(): void
    {
        $ann = $this->person('ann@example.test');
        $root = $this->mediaFolder($ann);
        [$pid, , $cid] = $this->project($ann, $root, 'Spring talk');
        app(MediaWorkerSwitch::class)->set(true, null);

        // With no model connection the tool says so, and nothing is filed.
        $no = $this->says($ann, 'Translate the captions to Spanish');
        $this->assertSame('ctl_translate', $no['tool']);
        $this->assertNull($no['denied']);
        $this->assertSame(TranslationModel::NO_MODEL_PERSON, $no['text']);
        $this->assertSame(0, $this->cards($ann));

        // With a model connection the assistant's own model takes the words. It calls the tool with the
        // words, as the phrase router does, or with the values it read from them. Both give the same card.
        $this->model($ann);
        $byValues = $this->ask($ann, 'ctl_translate', ['language' => 'Spanish']);
        $said = $this->ask($ann, 'ctl_translate', ['text' => 'Translate the captions to Spanish']);
        $this->assertSame('ctl_translate', $said['tool']);
        $this->assertSame('approval-pending', $said['denied'], (string) $said['text']);
        $this->assertSame($byValues['approval']['id'], $said['approval']['id'], 'The same request is filed once.');
        foreach (['project: Spring talk', 'file: talk.srt', 'language: Spanish'] as $line) {
            $this->assertStringContainsString($line, (string) $said['approval']['detail']);
        }
        $this->assertSame(0, DB::table('media_jobs')->count());
        $this->assertSame([], $this->tr->calls, 'No text goes to the model before the yes.');

        $ran = $this->approve($ann, (string) $said['approval']['id']);
        $this->assertStringContainsString('The translation of talk.srt into Spanish is in the queue', (string) $ran);
        $this->assertSame(1, DB::table('media_jobs')->count());
        $job = DB::table('media_jobs')->first();
        $this->assertSame('translate_text', $job->kind);
        $input = json_decode((string) $job->input, true);
        $this->assertSame($cid, $input['item_id']);
        $this->assertSame('es', $input['to']);

        // The worker runs the job with the fake translator. The translation is an item of the project.
        $worker = app(MediaWorker::class);
        for ($i = 0; $i < 20 && DB::table('media_jobs')->where('id', $job->id)->value('state') === 'running'; $i++) {
            $worker->step((string) $job->id);
        }
        $this->assertSame('done', DB::table('media_jobs')->where('id', $job->id)->value('state'));
        $this->assertSame('es', $this->tr->calls[0]['to']);
        $this->assertSame(1, DB::table('media_project_items')->where('project_id', $pid)->where('kind', 'translated_captions')->where('lang', 'es')->count());
    }

    // ── Where is my video ────────────────────────────────────────────────────────────────────

    public function test_where_is_my_video_gives_the_stage_and_the_progress_and_starts_nothing(): void
    {
        $ann = $this->person('ann@example.test');
        $root = $this->mediaFolder($ann);
        [$pid] = $this->project($ann, $root, 'Spring talk');
        app(MediaWorkerSwitch::class)->set(true, null);

        $idle = $this->says($ann, 'Where is my video');
        $this->assertSame('ctl_status', $idle['tool']);
        $this->assertNull($idle['denied']);
        $this->assertStringContainsString('Spring talk is at the captions stage, and no work is running.', (string) $idle['text']);

        // A cut is queued and its first step is taken.
        $card = $this->says($ann, 'Make a vertical clip of the first minute');
        $this->approve($ann, (string) $card['approval']['id']);
        $jid = (string) DB::table('media_jobs')->value('id');
        $waiting = $this->says($ann, 'Where is my video');
        $this->assertStringContainsString('is running: step 0 of 4, 0 percent done, the time left is not known yet', (string) $waiting['text']);
        $this->assertSame('stepped', app(MediaWorker::class)->step($jid));

        $cards = $this->cards($ann);
        $said = $this->says($ann, 'Where is my video');
        $this->assertNull($said['denied']);
        $this->assertStringContainsString('Spring talk is at the captions stage, and the work "cut a vertical variant (9:16)" is running: step 1 of', (string) $said['text']);
        $this->assertStringContainsString('left', (string) $said['text']);
        // The status read starts nothing and files no card.
        $this->assertSame(1, DB::table('media_jobs')->count());
        $this->assertSame($cards, $this->cards($ann));
        $this->assertSame(1, (int) DB::table('media_jobs')->where('id', $jid)->value('steps_done'));

        // When the worker is switched off, the answer says the work does not move.
        app(MediaWorkerSwitch::class)->set(false, null);
        $off = $this->says($ann, 'Where is my video');
        $this->assertStringContainsString('The media worker is switched off on this node', (string) $off['text']);
        $this->assertSame($pid, (string) DB::table('media_jobs')->value('project_id'));
    }

    // ── What is refused ──────────────────────────────────────────────────────────────────────

    public function test_a_project_of_another_person_is_not_found(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $annRoot = $this->mediaFolder($ann);
        $boRoot = $this->mediaFolder($bo);
        $this->project($ann, $annRoot, 'Spring talk');
        [$boPid] = $this->project($bo, $boRoot, 'Harbour film');
        app(MediaWorkerSwitch::class)->set(true, null);
        $notFound = 'I do not find a project called "Harbour film" among the projects you see.';

        $said = $this->says($ann, 'Make a vertical clip of the first minute of "Harbour film"');
        $this->assertNull($said['denied']);
        $this->assertSame($notFound, $said['text']);
        $this->assertSame($notFound, $this->ask($ann, 'ctl_cut', ['project' => 'Harbour film', 'shape' => 'vertical', 'start' => '0', 'end' => '60'])['text']);
        $this->assertSame($notFound, $this->ask($ann, 'ctl_translate', ['project' => 'Harbour film', 'language' => 'es'])['text']);
        $this->assertSame($notFound, $this->ask($ann, 'ctl_status', ['project' => 'Harbour film'])['text']);
        // The page of the other project, in front of Ann, does not open it either.
        $front = $this->says($ann, 'Make a vertical clip of this', ['screen' => ['path' => "/workspace/content/$boPid", 'title' => 'Harbour film']]);
        $this->assertSame(ContentTools::NO_THIS, $front['text']);
        // Ann's status names only her own project.
        $mine = $this->says($ann, 'Where is my video');
        $this->assertStringContainsString('Spring talk', (string) $mine['text']);
        $this->assertStringNotContainsString('Harbour film', (string) $mine['text']);

        $this->assertSame(0, $this->cards($ann));
        $this->assertSame(0, DB::table('media_jobs')->count());
    }

    public function test_the_refusals_are_plain_sentences(): void
    {
        $ann = $this->person('ann@example.test');
        $root = $this->mediaFolder($ann);
        [$pid] = $this->project($ann, $root, 'Spring talk');
        DB::table('media_project_items')->insert(['id' => (string) Str::uuid(), 'project_id' => $pid, 'kind' => 'recording', 'name' => 'talk raw.mp4', 'path' => 'spring-talk/talk master.mp4',
            'bytes' => 64, 'added_by' => $ann->id, 'created_at' => now(), 'updated_at' => now()]);

        // The worker is off: no card is filed.
        $off = $this->says($ann, 'Make a vertical clip of the first minute');
        $this->assertSame(ContentTools::WORKER_OFF, $off['text']);
        $this->assertSame(ContentTools::WORKER_OFF, $this->says($ann, 'Translate the captions to Spanish')['text']);
        $this->assertSame(ContentTools::WORKER_OFF, $this->says($ann, 'Prepare the recording')['text']);

        // A range outside the master, and a short over a minute.
        app(MediaWorkerSwitch::class)->set(true, null);
        $this->assertSame('That range is outside the master. The master is 2:00 long.',
            $this->ask($ann, 'ctl_cut', ['shape' => 'clip', 'start' => '1:00', 'end' => '3:00'])['text']);
        $this->assertSame('A short is at most 60 seconds long. Choose a range of 60 seconds or less.',
            $this->ask($ann, 'ctl_cut', ['shape' => 'short', 'start' => '0', 'end' => '90'])['text']);

        // A program is missing.
        $this->fake->missing('ffmpeg');
        $this->assertSame('This node does not have the program ffmpeg. The node operator adds it first.', $this->says($ann, 'Make a vertical clip of the first minute')['text']);
        $this->fake->missing(SpeechToText::program());
        $this->assertStringContainsString('This node does not have the program', (string) $this->says($ann, 'Prepare the recording')['text']);

        $this->assertSame(0, $this->cards($ann));
        $this->assertSame(0, DB::table('media_jobs')->count());
    }

    // ── A shared display ─────────────────────────────────────────────────────────────────────

    public function test_on_a_shared_display_with_nobody_signed_in_the_tools_are_not_offered(): void
    {
        $ann = $this->person('ann@example.test');
        $root = $this->mediaFolder($ann);
        $this->project($ann, $root, 'Spring talk');
        app(MediaWorkerSwitch::class)->set(true, null);
        $household = (string) Str::uuid();

        $offered = array_column(app(ToolCatalog::class)->forTurn(null, $household), 'id');
        $this->assertSame([], array_values(array_intersect(ContentTools::TOOLS, $offered)));

        foreach (['Where is my video', 'Make a vertical clip of the first minute', 'Translate the captions to Spanish'] as $words) {
            $said = $this->says($ann, $words, ['guest_household' => $household]);
            $this->assertNotNull($said['denied'], $words);
            $this->assertStringNotContainsString('Spring talk', (string) $said['text'], $words);
        }
        $this->assertSame(0, $this->cards($ann));
        $this->assertSame(0, DB::table('media_jobs')->count());
    }
}
