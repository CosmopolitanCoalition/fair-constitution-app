<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Workouts\ExerciseCatalogue;
use App\Services\Workouts\ExerciseLibrary;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane workout-model (W-0625, W-0626, W-0627): the exercise library, programs with days, sessions
 * and sets, delete keeps history, export then import on a second account, sharing a program with a
 * household through the audience rules, and a bad import file refused.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class WorkoutModelTest extends TestCase
{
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_13_120000_create_households',
            '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_18_100000_create_item_audiences',
            '2026_12_28_100000_create_workout_tables'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A household headed by the first person, with the others as adults. Returns its id. */
    private function household(User $head, User ...$others): string
    {
        $h = (string) Str::uuid();
        DB::table('households')->insert(['id' => $h, 'name' => 'Home', 'created_by' => $head->id, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[$head, 'head'], ...array_map(fn ($u) => [$u, 'adult'], $others)] as [$u, $role]) {
            DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $h, 'user_id' => $u->id, 'role' => $role,
                'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }

        return $h;
    }

    /** The id of a shared library entry by its key. */
    private function entry(string $slug): string
    {
        return (string) DB::table('workout_exercises')->where('slug', $slug)->value('id');
    }

    /** Writes a two-day program for the person through the page. Returns the program as the server gives it. */
    private function makeProgram(User $u, string $name = 'Strength A'): array
    {
        $this->actingAs($u)->getJson('/workspace/workouts/state')->assertOk();

        return $this->actingAs($u)->postJson('/workspace/workouts/programs', [
            'name' => $name,
            'description' => 'Two days a week.',
            'days' => [
                ['name' => 'Upper', 'exercises' => [
                    ['exercise_id' => $this->entry('bench-press'), 'sets' => 3, 'reps' => 8, 'weight_kg' => 40, 'rest_seconds' => 120],
                    ['name' => 'Pull-up', 'sets' => 3, 'reps' => 6, 'rest_seconds' => 90],
                ]],
                ['name' => 'Lower', 'exercises' => [
                    ['exercise_id' => $this->entry('back-squat'), 'sets' => 5, 'reps' => 5, 'weight_kg' => 60.5, 'rest_seconds' => 180],
                    ['exercise_id' => $this->entry('plank'), 'sets' => 2, 'seconds' => 45, 'rest_seconds' => 60],
                ]],
            ],
        ])->assertCreated()->json('program');
    }

    public function test_the_library_is_seeded_once_and_holds_plain_facts_with_an_empty_link(): void
    {
        $library = app(ExerciseLibrary::class);
        $this->assertGreaterThanOrEqual(75, count(ExerciseCatalogue::all()));
        $first = $library->seed();
        $this->assertSame($first, $library->seed(), 'A second run writes the same rows.');
        $this->assertSame($first, DB::table('workout_exercises')->whereNull('user_id')->count(), 'A second run makes no copies.');

        $a = $this->person('ann@example.test');
        $list = $this->actingAs($a)->getJson('/workspace/workouts/state')->assertOk()->json('exercises');
        $squat = collect($list)->firstWhere('name', 'Back squat');
        $this->assertNotSame('', $squat['muscles']);
        $this->assertNotSame('', $squat['equipment']);
        $this->assertNull($squat['link'], 'The link starts empty.');

        // Only an http or https address is taken. The link is kept for this person only.
        $this->actingAs($a)->putJson("/workspace/workouts/exercises/{$squat['id']}/link", ['url' => 'javascript:alert(1)'])->assertStatus(422);
        $this->actingAs($a)->putJson("/workspace/workouts/exercises/{$squat['id']}/link", ['url' => 'ftp://example.test/v'])->assertStatus(422);
        $saved = $this->actingAs($a)->putJson("/workspace/workouts/exercises/{$squat['id']}/link", ['url' => 'https://video.example.test/watch?v=1'])->assertOk()->json('exercise');
        $this->assertSame('https://video.example.test/watch?v=1', $saved['link']);
        $b = $this->person('bo@example.test');
        $this->assertNull(collect($this->actingAs($b)->getJson('/workspace/workouts/state')->json('exercises'))->firstWhere('id', $squat['id'])['link']);

        // A person's own entry is theirs only.
        $own = $this->actingAs($a)->postJson('/workspace/workouts/exercises', ['name' => 'Towel row', 'muscles' => 'upper back', 'equipment' => 'towel, door'])->assertCreated()->json('exercise');
        $this->assertTrue($own['own']);
        $this->assertNull(collect($this->actingAs($b)->getJson('/workspace/workouts/state')->json('exercises'))->firstWhere('id', $own['id']));
        $this->actingAs($b)->deleteJson("/workspace/workouts/exercises/{$own['id']}")->assertStatus(422);
        $this->actingAs($a)->patchJson("/workspace/workouts/exercises/{$squat['id']}", ['name' => 'Renamed'])->assertStatus(422);
    }

    public function test_a_program_has_days_and_a_session_records_sets_and_delete_keeps_the_history(): void
    {
        $a = $this->person('ann@example.test');
        $program = $this->makeProgram($a);
        $this->assertSame(['Upper', 'Lower'], array_column($program['days'], 'name'));
        $this->assertSame(['Bench press', 'Pull-up'], array_column($program['days'][0]['exercises'], 'name'));
        $this->assertSame($this->entry('pull-up'), $program['days'][0]['exercises'][1]['exercise_id'], 'A name in the library is linked to its entry.');
        $this->assertSame(45, $program['days'][1]['exercises'][1]['seconds']);

        // A change replaces the days.
        $changed = $this->actingAs($a)->putJson("/workspace/workouts/programs/{$program['id']}", ['name' => 'Strength B', 'days' => [['name' => 'Full', 'exercises' => [['name' => 'Burpee', 'sets' => 3, 'reps' => 10]]]]])
            ->assertOk()->json('program');
        $this->assertSame('Strength B', $changed['name']);
        $this->assertCount(1, $changed['days']);
        $this->actingAs($a)->putJson("/workspace/workouts/programs/{$program['id']}", ['name' => 'X', 'days' => [['name' => 'D', 'exercises' => [['name' => 'Burpee', 'sets' => 99]]]]])->assertStatus(422);

        $session = $this->actingAs($a)->postJson('/workspace/workouts/sessions', ['program_id' => $program['id'], 'day_id' => $changed['days'][0]['id']])->assertCreated()->json('session');
        $this->assertSame('running', $session['state']);
        $this->assertSame('Full', $session['day_name']);
        $this->actingAs($a)->postJson("/workspace/workouts/sessions/{$session['id']}/sets", ['exercise_id' => $this->entry('burpee'), 'reps' => 10])->assertCreated();
        $after = $this->actingAs($a)->postJson("/workspace/workouts/sessions/{$session['id']}/sets", ['exercise_id' => $this->entry('burpee'), 'reps' => 8])->assertCreated()->json('session');
        $this->assertSame([1, 2], array_column($after['sets'], 'set_number'));
        $this->assertSame([10, 8], array_column($after['sets'], 'reps'));
        $this->actingAs($a)->postJson("/workspace/workouts/sessions/{$session['id']}/finish", ['state' => 'done'])->assertOk();
        $this->actingAs($a)->postJson("/workspace/workouts/sessions/{$session['id']}/sets", ['name' => 'Burpee', 'reps' => 1])->assertStatus(422);

        // Delete the program: the session and its sets still read, with their names.
        $this->actingAs($a)->deleteJson("/workspace/workouts/programs/{$program['id']}")->assertOk();
        $this->actingAs($a)->getJson("/workspace/workouts/programs/{$program['id']}")->assertNotFound();
        $kept = $this->actingAs($a)->getJson("/workspace/workouts/sessions/{$session['id']}")->assertOk()->json('session');
        $this->assertSame('Strength B', $kept['program_name']);
        $this->assertSame('done', $kept['state']);
        $this->assertSame(['Burpee', 'Burpee'], array_column($kept['sets'], 'name'));
        $this->assertSame($session['id'], $this->actingAs($a)->getJson('/workspace/workouts/state')->json('history.0.id'));

        // A session is its owner's alone.
        $b = $this->person('bo@example.test');
        $this->actingAs($b)->getJson("/workspace/workouts/sessions/{$session['id']}")->assertNotFound();
    }

    public function test_export_then_import_on_a_second_account(): void
    {
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $program = $this->makeProgram($a);
        $own = $this->actingAs($a)->postJson('/workspace/workouts/exercises', ['name' => 'Towel row', 'muscles' => 'upper back', 'equipment' => 'towel'])->assertCreated()->json('exercise');
        $program['days'][0]['exercises'][] = ['exercise_id' => $own['id'], 'sets' => 2, 'reps' => 12];
        $this->actingAs($a)->putJson("/workspace/workouts/programs/{$program['id']}", $program)->assertOk();

        $res = $this->actingAs($a)->get("/workspace/workouts/programs/{$program['id']}/export")->assertOk();
        $this->assertStringContainsString('attachment', (string) $res->headers->get('Content-Disposition'));
        $doc = json_decode($res->getContent(), true);
        $this->assertSame('cga-workout-program', $doc['format']);
        $this->assertSame(1, $doc['version']);
        $this->assertStringNotContainsString($program['id'], $res->getContent(), 'The file carries no id.');
        $this->assertStringNotContainsString($own['id'], $res->getContent());

        // Bo has never seen Ann's program and cannot read it.
        $this->actingAs($b)->getJson("/workspace/workouts/programs/{$program['id']}")->assertNotFound();
        $file = UploadedFile::fake()->createWithContent('strength.workout.json', $res->getContent());
        $copy = $this->actingAs($b)->post('/workspace/workouts/programs/import', ['file' => $file], ['Accept' => 'application/json'])->assertCreated()->json('program');
        $this->assertNotSame($program['id'], $copy['id']);
        $this->assertTrue($copy['own']);
        $this->assertSame(['Upper', 'Lower'], array_column($copy['days'], 'name'));
        $this->assertSame(['Bench press', 'Pull-up', 'Towel row'], array_column($copy['days'][0]['exercises'], 'name'));
        $this->assertSame($this->entry('bench-press'), $copy['days'][0]['exercises'][0]['exercise_id'], 'A library name links to the library entry.');
        // Ann's own entry becomes a new entry of Bo's own. Ann's id is never used.
        $towel = $copy['days'][0]['exercises'][2]['exercise_id'];
        $this->assertNotNull($towel);
        $this->assertNotSame($own['id'], $towel);
        $this->assertSame($b->id, (string) DB::table('workout_exercises')->where('id', $towel)->value('user_id'));
        $this->assertSame(60.5, $copy['days'][1]['exercises'][0]['weight_kg']);
    }

    public function test_a_bad_import_file_is_refused(): void
    {
        // More than ten files are sent in this test. The limit of ten a minute is not what it checks.
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $b = $this->person('bo@example.test');
        $post = fn (string $text) => $this->actingAs($b)->post('/workspace/workouts/programs/import',
            ['file' => UploadedFile::fake()->createWithContent('p.json', $text)], ['Accept' => 'application/json']);
        $good = fn (array $program, $version = 1) => json_encode(['format' => 'cga-workout-program', 'version' => $version, 'program' => $program]);

        $post('not json at all')->assertStatus(422);
        $post(json_encode(['format' => 'something-else', 'version' => 1, 'program' => ['name' => 'X', 'days' => [['name' => 'D', 'exercises' => []]]]]))->assertStatus(422);
        $post($good(['name' => 'X', 'days' => [['name' => 'D', 'exercises' => []]]], 99))->assertStatus(422);
        $post($good(['name' => '', 'days' => [['name' => 'D', 'exercises' => []]]]))->assertStatus(422);
        $post($good(['name' => 'X', 'days' => []]))->assertStatus(422);
        $post($good(['name' => 'X', 'days' => array_fill(0, 15, ['name' => 'D', 'exercises' => []])]))->assertStatus(422);
        $post($good(['name' => 'X', 'days' => [['name' => 'D', 'exercises' => array_fill(0, 31, ['name' => 'Plank', 'sets' => 1])]]]))->assertStatus(422);
        $post($good(['name' => 'X', 'days' => [['name' => 'D', 'exercises' => [['name' => 'Plank', 'sets' => -3]]]]]))->assertStatus(422);
        $post($good(['name' => 'X', 'days' => [['name' => 'D', 'exercises' => [['name' => 'Plank', 'sets' => 'many']]]]]))->assertStatus(422);
        $post(str_repeat(' ', 70000).'{}')->assertStatus(422);
        $this->assertSame(0, DB::table('workout_programs')->count(), 'Nothing was written.');
        $this->assertSame(0, DB::table('workout_exercises')->where('user_id', $b->id)->count(), 'A refused file leaves no exercise entries.');

        // An id in the file is ignored.
        $planted = (string) Str::uuid();
        $ok = $post($good(['id' => $planted, 'name' => 'Fine', 'days' => [['id' => $planted, 'name' => 'D', 'exercises' => [['exercise_id' => $planted, 'name' => 'Plank', 'sets' => 2]]]]]))
            ->assertCreated()->json('program');
        $this->assertNotSame($planted, $ok['id']);
        $this->assertNotSame($planted, $ok['days'][0]['id']);
        $this->assertNotSame($planted, $ok['days'][0]['exercises'][0]['exercise_id']);
    }

    public function test_a_household_member_sees_and_starts_a_shared_program_and_a_stranger_does_not(): void
    {
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $c = $this->person('cy@example.test');
        $hid = $this->household($a, $b);
        $program = $this->makeProgram($a, 'Family circuit');

        // Private by default.
        $this->actingAs($b)->getJson("/workspace/workouts/programs/{$program['id']}")->assertNotFound();
        $this->assertSame([], $this->actingAs($b)->getJson('/workspace/workouts/state')->json('programs'));

        // Ann opens it to the household through the audience rules.
        $this->actingAs($b)->putJson('/settings/audience/item', ['kind' => 'program', 'id' => $program['id'], 'rings' => [['ring' => 'household', 'ring_id' => $hid]]])->assertStatus(422);
        $this->actingAs($a)->putJson('/settings/audience/item', ['kind' => 'program', 'id' => $program['id'], 'rings' => [['ring' => 'household', 'ring_id' => $hid]]])->assertOk();

        $seen = $this->actingAs($b)->getJson('/workspace/workouts/state')->assertOk()->json('programs');
        $this->assertSame(['Family circuit'], array_column($seen, 'name'));
        $this->assertFalse($seen[0]['own']);
        $this->assertSame('Ann', $seen[0]['owner']);
        $read = $this->actingAs($b)->getJson("/workspace/workouts/programs/{$program['id']}")->assertOk()->json('program');
        $this->assertFalse($read['own']);
        // Sight never gives the right to change it.
        $this->actingAs($b)->putJson("/workspace/workouts/programs/{$program['id']}", ['name' => 'Mine now', 'days' => [['name' => 'D', 'exercises' => []]]])->assertStatus(422);
        $this->actingAs($b)->deleteJson("/workspace/workouts/programs/{$program['id']}")->assertStatus(422);

        // Bo starts it. The session is Bo's own: Ann does not see it.
        $session = $this->actingAs($b)->postJson('/workspace/workouts/sessions', ['program_id' => $program['id'], 'day_id' => $read['days'][1]['id']])->assertCreated()->json('session');
        $this->assertSame('Lower', $session['day_name']);
        $this->actingAs($b)->postJson("/workspace/workouts/sessions/{$session['id']}/sets", ['exercise_id' => $this->entry('back-squat'), 'reps' => 5, 'weight_kg' => 50])->assertCreated();
        $this->actingAs($a)->getJson("/workspace/workouts/sessions/{$session['id']}")->assertNotFound();
        $this->assertSame([], $this->actingAs($a)->getJson('/workspace/workouts/state')->json('history'));
        $this->assertSame((string) $b->id, (string) DB::table('workout_sessions')->where('id', $session['id'])->value('user_id'));

        // Bo can copy it to a private program of his own.
        $copy = $this->actingAs($b)->postJson("/workspace/workouts/programs/{$program['id']}/copy")->assertCreated()->json('program');
        $this->assertTrue($copy['own']);

        // A stranger sees nothing, cannot start it, copy it or export it.
        $this->assertSame([], $this->actingAs($c)->getJson('/workspace/workouts/state')->json('programs'));
        $this->actingAs($c)->getJson("/workspace/workouts/programs/{$program['id']}")->assertNotFound();
        $this->actingAs($c)->postJson('/workspace/workouts/sessions', ['program_id' => $program['id']])->assertStatus(422);
        $this->actingAs($c)->postJson("/workspace/workouts/programs/{$program['id']}/copy")->assertStatus(422);
        $this->actingAs($c)->getJson("/workspace/workouts/programs/{$program['id']}/export")->assertNotFound();

        // A member who leaves loses sight at once.
        DB::table('household_members')->where('household_id', $hid)->where('user_id', $b->id)->update(['status' => 'left']);
        $this->actingAs($b)->getJson("/workspace/workouts/programs/{$program['id']}")->assertNotFound();
    }
}
