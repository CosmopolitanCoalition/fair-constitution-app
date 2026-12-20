<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Home\Dashboards;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Work row W-0557 - the dashboards of a person work from the records of this node: the one task
 * system (personal_tasks), the local calendar (personal_events), the routine catalogue (routines and
 * their runs) and the community part. Each figure is the count of the person's own records, "today"
 * is the day in the person's own time zone, and nothing of another person is counted.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class DashboardsTest extends TestCase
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
            $t->string('locale')->nullable();
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_09_120000_create_assistant_approvals_table', '2026_12_15_160000_create_routines',
            '2026_12_23_150000_routine_steps_call_tools', '2027_01_03_100000_routine_flows'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The shared page data reads tables this fixture does not make. The page's own props are what is tested.
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->withoutVite();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function person(string $email, string $tz = 'UTC'): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'timezone' => $tz, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function task(User $u, string $title, ?string $due = null, string $status = 'open', ?string $doneAt = null, ?string $deletedAt = null): void
    {
        DB::table('personal_tasks')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'title' => $title, 'status' => $status, 'priority' => 3, 'due_at' => $due,
            'completed_at' => $doneAt, 'deleted_at' => $deletedAt, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function event(User $u, string $title, string $from, string $to, string $status = 'confirmed'): void
    {
        $cal = DB::table('personal_calendars')->where('user_id', $u->id)->value('id');
        if ($cal === null) {
            $cal = (string) Str::uuid();
            DB::table('personal_calendars')->insert(['id' => $cal, 'user_id' => $u->id, 'name' => 'Calendar', 'source' => 'native', 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('personal_events')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'calendar_id' => $cal, 'title' => $title, 'starts_at' => $from, 'ends_at' => $to,
            'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function routine(User $u, string $name, ?string $runAt = null, bool $enabled = true): string
    {
        $id = (string) Str::uuid();
        DB::table('routines')->insert(['id' => $id, 'user_id' => $u->id, 'name' => $name, 'steps' => json_encode([['kind' => 'say', 'text' => 'Hello']]), 'run_at' => $runAt,
            'enabled' => $enabled, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function ran(User $u, string $routine, string $at, string $via = 'button', string $status = 'done'): void
    {
        DB::table('routine_runs')->insert(['id' => (string) Str::uuid(), 'routine_id' => $routine, 'user_id' => $u->id, 'via' => $via, 'said' => 'Hello.', 'status' => $status, 'created_at' => $at]);
    }

    /** The figures of one dashboard as key => n. */
    private function figures(User $u, string $id): array
    {
        return array_column(app(Dashboards::class)->one($u, $id)['figures'], 'n', 'key');
    }

    public function test_the_four_dashboards_come_in_order_and_an_empty_person_reads_zero_everywhere(): void
    {
        $ann = $this->person('ann@example.test');
        $all = app(Dashboards::class)->all($ann);

        $this->assertSame(Dashboards::IDS, array_column($all, 'id'));
        foreach ($all as $board) {
            $this->assertNotEmpty($board['figures'], $board['id']);
            $this->assertSame([], $board['rows'], $board['id']);
            foreach ($board['figures'] as $f) {
                $this->assertSame(0, $f['n'], $board['id'].' '.$f['key']);
                $this->assertMatchesRegularExpression('/^[a-z-]+$/', $f['page'], 'A figure names its page by its registry id, never by an address.');
            }
        }
        $this->assertNull(app(Dashboards::class)->one($ann, 'weather'));
    }

    public function test_the_task_dashboard_counts_the_one_task_system_by_the_persons_own_day(): void
    {
        // Warsaw is one hour ahead of UTC on this day. The local day is 2027-03-01, from 2027-02-28 23:00 UTC.
        Carbon::setTestNow('2027-03-01 10:00:00');
        $ann = $this->person('ann@example.test', 'Europe/Warsaw');
        $bo = $this->person('bo@example.test');
        $this->task($ann, 'No date');
        $this->task($ann, 'Late since last week', '2027-02-22 09:00:00');
        // 22:30 UTC on the day before is still the day before in Warsaw: late.
        $this->task($ann, 'Late by the local day', '2027-02-28 22:30:00');
        // 23:30 UTC on the day before is already today in Warsaw.
        $this->task($ann, 'Today by the local day', '2027-02-28 23:30:00');
        $this->task($ann, 'Today', '2027-03-01 17:00:00');
        $this->task($ann, 'Tomorrow', '2027-03-02 09:00:00');
        $this->task($ann, 'Done this week', null, 'done', '2027-02-27 09:00:00');
        $this->task($ann, 'Done long ago', null, 'done', '2027-01-02 09:00:00');
        $this->task($ann, 'Removed', '2027-03-01 12:00:00', 'open', null, '2027-03-01 09:00:00');
        $this->task($bo, 'Of another person', '2027-02-01 09:00:00');

        $this->assertSame(['tasks_open' => 6, 'tasks_late' => 2, 'tasks_today' => 2, 'tasks_done_week' => 1], $this->figures($ann, 'tasks'));
        $rows = app(Dashboards::class)->one($ann, 'tasks')['rows'];
        $this->assertSame(['Late since last week', 'Late by the local day', 'Today by the local day', 'Today', 'Tomorrow'], array_column($rows, 'title'), 'The soonest come first, a task with no date last, five at most.');
        $this->assertSame(['late', 'late', '', '', ''], array_column($rows, 'note'));
        $this->assertSame('2027-02-22T09:00:00+00:00', $rows[0]['at']);
        // The other person sees only their own task.
        $this->assertSame(['tasks_open' => 1, 'tasks_late' => 1, 'tasks_today' => 0, 'tasks_done_week' => 0], $this->figures($bo, 'tasks'));
    }

    public function test_the_day_dashboard_reads_the_local_calendar(): void
    {
        Carbon::setTestNow('2027-03-01 10:00:00');
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $this->event($ann, 'Already over', '2027-03-01 07:00:00', '2027-03-01 08:00:00');
        $this->event($ann, 'On now', '2027-03-01 09:30:00', '2027-03-01 10:30:00');
        $this->event($ann, 'Lunch', '2027-03-01 12:00:00', '2027-03-01 13:00:00');
        $this->event($ann, 'Cancelled', '2027-03-01 15:00:00', '2027-03-01 16:00:00', 'cancelled');
        $this->event($ann, 'In three days', '2027-03-04 12:00:00', '2027-03-04 13:00:00');
        $this->event($ann, 'In a month', '2027-04-04 12:00:00', '2027-04-04 13:00:00');
        $this->event($bo, 'Of another person', '2027-03-01 12:00:00', '2027-03-01 13:00:00');

        $this->assertSame(['events_today' => 2, 'events_week' => 3, 'calendars' => 1], $this->figures($ann, 'day'));
        $this->assertSame(['On now', 'Lunch', 'In three days'], array_column(app(Dashboards::class)->one($ann, 'day')['rows'], 'title'));
    }

    public function test_the_routine_dashboard_reads_the_catalogue_and_its_runs(): void
    {
        Carbon::setTestNow('2027-03-01 10:00:00');
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $wake = $this->routine($ann, 'Wake', '07:30');
        $hand = $this->routine($ann, 'By hand');
        $this->routine($ann, 'Off', '07:30', false);
        DB::table('routines')->where('id', $this->routine($ann, 'Removed', '07:30'))->update(['deleted_at' => now()]);
        $theirs = $this->routine($bo, 'Theirs', '06:00');
        $this->ran($ann, $wake, '2027-03-01 06:30:00', 'schedule');
        $this->ran($ann, $hand, '2027-02-28 12:00:00', 'button', 'waiting');
        $this->ran($ann, $wake, '2027-02-01 06:30:00', 'schedule');
        $this->ran($bo, $theirs, '2027-03-01 06:00:00', 'schedule');

        $this->assertSame(['routines_kept' => 3, 'routines_timed' => 1, 'runs_week' => 2, 'runs_waiting' => 1], $this->figures($ann, 'routines'));
        $rows = app(Dashboards::class)->one($ann, 'routines')['rows'];
        $this->assertSame([['Wake', 'schedule', 'done'], ['By hand', 'button', 'waiting']], array_map(fn ($r) => [$r['title'], $r['via'], $r['note']], $rows), 'The newest run comes first.');
    }

    public function test_a_node_that_lacks_a_table_still_shows_the_other_dashboards(): void
    {
        Carbon::setTestNow('2027-03-01 10:00:00');
        $ann = $this->person('ann@example.test');
        $this->task($ann, 'One');
        Schema::drop('routine_step_runs');
        Schema::drop('routine_runs');
        Schema::drop('routines');

        $this->assertSame(1, $this->figures($ann, 'tasks')['tasks_open']);
        $this->assertSame(['routines_kept' => 0, 'routines_timed' => 0, 'runs_week' => 0, 'runs_waiting' => 0], $this->figures($ann, 'routines'));
        // The community part has no place for this person: zero, and no place name.
        $community = app(Dashboards::class)->one($ann, 'community');
        $this->assertNull($community['place']);
        $this->assertSame(['elections_open' => 0, 'petitions_open' => 0], array_column($community['figures'], 'n', 'key'));
    }

    public function test_the_page_opens_for_the_person_with_their_own_figures_and_a_guest_is_sent_to_sign_in(): void
    {
        $this->get('/workspace/dashboards')->assertRedirect();

        Carbon::setTestNow('2027-03-01 10:00:00');
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $this->task($ann, 'Mine');
        $this->task($bo, 'Theirs one');
        $this->task($bo, 'Theirs two');

        $this->actingAs($ann)->get('/workspace/dashboards')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Personal/Dashboards')
            ->has('dashboards', count(Dashboards::IDS))
            ->where('dashboards.0.id', 'day')->where('dashboards.1.id', 'tasks')->where('dashboards.2.id', 'routines')->where('dashboards.3.id', 'community')
            ->where('dashboards.1.figures.0.key', 'tasks_open')->where('dashboards.1.figures.0.n', 1)
            ->where('dashboards.1.rows.0.title', 'Mine'));
        $this->assertSame('workspace.dashboards', app('router')->getRoutes()->match(request()->create('/workspace/dashboards'))->getName());
    }
}
