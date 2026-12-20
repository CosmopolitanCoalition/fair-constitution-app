<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\RoleService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\LivePgConnection;
use Tests\TestCase;

/**
 * mockups-v3-wiring Phase 3c — the journeys engine: durable per-user step
 * completion (journey_progress), the append-only achievements ledger, and
 * the /civic/record achievements prop.
 *
 * The MyProfileTabsTest posture: DB-backed paths run on the guarded live-pg
 * connection (never RefreshDatabase — the live dev DB is not disposable);
 * everything inside one rolled-back transaction; SKIPS when pg is
 * unreachable — run inside the app container.
 */
class JourneysTest extends TestCase
{
    use LivePgConnection;

    private const LIVE_CONNECTION = 'pgsql_journeys';

    /** A live 5-step journey (config/cga/journeys.php). */
    private const LIVE_JOURNEY = 'form-a-group';

    /** A planned journey — step marking must reject. */
    /* No PLANNED_JOURNEY constant: the non-live fixture is injected inside the
       test that needs it (see below), so no engine pin depends on a real arc
       staying planned. All 14 catalogued arcs are live as of 2026-07-26. */

    public function test_the_index_renders_every_catalogued_journey(): void
    {
        $this->onLivePg(function () {
            $user = $this->aUser('Journey Browser');

            $this->actingAs($user)
                ->get('/journeys')
                ->assertOk()
                // Derived from the registry, not hardcoded: the catalogue is
                // content and grows (arc 14 `become-a-resident` landed 07-26).
                // Pinning a literal count made a CONTENT edit break an ENGINE
                // test, which is the wrong coupling — what matters is that the
                // index renders every catalogued arc, whatever the number.
                ->assertInertia(fn (Assert $page) => $page
                    ->component('Civic/Journeys')
                    ->has('journeys', count(config('cga.journeys')))
                    ->where('journeys.0.steps_done', 0)
                    ->where('journeys.0.completed', false));
        });
    }

    public function test_a_journey_carries_its_understand_it_first_learn_link(): void
    {
        $this->onLivePg(function () {
            $user = $this->aUser('Journey Learner');

            // A role's-work journey points at that role's Learn track (§③).
            $this->actingAs($user)->get('/journeys/committee-session')
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('Civic/Journey')
                    ->where('learn.track', 'legislature')
                    ->where('learn.href', '/learn/legislature'));

            // A rights/process journey has no role track — the general library.
            $this->actingAs($user)->get('/journeys/'.self::LIVE_JOURNEY)
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->where('learn.track', null)
                    ->where('learn.href', '/learn'));
        });
    }

    public function test_completing_every_step_earns_exactly_one_achievement_idempotently(): void
    {
        $this->onLivePg(function () {
            $user  = $this->aUser('Journey Finisher');
            $steps = count(config('cga.journeys.' . self::LIVE_JOURNEY . '.steps'));

            // Work row W-0850: the steps come from the filed record, then the page saves them.
            self::recordTheArc($user);
            $this->actingAs($user)
                ->post('/journeys/' . self::LIVE_JOURNEY . '/steps')
                ->assertRedirect();

            $progress = DB::table('journey_progress')
                ->where('user_id', (string) $user->id)
                ->where('journey_id', self::LIVE_JOURNEY)
                ->first();

            $this->assertNotNull($progress, 'a progress row exists');
            $this->assertNotNull($progress->completed_at, 'the journey completed');
            $this->assertCount($steps, json_decode($progress->steps_done, true));

            $medals = fn () => DB::table('achievements')
                ->where('user_id', (string) $user->id)
                ->where('award_key', self::LIVE_JOURNEY)
                ->count();

            $this->assertSame(1, $medals(), 'exactly ONE achievement row');

            // Idempotent: re-posting a step never mints a second medal.
            $this->actingAs($user)
                ->post('/journeys/' . self::LIVE_JOURNEY . '/steps', ['step' => $steps - 1])
                ->assertRedirect();

            $this->assertSame(1, $medals(), 'still exactly one after the repeat POST');

            // The earn is sealed to the audit chain + denormalizes the title.
            $medal = DB::table('achievements')
                ->where('user_id', (string) $user->id)
                ->where('award_key', self::LIVE_JOURNEY)
                ->first();
            // The ledger stores the i18n KEY, not English words (K-2 change 3,
            // operator-approved). This table is write-once and it federates, so
            // a title written today can never be rewritten — an English string
            // here would be English forever, in every language. The display
            // name is resolved at render from the same key.
            $this->assertSame(
                'achievement.tour.' . str_replace('-', '_', self::LIVE_JOURNEY),
                $medal->title,
                'the ledger stores a translatable key, never a denormalized English title'
            );
            $this->assertNotNull($medal->audit_seq, 'sealed to the audit chain');
        });
    }

    public function test_unmarking_after_completion_is_rejected_and_steps_stay_frozen(): void
    {
        $this->onLivePg(function () {
            $user  = $this->aUser('Frozen Finisher');
            $steps = count(config('cga.journeys.' . self::LIVE_JOURNEY . '.steps'));

            self::recordTheArc($user);
            $this->actingAs($user)->post('/journeys/' . self::LIVE_JOURNEY . '/steps');

            // Completion is a ledger event — undo is rejected (422).
            $this->actingAs($user)
                ->deleteJson('/journeys/' . self::LIVE_JOURNEY . '/steps', ['step' => 0])
                ->assertStatus(422);

            $progress = DB::table('journey_progress')
                ->where('user_id', (string) $user->id)
                ->where('journey_id', self::LIVE_JOURNEY)
                ->first();

            $this->assertNotNull($progress->completed_at, 'still completed');
            $this->assertCount($steps, json_decode($progress->steps_done, true), 'steps frozen');
        });
    }

    public function test_a_step_is_never_marked_or_unmarked_by_hand(): void
    {
        $this->onLivePg(function () {
            $user = $this->aUser('Hand Ticker');

            // Work row W-0850: nothing on the record, so no hand mark is taken.
            $this->actingAs($user)
                ->postJson('/journeys/' . self::LIVE_JOURNEY . '/steps', ['step' => 0])
                ->assertStatus(422)
                ->assertJsonPath('errors.step.0', \App\Services\JourneyService::NOT_ON_RECORD);
            $this->actingAs($user)
                ->deleteJson('/journeys/' . self::LIVE_JOURNEY . '/steps', ['step' => 0])
                ->assertStatus(422);

            $this->assertSame(0, DB::table('journey_progress')->where('user_id', (string) $user->id)->count());
        });
    }

    public function test_a_planned_journey_rejects_step_marking(): void
    {
        $this->onLivePg(function () {
            $user = $this->aUser('Too Early');

            // The fixture is INJECTED, not borrowed from the catalogue. This
            // pin is about the ENGINE — liveJourneyOrFail refusing a non-live
            // arc — and it used to point at whichever real arc happened to be
            // planned. That coupled an engine guarantee to editorial content:
            // when the economy arcs went live on 2026-07-26 there were no
            // planned arcs left, and the pin would have had nothing to stand
            // on. Injecting one keeps the guarantee testable forever.
            config(['cga.journeys.pin-not-live' => [
                'title'  => 'A planned journey (test fixture)',
                'steps'  => ['One', 'Two'],
                'status' => 'planned',
                'cls'    => 'people',
            ]]);

            $this->actingAs($user)
                ->postJson('/journeys/pin-not-live/steps', ['step' => 0])
                ->assertStatus(422);

            // An unknown journey 404s on show and 422s on marking.
            $this->actingAs($user)->get('/journeys/not-a-journey')->assertNotFound();
            $this->actingAs($user)
                ->postJson('/journeys/not-a-journey/steps', ['step' => 0])
                ->assertStatus(422);

            // A step off the arc rejects too.
            $this->actingAs($user)
                ->postJson('/journeys/' . self::LIVE_JOURNEY . '/steps', ['step' => 99])
                ->assertStatus(422);
        });
    }

    public function test_achievements_appear_on_the_profile(): void
    {
        $this->onLivePg(function () {
            $user  = $this->aUser('Decorated Player');

            self::recordTheArc($user);
            $this->actingAs($user)->post('/journeys/' . self::LIVE_JOURNEY . '/steps');

            $this->actingAs($user)
                ->get('/civic/record?tab=achievements')
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('Civic/MyRecord')
                    ->where('tab', 'achievements')
                    ->has('achievements', 1)
                    ->where('achievements.0.award_key', self::LIVE_JOURNEY)
                    // The i18n key travels to the client; the English name is
                    // resolved at render, not stored. See the note above.
                    ->where(
                        'achievements.0.title',
                        'achievement.tour.' . str_replace('-', '_', self::LIVE_JOURNEY),
                    ));
        });
    }

    public function test_the_append_only_trigger_blocks_update_on_achievements(): void
    {
        $this->onLivePg(function () {
            $user = $this->aUser('Ledger Tamperer');

            DB::table('achievements')->insert([
                'user_id'    => (string) $user->id,
                'award_key'  => 'election',
                'title'      => 'An election, end to end',
                'earned_at'  => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // The BEFORE UPDATE trigger raises — the ledger cannot be edited.
            // (This aborts the surrounding transaction; keep it the LAST
            // statement — onLivePg's finally rolls the whole thing back.)
            $caught = null;
            try {
                DB::update(
                    'UPDATE achievements SET title = ? WHERE user_id = ?',
                    ['A forged medal', (string) $user->id],
                );
            } catch (QueryException $e) {
                $caught = $e;
            }

            $this->assertInstanceOf(QueryException::class, $caught, 'UPDATE must be blocked');
            $this->assertStringContainsString('append-only', $caught->getMessage());
        });
    }

    // ── helpers (the MyProfileTabsTest live-pg posture) ──────────────────────

    /**
     * Work row W-0850: the filed record of the whole arc. The person's accepted filings of the step
     * forms and of the guided flow's form, and a finished real run of the flow with its act accepted.
     */
    public static function recordTheArc(User $user, string $journeyId = self::LIVE_JOURNEY): void
    {
        $audit = app(\App\Services\AuditService::class);
        $flow = (string) config("cga.journeys.{$journeyId}.flow");
        $forms = array_filter(array_map(fn ($step) => $step['form'] ?? null, config("cga.journeys.{$journeyId}.steps")));
        foreach (array_unique(array_merge($forms, \App\Services\JourneyService::flowForms($flow))) as $form) {
            $audit->append(module: 'test', event: 'journey.record', payload: [], ref: $form, actorId: (string) $user->id);
        }
        DB::table('flow_runs')->insert([
            'id' => (string) Str::uuid(), 'flow_id' => $flow, 'flow_version' => 1, 'holder' => 'person:' . $user->id,
            'user_id' => (string) $user->id, 'mode' => 'real', 'subject_ref' => '', 'answers' => '{}',
            'acts' => json_encode(['act' => ['status' => 'accepted', 'pass' => 1]]), 'pass' => 1,
            'finished_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function aUser(string $name): User
    {
        return User::create([
            'name' => $name,
            'email' => 'journeys-'.Str::uuid().'@test.invalid',
            'password' => Str::random(32),
            'terms_accepted_at' => now(),
        ]);
    }

    private function onLivePg(callable $body): void
    {
        // This suite exercises the route handlers, not the CSRF layer
        // (the SupportReportTest posture for JSON/without-token POSTs).
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);

        $conn = $this->livePg(self::LIVE_CONNECTION);
        $original = DB::getDefaultConnection();
        DB::setDefaultConnection(self::LIVE_CONNECTION);
        app(RoleService::class)->flush();
        $conn->beginTransaction();

        try {
            $body();
        } finally {
            while ($conn->transactionLevel() > 0) {
                $conn->rollBack();
            }
            DB::setDefaultConnection($original);
            app(RoleService::class)->flush();
        }
    }
}
