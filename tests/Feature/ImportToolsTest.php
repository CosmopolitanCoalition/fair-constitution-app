<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Media\Worker\FakeMediaRunner;
use App\Services\Media\Worker\MediaRunner;
use App\Services\Media\Worker\MediaWorkerSwitch;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane import-tools (W-0665): the import commands that run on the box and read local paths only.
 *
 * Every source here is a small made-up fixture written to a temporary folder by the test. Each
 * importer writes the expected rows for the named person and none for another. A second run writes
 * nothing new. A dry run writes nothing. A link that points out of the folder is not followed. A
 * web address or a network share as the source is refused. No HTTP client is used during a run,
 * and the web stream wrappers are taken away while a run goes, so any network read would fail.
 * A stopped run goes on from where it stopped.
 *
 * Runs on the sqlite fixture connection with hand-made users. No real program runs.
 */
class ImportToolsTest extends TestCase
{
    /** The folders made for one test, removed after it. */
    private array $folders = [];

    /** The web stream wrappers taken away during a run. */
    private const WRAPPERS = ['http', 'https', 'ftp', 'ftps'];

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
            $t->boolean('is_operator')->default(false);
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool',
            '2026_12_15_160000_create_routines', '2026_12_16_110000_create_assistant_refusals_table', '2026_12_16_120000_create_assistant_tool_switches',
            '2026_12_18_100000_create_item_audiences', '2026_12_22_100000_one_conversation_turns', '2026_12_22_120000_create_person_change_feed',
            '2026_12_23_150000_routine_steps_call_tools', '2026_12_24_110000_create_labels', '2026_12_29_100000_create_media_worker_and_content_projects',
            '2027_01_03_100000_routine_flows', '2027_01_03_110000_create_routine_sources', '2027_01_06_170000_create_import_runs_and_items'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
        Queue::fake();
        // Every HTTP client call is recorded, so the test can prove that none was made.
        Http::fake();
        $this->app->instance(MediaRunner::class, new FakeMediaRunner);
        config([
            'import_tools.state_path' => $this->folder('state'),
            'import_tools.keep_free_percent' => 0,
            'import_tools.keep_free_min_mb' => 0,
        ]);
    }

    protected function tearDown(): void
    {
        $this->giveWrappersBack();
        foreach (array_reverse($this->folders) as $dir) {
            $this->wipe($dir);
        }
        parent::tearDown();
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────────────

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'),
            'is_operator' => $operator, 'timezone' => 'UTC', 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A new empty temporary folder, removed after the test. Returns its real path. */
    private function folder(string $tag): string
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'imp-'.$tag.'-'.Str::lower(Str::random(10));
        mkdir($dir, 0777, true);
        $this->folders[] = $dir;

        return (string) realpath($dir);
    }

    /** Writes one fixture file under a folder, making the folders on the way. */
    private function putFile(string $dir, string $rel, string $content): string
    {
        $path = $dir.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $rel);
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $content);

        return $path;
    }

    /** Connects a media folder for the person. Returns its real path. */
    private function mediaFolder(User $u): string
    {
        $dir = $this->folder('media');
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => 'media', 'config' => json_encode(['root_path' => $dir]),
            'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);

        return $dir;
    }

    private function wipe(string $dir): void
    {
        if (is_link($dir)) {
            @unlink($dir);

            return;
        }
        foreach (@scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir.DIRECTORY_SEPARATOR.$name;
            is_dir($path) && ! is_link($path) ? $this->wipe($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    private function takeWrappersAway(): void
    {
        foreach (self::WRAPPERS as $w) {
            if (in_array($w, stream_get_wrappers(), true)) {
                stream_wrapper_unregister($w);
            }
        }
    }

    private function giveWrappersBack(): void
    {
        foreach (self::WRAPPERS as $w) {
            if (! in_array($w, stream_get_wrappers(), true)) {
                @stream_wrapper_restore($w);
            }
        }
    }

    /**
     * Runs one import command with no web stream wrapper. Returns the exit code and the output.
     *
     * @return array{0: int, 1: string}
     */
    private function importLine(string $command, array $args): array
    {
        $this->takeWrappersAway();
        try {
            $code = Artisan::call($command, $args);
        } finally {
            $this->giveWrappersBack();
        }

        return [$code, Artisan::output()];
    }

    private function noNetwork(): void
    {
        Http::assertNothingSent();
    }

    // ── Notes ────────────────────────────────────────────────────────────────────────────────

    public function test_notes_come_in_with_labels_tags_front_matter_and_attachments_for_the_named_person_only(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $media = $this->mediaFolder($ann);
        $outside = $this->folder('outside');
        $this->putFile($outside, 'secret.txt', 'outside the folder');
        $src = $this->folder('notes');
        $this->putFile($src, 'Top.md', "---\ntitle: \"Shopping ideas\"\ntags: [home, ideas]\npinned: true\n---\nBuy a lamp.\n\n![pic](img/pic.png)\n[out](../".basename($outside)."/secret.txt)\n[web](https://example.test/x)\n");
        $this->putFile($src, 'Work/Plan.md', "# The plan\n\nStep one.\n");
        $this->putFile($src, 'img/pic.png', 'PNGDATA');
        $this->putFile($src, 'tool.bin', 'not a note');

        [$code, $out] = $this->importLine('import:notes', ['email' => 'ann@example.test', 'source' => $src]);
        $this->assertSame(0, $code, $out);

        $notes = DB::table('personal_notes')->where('user_id', $ann->id)->orderBy('title')->get();
        $this->assertEqualsCanonicalizing(['Shopping ideas', 'The plan'], $notes->pluck('title')->all());
        $this->assertSame(0, DB::table('personal_notes')->where('user_id', $bo->id)->count(), 'Nothing is written for another person.');
        $top = $notes->firstWhere('title', 'Shopping ideas');
        $this->assertTrue((bool) $top->pinned);
        $this->assertStringContainsString('Imported/notes/img/pic.png', $top->body);
        $this->assertStringNotContainsString('Imported/notes/'.basename($outside), $top->body);
        // The attachment is copied. The file outside the folder is never read or copied.
        $this->assertSame('PNGDATA', file_get_contents($media.'/Imported/notes/img/pic.png'));
        $this->assertFileExists($src.'/img/pic.png', 'The source is never moved.');
        $this->assertFileDoesNotExist($media.'/Imported/notes/secret.txt');
        // The folder became a label, the front matter tags became tags.
        $plan = $notes->firstWhere('title', 'The plan');
        $labels = DB::table('labels')->where('owner_id', $ann->id)->pluck('kind', 'name')->all();
        $this->assertSame(['Work' => 'label', 'home' => 'tag', 'ideas' => 'tag'], collect($labels)->sortKeys()->all());
        $workLabel = DB::table('labels')->where('owner_id', $ann->id)->where('name', 'Work')->value('id');
        $this->assertTrue(DB::table('label_items')->where('label_id', $workLabel)->where('item_id', $plan->id)->exists());
        // The store wrote its change-feed rows.
        $this->assertSame(2, DB::table('person_change_feed')->where('user_id', $ann->id)->where('kind', 'note')->where('act', 'added')->count());
        $this->assertSame(2, DB::table('import_items')->where('user_id', $ann->id)->where('kind', 'notes')->count());

        // A second run writes nothing new.
        [$code] = $this->importLine('import:notes', ['email' => 'ann@example.test', 'source' => $src]);
        $this->assertSame(0, $code);
        $this->assertSame(2, DB::table('personal_notes')->where('user_id', $ann->id)->count());
        $last = DB::table('import_runs')->orderByDesc('created_at')->orderByDesc('skipped')->first();
        $this->assertSame([0, 2, 'done'], [(int) $last->written, (int) $last->skipped, $last->state]);
        $this->noNetwork();
    }

    public function test_a_link_that_points_out_of_the_folder_is_not_followed(): void
    {
        $ann = $this->person('ann@example.test');
        $outside = $this->folder('outside');
        $this->putFile($outside, 'Elsewhere.md', 'A note outside the folder.');
        $src = $this->folder('notes');
        $this->putFile($src, 'Inside.md', 'A note inside the folder.');
        if (! @symlink($outside, $src.DIRECTORY_SEPARATOR.'linked-folder') || ! @symlink($outside.DIRECTORY_SEPARATOR.'Elsewhere.md', $src.DIRECTORY_SEPARATOR.'linked.md')) {
            $this->markTestSkipped('This box cannot make links.');
        }

        [$code, $out] = $this->importLine('import:notes', ['email' => 'ann@example.test', 'source' => $src]);
        $this->assertSame(0, $code, $out);
        $this->assertSame(['A note inside the folder.'], DB::table('personal_notes')->where('user_id', $ann->id)->pluck('body')->all());
        $this->noNetwork();
    }

    public function test_a_web_address_or_a_network_share_as_the_source_is_refused(): void
    {
        $this->person('ann@example.test');
        foreach (['https://example.test/notes', 'http://127.0.0.1/x', 'ftp://example.test/x', 'phar://x.phar/y', '//server/share/notes', '\\\\server\\share'] as $bad) {
            [$code, $out] = $this->importLine('import:notes', ['email' => 'ann@example.test', 'source' => $bad]);
            $this->assertSame(1, $code, $bad);
            $this->assertMatchesRegularExpression('/address|network share|No folder/', $out, $bad);
        }
        [$code] = $this->importLine('import:media', ['email' => 'ann@example.test', 'source' => 'https://example.test/photos']);
        $this->assertSame(1, $code);
        $this->assertSame(0, DB::table('personal_notes')->count());
        $this->assertSame(0, DB::table('import_runs')->count());
        $this->noNetwork();
    }

    public function test_a_dry_run_writes_nothing(): void
    {
        $ann = $this->person('ann@example.test');
        $src = $this->folder('contacts');
        $this->putFile($src, 'people.vcf', "BEGIN:VCARD\nVERSION:3.0\nUID:c-1\nFN:Cara Example\nEMAIL:cara@example.test\nEND:VCARD\n");
        $this->putFile($src, 'Note.md', 'Not read by the contacts import.');

        [$code, $out] = $this->importLine('import:contacts', ['email' => 'ann@example.test', 'source' => $src, '--dry-run' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('1 items would be written', $out);
        foreach (['crm_contacts', 'import_items', 'import_runs', 'person_change_feed'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }
        $this->assertSame([], array_values(array_diff(scandir(config('import_tools.state_path')) ?: [], ['.', '..'])), 'No state file is written.');

        // A dry run of a media copy writes nothing either.
        $media = $this->mediaFolder($ann);
        [$code, $out] = $this->importLine('import:media', ['email' => 'ann@example.test', 'source' => $src, '--dry-run' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('would be copied', $out);
        $this->assertSame(0, DB::table('media_jobs')->count());
        $this->assertDirectoryDoesNotExist($media.'/Imported');
        $this->noNetwork();
    }

    // ── Contacts, calendar, tasks ────────────────────────────────────────────────────────────

    public function test_contacts_come_in_from_vcard_files_once(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $src = $this->folder('contacts');
        $this->putFile($src, 'all.vcf', implode('', [
            "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:card-1\r\nFN:Cara Example\r\nORG:Example Works\r\nEMAIL;TYPE=work:cara@example.test\r\nTEL:+1 555 0100\r\nCATEGORIES:friends,work\r\nEND:VCARD\r\n",
            // A card with no UID gets one.
            "BEGIN:VCARD\r\nVERSION:4.0\r\nN:Example;Dan;;;\r\nEND:VCARD\r\n",
            // A vCard 2.1 card is refused with a reason.
            "BEGIN:VCARD\r\nVERSION:2.1\r\nFN:Old Card\r\nEND:VCARD\r\n",
        ]));

        [$code, $out] = $this->importLine('import:contacts', ['email' => 'ann@example.test', 'source' => $src.DIRECTORY_SEPARATOR.'all.vcf']);
        $this->assertSame(0, $code, $out);
        $rows = DB::table('crm_contacts')->where('user_id', $ann->id)->orderBy('name')->get();
        $this->assertSame(['Cara Example', 'Dan Example'], $rows->pluck('name')->all());
        $this->assertSame('cara@example.test', $rows[0]->email);
        $this->assertSame(['friends', 'work'], json_decode((string) $rows[0]->tags, true));
        $this->assertSame(0, DB::table('crm_contacts')->where('user_id', $bo->id)->count());
        $this->assertStringContainsString('vCard 3.0 and 4.0', $out);

        $this->importLine('import:contacts', ['email' => 'ann@example.test', 'source' => $src.DIRECTORY_SEPARATOR.'all.vcf']);
        $this->assertSame(2, DB::table('crm_contacts')->where('user_id', $ann->id)->count(), 'A second run writes nothing new.');
        $this->noNetwork();
    }

    public function test_calendar_events_come_in_from_icalendar_files_once(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $src = $this->folder('calendar');
        $this->putFile($src, 'cal.ics', implode("\r\n", [
            'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Example//Fixture//EN',
            'BEGIN:VTIMEZONE', 'TZID:Europe/Berlin', 'BEGIN:STANDARD', 'DTSTART:19701025T030000', 'TZOFFSETFROM:+0200', 'TZOFFSETTO:+0100', 'END:STANDARD', 'END:VTIMEZONE',
            'BEGIN:VEVENT', 'UID:ev-1', 'DTSTAMP:20270101T000000Z', 'DTSTART;TZID=Europe/Berlin:20270115T100000', 'DTEND;TZID=Europe/Berlin:20270115T110000',
            'SUMMARY:Dentist', 'LOCATION:Main street', 'END:VEVENT',
            'BEGIN:VEVENT', 'DTSTAMP:20270101T000000Z', 'DTSTART;VALUE=DATE:20270120', 'SUMMARY:Holiday', 'END:VEVENT',
            'BEGIN:VTODO', 'UID:todo-1', 'SUMMARY:A task, left for import:tasks', 'END:VTODO',
            'END:VCALENDAR', '',
        ]));

        [$code, $out] = $this->importLine('import:calendar', ['email' => 'ann@example.test', 'source' => $src]);
        $this->assertSame(0, $code, $out);
        $events = DB::table('personal_events')->where('user_id', $ann->id)->orderBy('starts_at')->get();
        $this->assertSame(['Dentist', 'Holiday'], $events->pluck('title')->all());
        $this->assertStringStartsWith('2027-01-15 09:00:00', (string) $events[0]->starts_at, 'The Berlin time is kept as UTC.');
        $this->assertSame('Main street', $events[0]->location);
        $this->assertTrue((bool) $events[1]->all_day);
        $this->assertSame(0, DB::table('personal_events')->where('user_id', $bo->id)->count());

        $this->importLine('import:calendar', ['email' => 'ann@example.test', 'source' => $src]);
        $this->assertSame(2, DB::table('personal_events')->where('user_id', $ann->id)->count(), 'A second run writes nothing new.');
        $this->noNetwork();
    }

    public function test_tasks_come_in_from_a_simple_list_and_from_icalendar_tasks_once(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $src = $this->folder('tasks');
        $this->putFile($src, 'Groceries.txt', "# Things to buy\n- [ ] Buy bread due:2027-02-01 !2\n- [x] Buy milk\n  The oat one.\n* Buy apples\n\n");
        $this->putFile($src, 'more.ics', "BEGIN:VCALENDAR\nVERSION:2.0\nBEGIN:VTODO\nUID:t-1\nSUMMARY:File the papers\nSTATUS:COMPLETED\nPRIORITY:1\nDUE;VALUE=DATE:20270301\nEND:VTODO\nEND:VCALENDAR\n");

        [$code, $out] = $this->importLine('import:tasks', ['email' => 'ann@example.test', 'source' => $src]);
        $this->assertSame(0, $code, $out);
        $tasks = DB::table('personal_tasks')->where('user_id', $ann->id)->get()->keyBy('title');
        $this->assertEqualsCanonicalizing(['Buy bread', 'Buy milk', 'Buy apples', 'File the papers'], $tasks->keys()->all());
        $this->assertSame([2, 'open'], [(int) $tasks['Buy bread']->priority, $tasks['Buy bread']->status]);
        $this->assertStringStartsWith('2027-02-01', (string) $tasks['Buy bread']->due_at);
        $this->assertSame(['done', 'The oat one.'], [$tasks['Buy milk']->status, $tasks['Buy milk']->notes]);
        $this->assertSame(['done', 1], [$tasks['File the papers']->status, (int) $tasks['File the papers']->priority]);
        // The list file became a list of the person.
        $list = DB::table('task_projects')->where('user_id', $ann->id)->where('name', 'Groceries')->value('id');
        $this->assertNotNull($list);
        $this->assertSame((string) $list, (string) $tasks['Buy apples']->project_id);
        $this->assertSame(0, DB::table('personal_tasks')->where('user_id', $bo->id)->count());

        $this->importLine('import:tasks', ['email' => 'ann@example.test', 'source' => $src]);
        $this->assertSame(4, DB::table('personal_tasks')->where('user_id', $ann->id)->count(), 'A second run writes nothing new.');
        $this->assertSame(1, DB::table('task_projects')->where('user_id', $ann->id)->count());
        $this->noNetwork();
    }

    // ── Chat history and routines ────────────────────────────────────────────────────────────

    public function test_chat_history_comes_in_as_imported_conversations_once(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $src = $this->folder('chat');
        $this->putFile($src, 'history.jsonl', implode("\n", [
            json_encode(['conversation' => 'Trip', 'role' => 'user', 'text' => 'Where should we stay?', 'at' => '2025-03-01T10:00:00Z']),
            json_encode(['conversation' => 'Trip', 'role' => 'assistant', 'text' => 'Near the old town.', 'at' => '2025-03-01T10:00:05Z']),
            json_encode(['conversation' => 'Garden', 'role' => 'human', 'text' => 'When do I plant beans?']),
            'this line is not json',
            '',
        ]));

        [$code, $out] = $this->importLine('import:chat', ['email' => 'ann@example.test', 'source' => $src]);
        $this->assertSame(0, $code, $out);
        $titles = DB::table('assistant_conversations')->where('user_id', $ann->id)->orderBy('title')->pluck('title')->all();
        $this->assertSame(['Imported: Garden', 'Imported: Trip'], $titles);
        $messages = DB::table('assistant_messages')->where('user_id', $ann->id)->orderBy('created_at')->get();
        $this->assertCount(3, $messages);
        $this->assertSame(['imported'], $messages->pluck('channel')->unique()->values()->all());
        $this->assertSame(['user', 'assistant'], $messages->take(2)->pluck('role')->all());
        $this->assertStringStartsWith('2025-03-01 10:00:00', (string) $messages[0]->created_at);
        $this->assertStringContainsString('not JSON', $out);
        $this->assertSame(0, DB::table('assistant_conversations')->where('user_id', $bo->id)->count());

        $this->importLine('import:chat', ['email' => 'ann@example.test', 'source' => $src]);
        $this->assertSame(3, DB::table('assistant_messages')->where('user_id', $ann->id)->count(), 'A second run writes nothing new.');
        $this->assertSame(2, DB::table('assistant_conversations')->where('user_id', $ann->id)->count());
        $this->noNetwork();
    }

    public function test_routine_files_come_in_through_the_routine_pack_importer_once(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $src = $this->folder('routines');
        $this->putFile($src, 'morning.json', (string) json_encode(['format' => 'cga-feature-package', 'version' => 1, 'features' => [], 'flows' => [[
            'key' => 'morning-hello', 'name' => 'Morning hello', 'group' => 'tools',
            'trigger' => ['kind' => 'time', 'at' => '07:00', 'days' => [1, 2, 3]],
            'steps' => [['key' => 'hello', 'kind' => 'say', 'text' => 'Good morning.']],
        ]]]));
        $this->putFile($src, 'other.json', '{"not": "a package"}');

        [$code, $out] = $this->importLine('import:routines', ['email' => 'ann@example.test', 'source' => $src]);
        $this->assertSame(0, $code, $out);
        $rows = DB::table('routines')->where('user_id', $ann->id)->whereNull('deleted_at')->get();
        $this->assertCount(1, $rows);
        $this->assertFalse((bool) $rows[0]->enabled, 'An imported routine starts switched off.');
        $this->assertSame(0, DB::table('routines')->where('user_id', $bo->id)->count());
        $this->assertSame(1, (int) DB::table('import_runs')->value('refused'), 'The file that is not a package is refused.');

        $this->importLine('import:routines', ['email' => 'ann@example.test', 'source' => $src]);
        $this->assertSame(1, DB::table('routines')->where('user_id', $ann->id)->whereNull('deleted_at')->count(), 'A second run writes nothing new.');
        $this->noNetwork();
    }

    // ── Media by the job engine ──────────────────────────────────────────────────────────────

    public function test_media_is_copied_by_the_job_engine_and_the_source_is_left_alone(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $media = $this->mediaFolder($ann);
        $this->mediaFolder($bo);
        app(MediaWorkerSwitch::class)->set(true, null);
        $src = $this->folder('photos');
        $this->putFile($src, 'beach.jpg', 'JPEGDATA');
        $this->putFile($src, 'docs/letter.pdf', 'PDFDATA');
        $this->putFile($src, '.hidden', 'never copied');
        $outside = $this->folder('outside');
        $this->putFile($outside, 'far.jpg', 'FAR');
        @symlink($outside, $src.DIRECTORY_SEPARATOR.'linked');

        [$code, $out] = $this->importLine('import:media', ['email' => 'ann@example.test', 'source' => $src]);
        $this->assertSame(0, $code, $out);
        $dest = $media.'/Imported/'.basename($src);
        $this->assertSame('JPEGDATA', file_get_contents($dest.'/beach.jpg'));
        $this->assertSame('PDFDATA', file_get_contents($dest.'/docs/letter.pdf'));
        $this->assertFileDoesNotExist($dest.'/.hidden');
        $this->assertDirectoryDoesNotExist($dest.'/linked');
        // The source is never moved or removed.
        $this->assertSame('JPEGDATA', file_get_contents($src.'/beach.jpg'));
        $this->assertSame('import_copy', DB::table('media_jobs')->value('kind'));
        $this->assertSame('done', DB::table('media_jobs')->value('state'));
        $this->assertSame(2, DB::table('import_items')->where('user_id', $ann->id)->where('kind', 'media')->count());
        $this->assertSame(0, DB::table('import_items')->where('user_id', $bo->id)->count());
        $run = DB::table('import_runs')->first();
        $this->assertSame(['done', 2], [$run->state, (int) $run->written]);

        // A second run copies nothing new.
        @unlink($dest.'/beach.jpg');
        [$code, $out] = $this->importLine('import:media', ['email' => 'ann@example.test', 'source' => $src]);
        $this->assertSame(0, $code, $out);
        $this->assertFileDoesNotExist($dest.'/beach.jpg', 'A file brought in before is not copied again.');
        $this->assertSame(2, DB::table('import_items')->where('user_id', $ann->id)->count());
        $this->noNetwork();
    }

    public function test_media_needs_the_persons_media_folder(): void
    {
        $this->person('ann@example.test');
        $src = $this->folder('photos');
        $this->putFile($src, 'beach.jpg', 'JPEGDATA');
        [$code, $out] = $this->importLine('import:media', ['email' => 'ann@example.test', 'source' => $src]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('no media folder', $out);
        $this->assertSame(0, DB::table('media_jobs')->count());
    }

    // ── A stopped run, and the page ──────────────────────────────────────────────────────────

    public function test_a_stopped_run_goes_on_from_where_it_stopped(): void
    {
        $ann = $this->person('ann@example.test');
        config(['import_tools.chunk' => 1]);
        $src = $this->folder('notes');
        foreach (['a', 'b', 'c', 'd', 'e'] as $n) {
            $this->putFile($src, "$n.md", "Note $n.");
        }

        [$code, $out] = $this->importLine('import:notes', ['email' => 'ann@example.test', 'source' => $src, '--limit' => 2]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Stopped after 2 files', $out);
        $this->assertSame(2, DB::table('personal_notes')->where('user_id', $ann->id)->count());
        $run = DB::table('import_runs')->first();
        $this->assertSame('stopped', $run->state);
        $this->assertCount(1, glob(config('import_tools.state_path').DIRECTORY_SEPARATOR.'*.json') ?: []);

        [$code, $out] = $this->importLine('import:notes', ['email' => 'ann@example.test', 'source' => $src]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Going on with the run that was stopped, from file 3', $out);
        $this->assertSame(['Note a.', 'Note b.', 'Note c.', 'Note d.', 'Note e.'], DB::table('personal_notes')->where('user_id', $ann->id)->orderBy('body')->pluck('body')->all());
        $this->assertSame(1, DB::table('import_runs')->count(), 'The same run goes on.');
        $run = DB::table('import_runs')->first();
        $this->assertSame(['done', 5, 5], [$run->state, (int) $run->written, (int) $run->files_seen]);
        $this->assertSame([], glob(config('import_tools.state_path').DIRECTORY_SEPARATOR.'*.json') ?: [], 'A finished run removes its state file.');
        $this->noNetwork();
    }

    // ── Work row W-0665, the three faults of 2026-12-14 ──────────────────────────────────────

    public function test_a_file_of_another_content_with_the_same_name_is_never_written_over(): void
    {
        $ann = $this->person('ann@example.test');
        $media = $this->mediaFolder($ann);
        app(MediaWorkerSwitch::class)->set(true, null);
        // Two folders with the same name on the box, each with a file of the same name and other content.
        $one = $this->folder('one').DIRECTORY_SEPARATOR.'photos';
        $two = $this->folder('two').DIRECTORY_SEPARATOR.'photos';
        $this->putFile($one, 'beach.jpg', 'FIRST');
        $this->putFile($two, 'beach.jpg', 'SECOND');
        $this->putFile($two, 'README', 'no ending');

        $this->assertSame(0, $this->importLine('import:media', ['email' => 'ann@example.test', 'source' => $one])[0]);
        [$code, $out] = $this->importLine('import:media', ['email' => 'ann@example.test', 'source' => $two]);
        $this->assertSame(0, $code, $out);
        $dest = $media.'/Imported/photos';
        $this->assertSame('FIRST', file_get_contents($dest.'/beach.jpg'), 'The file brought in first is kept.');
        $this->assertSame('SECOND', file_get_contents($dest.'/beach (2).jpg'));
        $this->assertSame('Imported/photos/beach (2).jpg', DB::table('import_items')->where('item_ref', 'like', '%(2)%')->value('item_ref'));

        // The file changes in the source: the next run keeps both contents.
        $this->putFile($one, 'beach.jpg', 'FIRST, EDITED');
        $this->assertSame(0, $this->importLine('import:media', ['email' => 'ann@example.test', 'source' => $one])[0]);
        $this->assertSame('FIRST', file_get_contents($dest.'/beach.jpg'));
        $this->assertSame('SECOND', file_get_contents($dest.'/beach (2).jpg'));
        $this->assertSame('FIRST, EDITED', file_get_contents($dest.'/beach (3).jpg'));
        // A run that copies the same file again keeps the one copy.
        DB::table('import_items')->delete();
        $this->assertSame(0, $this->importLine('import:media', ['email' => 'ann@example.test', 'source' => $two, '--fresh' => true])[0]);
        $names = array_values(array_diff(scandir($dest), ['.', '..']));
        sort($names);
        $this->assertSame(['README', 'beach (2).jpg', 'beach (3).jpg', 'beach.jpg'], $names);
        $this->assertSame('SECOND', file_get_contents($dest.'/beach (2).jpg'));
        // A name with no ending gets its number at the end.
        $this->assertSame($dest.DIRECTORY_SEPARATOR.'README (2)', \App\Services\Import\FileCopy::freeTarget($one.DIRECTORY_SEPARATOR.'beach.jpg', $dest.DIRECTORY_SEPARATOR.'README'));
        $this->noNetwork();
    }

    public function test_a_stopped_run_reads_the_files_added_to_the_folder_since_the_stop(): void
    {
        $ann = $this->person('ann@example.test');
        config(['import_tools.chunk' => 1]);
        $src = $this->folder('notes');
        foreach (['a', 'b', 'c', 'd'] as $n) {
            $this->putFile($src, "$n.md", "Note $n.");
        }
        [, $out] = $this->importLine('import:notes', ['email' => 'ann@example.test', 'source' => $src, '--limit' => 2]);
        $this->assertStringContainsString('Stopped after 2 files', $out);
        // A file that sorts before the place of the stop is added.
        $this->putFile($src, 'aa.md', 'Note aa.');

        [$code, $out] = $this->importLine('import:notes', ['email' => 'ann@example.test', 'source' => $src]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('The folder changed since the run stopped', $out);
        $this->assertSame(['Note a.', 'Note aa.', 'Note b.', 'Note c.', 'Note d.'], DB::table('personal_notes')->where('user_id', $ann->id)->orderBy('body')->pluck('body')->all());
        $run = DB::table('import_runs')->sole();
        $this->assertSame(['done', 5], [$run->state, (int) $run->written]);

        // A file added after the place of the stop needs no second reading of the folder.
        $late = $this->folder('late');
        foreach (['a', 'b', 'c'] as $n) {
            $this->putFile($late, "$n.md", "Late $n.");
        }
        $this->importLine('import:notes', ['email' => 'ann@example.test', 'source' => $late, '--limit' => 1]);
        $this->putFile($late, 'z.md', 'Late z.');
        [, $out] = $this->importLine('import:notes', ['email' => 'ann@example.test', 'source' => $late]);
        $this->assertStringContainsString('Going on with the run that was stopped, from file 2 of 4', $out);
        $this->assertSame(4, DB::table('personal_notes')->where('body', 'like', 'Late %')->count());
        $this->noNetwork();
    }

    public function test_a_stopped_copy_of_media_copies_the_files_added_since_the_stop(): void
    {
        $ann = $this->person('ann@example.test');
        $media = $this->mediaFolder($ann);
        app(MediaWorkerSwitch::class)->set(true, null);
        config(['import_tools.media_files_per_step' => 1]);
        $src = $this->folder('films');
        foreach (['b', 'c', 'd'] as $n) {
            $this->putFile($src, "$n.bin", "DATA $n");
        }
        // Two steps: the list, then one file.
        [$code, $out] = $this->importLine('import:media', ['email' => 'ann@example.test', 'source' => $src, '--limit' => 2]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Stopped after 2 steps', $out);
        $this->putFile($src, 'a.bin', 'DATA a');

        [$code, $out] = $this->importLine('import:media', ['email' => 'ann@example.test', 'source' => $src]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('The folder changed since the copy stopped', $out);
        $dest = $media.'/Imported/'.basename($src);
        foreach (['a', 'b', 'c', 'd'] as $n) {
            $this->assertSame("DATA $n", file_get_contents($dest."/$n.bin"));
        }
        $this->assertSame(4, DB::table('import_items')->where('user_id', $ann->id)->where('kind', 'media')->count());
        $this->assertSame(['cancelled', 'done'], DB::table('media_jobs')->orderBy('state')->pluck('state')->all());
        $this->assertSame(['done', 'stopped'], DB::table('import_runs')->orderBy('state')->pluck('state')->all());
        $this->assertCount(4, array_diff(scandir($dest), ['.', '..']), 'No file is copied twice.');

        // With no change in the folder the same job goes on.
        $same = $this->folder('same');
        foreach (['a', 'b'] as $n) {
            $this->putFile($same, "$n.bin", "SAME $n");
        }
        $this->importLine('import:media', ['email' => 'ann@example.test', 'source' => $same, '--limit' => 2]);
        [, $out] = $this->importLine('import:media', ['email' => 'ann@example.test', 'source' => $same]);
        $this->assertStringContainsString('Going on with the copy that was stopped', $out);
        $this->assertSame(3, DB::table('media_jobs')->count());
        $this->noNetwork();
    }

    public function test_a_copy_left_to_the_worker_that_fails_or_is_cancelled_is_not_shown_as_running(): void
    {
        $ann = $this->person('ann@example.test');
        $this->mediaFolder($ann);
        app(MediaWorkerSwitch::class)->set(true, null);
        $worker = app(\App\Services\Media\Worker\MediaWorker::class);
        $src = $this->folder('gone');
        $this->putFile($src, 'a.bin', 'DATA');

        [$code, $out] = $this->importLine('import:media', ['email' => 'ann@example.test', 'source' => $src, '--queue' => true]);
        $this->assertSame(0, $code, $out);
        $job = DB::table('media_jobs')->sole();
        $this->assertSame('running', DB::table('import_runs')->value('state'));
        // The folder is taken away before the worker reaches the job: its step fails.
        $this->wipe($src);
        $this->assertSame('failed', $worker->step((string) $job->id));
        $run = DB::table('import_runs')->sole();
        $this->assertSame('stopped', $run->state);
        $this->assertStringContainsString('The source folder is no longer on this box', (string) $run->message);
        $this->assertNotNull($run->finished_at);
        $shown = $this->actingAs($ann)->getJson('/settings/import/data')->assertOk()->json('runs.0');
        $this->assertSame('stopped', $shown['state']);

        // The folder is back and the job is started again: the run goes on and ends.
        mkdir($src, 0777, true);
        $this->putFile($src, 'a.bin', 'DATA');
        $this->assertNull($worker->resume((string) $job->id));
        $this->assertSame('stepped', $worker->step((string) $job->id));
        $this->assertSame('running', DB::table('import_runs')->value('state'));
        $this->assertSame('done', $worker->step((string) $job->id));
        $this->assertSame(['done', 1], [DB::table('import_runs')->value('state'), (int) DB::table('import_runs')->value('written')]);

        // A copy a person cancels in the media worker before any step: the page shows it stopped.
        $other = $this->folder('other');
        $this->putFile($other, 'b.bin', 'DATA');
        $this->importLine('import:media', ['email' => 'ann@example.test', 'source' => $other, '--queue' => true]);
        $second = DB::table('media_jobs')->where('state', '!=', 'done')->sole();
        $this->assertNull($worker->cancel((string) $second->id));
        $runs = collect($this->getJson('/settings/import/data')->assertOk()->json('runs'));
        $cancelled = $runs->firstWhere('source', $other);
        $this->assertSame(['stopped', 'The copy was cancelled in the media worker.'], [$cancelled['state'], $cancelled['message']]);
        $this->assertSame('done', $runs->firstWhere('source', $src)['state']);
        $this->noNetwork();
    }

    public function test_the_import_page_shows_the_lines_and_the_runs_and_starts_nothing(): void
    {
        $ann = $this->person('ann@example.test');
        $owner = $this->person('owner@example.test', true);
        $src = $this->folder('notes');
        $this->putFile($src, 'a.md', 'Note a.');
        $this->importLine('import:notes', ['email' => 'ann@example.test', 'source' => $src]);
        $this->importLine('import:notes', ['email' => 'owner@example.test', 'source' => $src]);

        $this->actingAs($ann)->get('/settings/import', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('component', 'Personal/ImportTools');
        $view = $this->getJson('/settings/import/data')->assertOk()->json();
        $notes = collect($view['commands'])->firstWhere('kind', 'notes');
        $this->assertSame('php artisan import:notes ann@example.test /path/to/notes-folder --dry-run', $notes['dry_line']);
        // Work row W-0827 added the posts line.
        $this->assertCount(8, $view['commands']);
        $this->assertCount(1, $view['runs'], 'A person sees their own runs.');
        $this->assertSame(1, $view['runs'][0]['written']);

        $all = $this->actingAs($owner)->getJson('/settings/import/data')->assertOk()->json();
        $this->assertCount(2, $all['runs'], 'The owner of the node sees every run.');
        // The page has no route that starts an import.
        $this->actingAs($ann)->postJson('/settings/import', [])->assertStatus(405);
    }

    // ── Media with an organization as the owner (W-1037) ─────────────────────────────────────

    /** A made-up organization with this person as its agent. */
    private function organization(?User $agent): string
    {
        if (! Schema::hasTable('organization_files')) {
            Schema::dropIfExists('organizations');
            Schema::create('organizations', function ($t) {
                $t->uuid('id')->primary();
                $t->string('name');
                $t->uuid('agent_user_id')->nullable();
                $t->uuid('parent_organization_id')->nullable();
                $t->string('status')->default('active');
                $t->timestampsTz();
                $t->softDeletesTz();
            });
            Schema::dropIfExists('org_memberships');
            Schema::create('org_memberships', function ($t) {
                $t->uuid('id')->primary();
                $t->uuid('organization_id');
                $t->uuid('user_id');
                $t->string('status')->default('active');
                $t->timestampsTz();
                $t->softDeletesTz();
            });
            foreach (['2026_12_24_100000_organizations_own_assets', '2027_02_01_110000_site_moves_and_large_sites'] as $m) {
                (require base_path("database/migrations/$m.php"))->up();
            }
        }
        DB::table('organizations')->insert(['id' => $id = (string) Str::uuid(), 'name' => 'Garden Club', 'agent_user_id' => $agent?->id, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    public function test_media_for_an_organization_goes_to_its_folder_and_is_listed_on_its_page(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $org = $this->organization($ann);
        \Illuminate\Support\Facades\Storage::fake('local');
        app(MediaWorkerSwitch::class)->set(true, null);
        $src = $this->folder('clubphotos');
        $this->putFile($src, 'beds/rose.jpg', 'ROSE');
        $this->putFile($src, 'letter.pdf', 'PDFDATA');
        $this->putFile($src, 'tool.exe', 'NOT KEPT');

        // A person who does not manage the organization, and an id that is none, are refused.
        foreach ([['bo@example.test', $org], ['ann@example.test', (string) Str::uuid()], ['ann@example.test', 'x']] as [$who, $id]) {
            [$code, $out] = $this->importLine('import:media', ['email' => $who, 'source' => $src, '--organization' => $id]);
            $this->assertSame(1, $code);
            $this->assertStringContainsString('does not manage the files', $out);
        }
        $this->assertSame(0, DB::table('media_jobs')->count());

        [, $out] = $this->importLine('import:media', ['email' => 'ann@example.test', 'source' => $src, '--organization' => $org, '--dry-run' => true]);
        $this->assertStringContainsString('Dry run: 2 files', $out);
        $this->assertSame(0, DB::table('organization_files')->count());

        // Stopped after two steps, then the same line goes on. Ann needs no media folder of her own.
        config(['import_tools.media_files_per_step' => 1]);
        $line = ['email' => 'ann@example.test', 'source' => $src, '--organization' => $org];
        [$code, $out] = $this->importLine('import:media', $line + ['--limit' => 2]);
        $this->assertSame(0, $code, $out);
        $this->assertSame('stopped', DB::table('import_runs')->value('state'));
        [$code, $out] = $this->importLine('import:media', $line);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('on the page of the organization', $out);
        $run = DB::table('import_runs')->first();
        $this->assertSame(['done', 2, 1, 'organization', $org, $ann->id], [$run->state, (int) $run->written, (int) $run->refused, $run->owner_kind, $run->owner_id, $run->user_id]);

        $files = DB::table('organization_files')->where('organization_id', $org)->orderBy('name')->get();
        $this->assertSame(['letter.pdf', 'rose.jpg'], $files->pluck('name')->all());
        $this->assertSame(basename($src), DB::table('organization_media_libraries')->where('id', $files[0]->library_id)->value('name'));
        $assets = app(\App\Services\Organizations\OrgAssets::class);
        $this->assertSame('ROSE', \Illuminate\Support\Facades\Storage::disk($assets->disk())->get($files[1]->path));
        $this->assertStringContainsString('rose.jpg', (string) json_encode($assets->view($ann, $org)));

        // A second run adds nothing, and nothing belongs to the person.
        $this->importLine('import:media', $line);
        $this->assertSame(2, DB::table('organization_files')->count());
        $this->assertSame(0, DB::table('import_items')->where('user_id', $ann->id)->count());

        // The import page gives the lines for the organization, only to a person who manages it.
        $view = $this->actingAs($ann)->getJson('/settings/import/data')->assertOk()->json();
        $this->assertSame('php artisan import:media ann@example.test /path/to/photos-folder --organization='.$org, $view['media_owners'][0]['line']);
        $this->assertSame('Garden Club', $view['runs'][0]['organization']);
        $this->assertSame([], $this->actingAs($bo)->getJson('/settings/import/data')->assertOk()->json('media_owners'));
        $this->noNetwork();
    }
}
