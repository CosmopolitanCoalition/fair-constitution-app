<?php

namespace Tests\Feature\Flows\Concerns;

use App\Models\User;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\Practice\Scenarios;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane GF6-A: the fixture of the court room guide tests (jury-service, witness-testimony,
 * judge-verdict, file-appeal), on the civic flow fixture (Concerns/CivicFlowFixture): the case
 * tables, the chat names a court room gives a person (matrix_identities, social_profiles), and a
 * real court with one case for the real-mode tests.
 */
trait CourtRoomFixture
{
    use CivicFlowFixture;

    /** The tables the court room guides read and write, beside the civic fixture's own. */
    protected const COURT_TABLES = ['cases', 'case_parties', 'case_filings', 'panels', 'panel_judges', 'verdicts', 'clock_timers',
        'matrix_identities', 'social_profiles'];

    protected function bootCourtRoom(bool $foreignKeys = false): void
    {
        $this->bootCivic(self::COURT_TABLES, $foreignKeys);
        $this->app->instance(FlowRegistry::class, new FlowRegistry(resource_path('flows')));
        $this->app->instance(Scenarios::class, new Scenarios(resource_path('flows/scenarios')));
        Cache::flush();
        // A judge of a sample court is a trained one: the training gate of the judge track is armed.
        $this->publishTraining('F-JDG-011');
    }

    /**
     * A real appointed court with three seated judges on the panel of one case, in a real place.
     * Ann presides. Returns the case id, the place id and the judges.
     *
     * @return array{string, string, array<string, User>}
     */
    protected function realCourt(string $status, string $kind = 'civil'): array
    {
        $place = (string) Str::uuid();
        $court = (string) Str::uuid();
        $case = (string) Str::uuid();
        $panel = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $place, 'name' => 'Riverton', 'slug' => 'riverton-'.Str::lower(Str::random(6))]);
        DB::table('judiciaries')->insert(['id' => $court, 'jurisdiction_id' => $place, 'court_name' => 'Riverton Court', 'type' => 'appointed', 'status' => 'appointed']);
        $judges = [];
        $seats = [];
        foreach (['ann', 'bo', 'cy'] as $i => $name) {
            $judges[$name] = $this->person(ucfirst($name));
            $seats[$name] = (string) Str::uuid();
            DB::table('judicial_seats')->insert(['id' => $seats[$name], 'judiciary_id' => $court, 'user_id' => $judges[$name]->id, 'seat_number' => $i + 1, 'status' => 'seated']);
        }
        DB::table('cases')->insert(['id' => $case, 'docket_no' => 'case-2027-001', 'judiciary_id' => $court, 'jurisdiction_id' => $place, 'kind' => $kind,
            'title' => 'Hale v. Orchard', 'filed_via_form' => 'F-IND-017', 'status' => $status, 'panel_id' => $panel]);
        DB::table('panels')->insert(['id' => $panel, 'case_id' => $case, 'judiciary_id' => $court, 'size' => 3, 'severity_basis' => 'minor',
            'presiding_judge_seat_id' => $seats['ann'], 'status' => 'seated']);
        foreach (['ann', 'bo', 'cy'] as $name) {
            DB::table('panel_judges')->insert(['id' => (string) Str::uuid(), 'panel_id' => $panel, 'judicial_seat_id' => $seats[$name],
                'user_id' => $judges[$name]->id, 'is_presiding' => $name === 'ann', 'screening_result' => 'cleared', 'status' => 'seated']);
        }

        return [$case, $place, $judges];
    }

    /** An active residency of a person in a place (R-03). */
    protected function resident(User $user, string $place): void
    {
        DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'jurisdiction_id' => $place,
            'days_confirmed' => 30, 'confirmed_at' => now(), 'voting_right_active' => true, 'candidacy_right_active' => true, 'is_active' => true, 'depth' => 0]);
        app(\App\Services\RoleService::class)->flush();
    }

    /** Walks a flow in practice from step $from to step $to by Next, asserting each step reached. */
    protected function walk(string $flow, array $path): void
    {
        for ($i = 0; $i + 1 < count($path); $i++) {
            $this->postJson('/api/flows/'.$flow.'/next?mode=practice', ['from' => $path[$i]])->assertOk()->assertJsonPath('at', $path[$i + 1]);
        }
    }

    protected function answerPractice(string $flow, string $step, array $answer): void
    {
        $this->putJson('/api/flows/'.$flow.'/answer?mode=practice', ['step' => $step, 'answer' => $answer])->assertOk();
    }

    /** The right answers of a flow's check step, from the flow file. */
    protected function rightAnswers(string $flow): array
    {
        $def = app(FlowRegistry::class)->get($flow);
        $check = collect($def['steps'])->firstWhere('kind', 'check');

        return collect($check['questions'])->mapWithKeys(fn ($q) => [$q['id'] => $q['answer']])->all();
    }

    /** Finishes a practice run with its check passed. */
    protected function passCheck(string $flow, string $from): void
    {
        $this->postJson('/api/flows/'.$flow.'/next?mode=practice', ['from' => $from])->assertOk()->assertJsonPath('at', 'check');
        $right = $this->rightAnswers($flow);
        $this->putJson('/api/flows/'.$flow.'/answer?mode=practice', ['step' => 'check', 'answer' => ['values' => $right]])->assertOk()
            ->assertJsonPath('answers.check.right', count($right))->assertJsonPath('answers.check.passed', true);
        $this->postJson('/api/flows/'.$flow.'/next?mode=practice', ['from' => 'check'])->assertOk()->assertJsonPath('finished', true);
        $this->postJson('/api/flows/'.$flow.'/finish?mode=practice')->assertOk()->assertJsonPath('completion.passed', true);
    }
}
