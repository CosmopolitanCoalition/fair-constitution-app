<?php

namespace Tests\Feature;

use App\Services\Education\TrainingGateService;
use App\Services\Sites\Import\LifterLmsImport;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * W-1047: the import reads a LifterLMS course export and makes a draft track with lessons, media
 * and quizzes; the report lists what was not mapped. Runs on the sqlite fixture connection. The
 * education tables are made by hand here: their first migration uses PostgreSQL-only statements.
 */
class SiteLifterLmsImportTest extends TestCase
{
    use SitesFixture;

    private const COURSE = 'tests/fixtures/sites/lifterlms-course.json';

    private const MEDIA = 'tests/fixtures/sites/lifterlms-media';

    protected function setUp(): void
    {
        parent::setUp();
        $this->sitesTables();
        foreach (['education_lesson_files', 'education_lesson_bodies', 'education_questions', 'education_modules', 'education_tracks'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::create('education_tracks', function ($t) {
            $t->uuid('id')->primary();
            $t->string('key', 64);
            $t->string('title', 160);
            $t->string('unit_ref', 64)->nullable();
            $t->string('status', 16)->default('live');
            $t->unsignedSmallInteger('ordering')->default(0);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('education_modules', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('track_id');
            $t->string('key', 64);
            $t->string('title', 160);
            $t->string('surface_id', 64)->nullable();
            $t->unsignedSmallInteger('minutes')->nullable();
            $t->string('status', 16)->default('live');
            $t->unsignedSmallInteger('ordering')->default(0);
            $t->integer('revision_number')->default(1);
            $t->uuid('published_by')->nullable();
            $t->timestampTz('published_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('education_questions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('module_id');
            $t->string('key', 64);
            $t->text('prompt');
            $t->text('choices');
            $t->text('correct_keys');
            $t->unsignedSmallInteger('weight')->default(3);
            $t->unsignedSmallInteger('ordering')->default(0);
            $t->timestamps();
            $t->softDeletes();
        });
        (require base_path('database/migrations/2027_01_24_190000_imported_courses.php'))->up();
    }

    private function questions(string $moduleId): array
    {
        return DB::table('education_questions')->where('module_id', $moduleId)->orderBy('ordering')->get()->map(fn ($q) => [
            'prompt' => $q->prompt, 'choices' => json_decode($q->choices, true), 'correct' => json_decode($q->correct_keys, true),
        ])->all();
    }

    public function test_the_command_makes_a_draft_track_with_lessons_media_and_quizzes_and_reports_what_was_not_mapped(): void
    {
        $u = $this->person('teacher@example.org');
        $code = Artisan::call('sites:import-lifterlms', ['file' => base_path(self::COURSE), '--media' => base_path(self::MEDIA), '--by' => 'teacher@example.org']);
        $out = Artisan::output();
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('3/3  Counting the vote', $out);
        $this->assertStringContainsString('Nothing is published.', $out);

        // One draft track, owned by the person who imported it.
        $track = DB::table('education_tracks')->first();
        $this->assertSame(['How a Fair Constitution works', 'draft', 'user', $u->id], [$track->title, $track->status, $track->owner_type, $track->owner_id]);
        // A draft never arms the training gate.
        $this->assertFalse(app(TrainingGateService::class)->hasLiveTraining((string) $track->key));

        // Three draft lessons in course order.
        $lessons = DB::table('education_modules')->where('track_id', $track->id)->orderBy('ordering')->get();
        $this->assertSame(['Seats and districts', 'The quorum', 'Counting the vote'], $lessons->pluck('title')->all());
        $this->assertSame(['draft'], $lessons->pluck('status')->unique()->values()->all());
        $this->assertSame(15, (int) $lessons[0]->minutes);

        // The body of lesson one: the section title, the text with its marks, the picture from the media folder.
        $body = json_decode((string) DB::table('education_lesson_bodies')->where('module_id', $lessons[0]->id)->value('blocks'), true);
        $this->assertSame(['kind' => 'heading', 'data' => ['text' => 'Part one: the chamber', 'level' => 2]], $body[0]);
        $this->assertSame('Why five to nine seats', $body[1]['data']['text']);
        $this->assertStringContainsString('**five to nine**', $body[2]['data']['source']);
        $picture = collect($body)->firstWhere('kind', 'picture');
        $file = DB::table('education_lesson_files')->where('id', $picture['data']['file'])->first();
        $this->assertSame(['chamber-1024x683.png', 'image/png', $track->id], [$file->name, $file->mime, $file->track_id]);
        Storage::disk('local')->assertExists($file->path);
        // Lesson three: its featured picture opens the body.
        $body3 = json_decode((string) DB::table('education_lesson_bodies')->where('module_id', $lessons[2]->id)->value('blocks'), true);
        $this->assertSame('Part two: the vote', $body3[1]['data']['text']);
        $this->assertSame('ballot.jpg', DB::table('education_lesson_files')->where('id', $body3[0]['data']['file'])->value('name'));

        // The quiz: the one-answer choice and the true or false question.
        $this->assertSame([
            ['prompt' => 'How many seats may one district hold at most?', 'choices' => ['a' => 'Five', 'b' => 'Nine', 'c' => 'Twelve'], 'correct' => ['b']],
            ['prompt' => 'A chamber above nine seats is divided into districts.', 'choices' => ['a' => 'True', 'b' => 'False'], 'correct' => ['a']],
        ], $this->questions((string) $lessons[0]->id));

        // The report lists what was not mapped.
        $report = DB::table('site_imports')->value('report');
        $report = json_decode((string) $report, true);
        $byTitle = collect($report['items'])->keyBy('title');
        $course = $byTitle['How a Fair Constitution works'];
        $this->assertSame('draft track', $course['new']);
        foreach (['access plans and prices', 'certificates', 'drip schedule', 'the course description (a track keeps its title only)'] as $n) {
            $this->assertContains($n, $course['not_mapped']);
        }
        $one = $byTitle['Seats and districts'];
        $this->assertSame(2, $one['mapped']['quiz questions']);
        $joined = implode(' | ', $one['not_mapped']);
        $this->assertStringContainsString('video embed https://video.example.org/watch/seats', $joined);
        $this->assertStringContainsString('a "long_answer" question', $joined);
        $this->assertStringContainsString('more than one correct answer', $joined);
        $this->assertStringContainsString('quiz pass mark 65', $joined);
        $this->assertContains('assignment (a draft track has no assignments)', $byTitle['The quorum']['not_mapped']);
        $this->assertNotSame([], $byTitle['Counting the vote']['not_mapped']); // the iframe
        $this->assertContains(['name' => 'absent.png', 'why' => 'not in the media folder'], $report['media_not_mapped']);
        $this->assertSame('done', DB::table('site_imports')->value('state'));
    }

    public function test_a_second_run_makes_nothing_twice_and_a_stopped_run_goes_on(): void
    {
        $u = $this->person('teacher@example.org');
        $import = app(LifterLmsImport::class);
        $file = base_path(self::COURSE);
        $id = $import->start($u, 'user', $u->id, $file, 'course.json');
        $import->run($id, $u, $file, base_path(self::MEDIA));
        $this->assertSame(1, DB::table('education_tracks')->count());
        $this->assertSame(3, DB::table('education_modules')->count());
        $this->assertSame(2, DB::table('education_lesson_files')->count());
        // The same import run again after it is done: nothing new.
        $import->run($id, $u, $file, base_path(self::MEDIA));
        $this->assertSame([1, 3, 2, 2], [DB::table('education_tracks')->count(), DB::table('education_modules')->count(),
            DB::table('education_lesson_files')->count(), DB::table('education_questions')->count()]);

        // A run that stopped after lesson one goes on from lesson two and writes each lesson once.
        DB::table('site_imports')->where('id', $id)->update(['state' => 'running']);
        $stored = json_decode((string) DB::table('site_imports')->where('id', $id)->value('report'), true);
        $first = array_key_first($stored['done']);
        $stored['done'] = [$first => $stored['done'][$first]];
        DB::table('site_imports')->where('id', $id)->update(['report' => json_encode($stored), 'done_items' => 1]);
        $again = $import->run($id, $u, $file, base_path(self::MEDIA));
        $this->assertCount(3, $again['done']);
        $this->assertSame([3, 2], [DB::table('education_modules')->count(), DB::table('education_lesson_files')->count()]);
    }

    public function test_the_page_flow_imports_a_course_for_an_organization_and_refuses_a_stranger(): void
    {
        $agent = $this->person('agent@example.org');
        $other = $this->person('other@example.org');
        $org = (string) \Illuminate\Support\Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Garden Club', 'agent_user_id' => $agent->id, 'created_at' => now(), 'updated_at' => now()]);
        $upload = fn () => UploadedFile::fake()->createWithContent('course.json', (string) file_get_contents(base_path(self::COURSE)));

        $this->actingAs($other)->post('/settings/sites/imports', ['kind' => 'lifterlms', 'owner_type' => 'organization', 'owner_id' => $org, 'file' => $upload()], ['Accept' => 'application/json'])
            ->assertStatus(422);
        $start = $this->actingAs($agent)->post('/settings/sites/imports', ['kind' => 'lifterlms', 'owner_type' => 'organization', 'owner_id' => $org, 'file' => $upload()], ['Accept' => 'application/json'])
            ->assertOk()->json();
        // The page sends only the pictures the course names.
        $this->assertEqualsCanonicalizing(['2025/03/chamber.png', '2025/03/absent.png', '2025/03/ballot.jpg'], $start['needs']);
        $this->actingAs($agent)->post("/settings/sites/imports/{$start['id']}/media", [
            'files' => [UploadedFile::fake()->createWithContent('chamber.png', (string) file_get_contents(base_path(self::MEDIA.'/2025/03/chamber.png')))],
            'paths' => ['2025/03/chamber.png'],
        ], ['Accept' => 'application/json'])->assertOk();
        $this->actingAs($agent)->postJson("/settings/sites/imports/{$start['id']}/run")->assertOk();
        $view = $this->actingAs($agent)->getJson("/settings/sites/imports/{$start['id']}")->assertOk()->json();
        $this->assertSame('done', $view['state']);
        $this->assertSame(['organization', $org, 'draft'], [DB::table('education_tracks')->value('owner_type'), DB::table('education_tracks')->value('owner_id'), DB::table('education_tracks')->value('status')]);
        $this->assertContains(['name' => 'ballot.jpg', 'why' => 'not in the media folder'], $view['report']['media_not_mapped']);
        // A file that is not a course export is refused.
        $this->actingAs($agent)->post('/settings/sites/imports', ['kind' => 'lifterlms', 'owner_type' => 'organization', 'owner_id' => $org,
            'file' => UploadedFile::fake()->createWithContent('x.json', '{"title":"x"}')], ['Accept' => 'application/json'])->assertStatus(422);
    }
}
