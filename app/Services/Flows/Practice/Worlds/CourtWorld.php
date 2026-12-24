<?php

namespace App\Services\Flows\Practice\Worlds;

use App\Models\CaseFiling;
use App\Models\CourtCase;
use App\Models\User;
use App\Services\Judiciary\CaseFilingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane GF3-A: the sample court of the practice flow `court-hearing` (scenario builder `court`).
 *
 * One sample place with one appointed court of five seats. The person practising holds seat 1 and
 * presides over the panel of the sample case. The cast members named in `judges` hold the next
 * seats and sit on the panel with them; the other seats are vacant. The cast member named in
 * `advocate` is registered with the court and filed the case. The case is civil and stands at
 * `paneled`: the next lawful step is the hearing order (CaseService::TRANSITIONS).
 *
 * Work row W-0863: with `stage` "filed" the case stands at `filed` with no panel and no court
 * severity. The person accepts it and the real F-JDG-001 draws the panel from the seated judges
 * (PanelService::assignPanel). With three seated judges the panel is all three.
 *
 * The opening docket entry is written by the real docket writer (CaseFilingService::docket). The
 * rows are real rows of the real tables, made inside the rehearsal's rolled-back transaction.
 */
final class CourtWorld
{
    public const SEATS = 5;

    /**
     * @param  array<string, array{user: User, name: string}>  $cast
     * @param  array{title?: string, court?: string, judges?: list<string>, advocate?: string, stage?: string}  $with
     * @return array<string, mixed>
     */
    public function build(?User $holder, array $cast, array $with): array
    {
        SampleOffices::assertRehearsal();
        if ($holder === null) {
            return [];
        }
        $now = now();
        $place = SampleOffices::place(__('Sample town'));
        $court = (string) Str::uuid();
        DB::table('judiciaries')->insert(['id' => $court, 'jurisdiction_id' => $place, 'court_name' => (string) ($with['court'] ?? __('Sample court')),
            'type' => 'appointed', 'min_judges' => self::SEATS, 'judge_count' => self::SEATS, 'term_years' => 10, 'status' => 'appointed',
            'created_at' => $now, 'updated_at' => $now]);

        // The bench: the person practising, then the cast judges. A panel is odd and at least three.
        $bench = ['holder' => $holder];
        foreach ((array) ($with['judges'] ?? []) as $name) {
            if (is_string($name) && isset($cast[$name]) && count($bench) < self::SEATS) {
                $bench[$name] = $cast[$name]['user'];
            }
        }
        if (count($bench) % 2 === 0) {
            array_pop($bench);
        }
        $seats = [];
        $n = 0;
        foreach ($bench as $key => $user) {
            $n++;
            $seats[$key] = (string) Str::uuid();
            DB::table('judicial_seats')->insert(['id' => $seats[$key], 'judiciary_id' => $court, 'user_id' => (string) $user->getKey(), 'seat_number' => $n,
                'status' => 'seated', 'seat_class' => 'committee_nominated', 'term_starts_on' => $now->toDateString(),
                'term_ends_on' => $now->copy()->addYears(10)->toDateString(), 'created_at' => $now, 'updated_at' => $now]);
            // The sample training is for a judge who files: the person practising, and a cast judge with a scripted move.
            if ($key === 'holder' || ($cast[$key]['acts'] ?? true)) {
                SampleOffices::trained($user, 'F-JDG-011');
                SampleOffices::trained($user, 'F-JDG-001');
            }
            SampleOffices::forget($user);
        }
        for ($n++; $n <= self::SEATS; $n++) {
            DB::table('judicial_seats')->insert(['id' => (string) Str::uuid(), 'judiciary_id' => $court, 'seat_number' => $n, 'status' => 'vacant',
                'seat_class' => 'committee_nominated', 'created_at' => $now, 'updated_at' => $now]);
        }

        $advocate = null;
        $advocateUser = is_string($with['advocate'] ?? null) && isset($cast[$with['advocate']]) ? $cast[$with['advocate']]['user'] : null;
        if ($advocateUser !== null) {
            $advocate = (string) Str::uuid();
            DB::table('advocates')->insert(['id' => $advocate, 'user_id' => (string) $advocateUser->getKey(), 'judiciary_id' => $court,
                'jurisdiction_id' => $place, 'status' => 'registered', 'registered_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
            SampleOffices::trained($advocateUser, 'F-ADV-002');
            SampleOffices::forget($advocateUser);
        }

        $case = (string) Str::uuid();
        $panel = (string) Str::uuid();
        $title = (string) ($with['title'] ?? __('Sample case'));
        $filed = ($with['stage'] ?? null) === 'filed';
        DB::table('cases')->insert(['id' => $case, 'docket_no' => 'case-sample-'.Str::lower(Str::random(6)), 'judiciary_id' => $court, 'jurisdiction_id' => $place,
            'kind' => CourtCase::KIND_CIVIL, 'title' => $title, 'statement_of_claim' => __('Sample claim of a sample case. It has no effect.'),
            'claimed_severity' => 'minor', 'court_severity' => $filed ? null : 'minor', 'filed_via_form' => $advocate !== null ? 'F-ADV-001' : 'F-IND-017',
            'filed_by_user_id' => $advocateUser !== null ? (string) $advocateUser->getKey() : null, 'advocate_id' => $advocate,
            'status' => $filed ? CourtCase::STATUS_FILED : CourtCase::STATUS_PANELED, 'accepted_at' => $filed ? null : $now,
            'created_at' => $now, 'updated_at' => $now]);
        if ($filed) {
            $this->docketFiling($case, $advocate, $advocateUser, $title);

            return ['id' => $case, 'judiciary_id' => $court, 'jurisdiction_id' => $place, 'panel_size' => null];
        }
        DB::table('panels')->insert(['id' => $panel, 'case_id' => $case, 'judiciary_id' => $court, 'size' => count($bench), 'severity_basis' => 'minor',
            'presiding_judge_seat_id' => $seats['holder'], 'status' => 'seated', 'created_at' => $now, 'updated_at' => $now]);
        foreach ($bench as $key => $user) {
            DB::table('panel_judges')->insert(['id' => (string) Str::uuid(), 'panel_id' => $panel, 'judicial_seat_id' => $seats[$key],
                'user_id' => (string) $user->getKey(), 'is_presiding' => $key === 'holder', 'screening_result' => 'cleared', 'status' => 'seated',
                'created_at' => $now, 'updated_at' => $now]);
        }
        DB::table('cases')->where('id', $case)->update(['panel_id' => $panel]);
        $this->docketFiling($case, $advocate, $advocateUser, $title);

        return ['id' => $case, 'judiciary_id' => $court, 'jurisdiction_id' => $place, 'panel_size' => count($bench)];
    }

    /** The opening docket entry, by the real docket writer. */
    private function docketFiling(string $case, ?string $advocate, ?User $advocateUser, string $title): void
    {
        app(CaseFilingService::class)->docket(CourtCase::query()->findOrFail($case), [
            'filing_form' => $advocate !== null ? 'F-ADV-001' : 'F-IND-017',
            'filing_kind' => CaseFiling::KIND_CASE_FILING,
            'filed_by_user_id' => $advocateUser !== null ? (string) $advocateUser->getKey() : null,
            'filed_by_role' => $advocate !== null ? 'R-21' : 'R-03',
            'advocate_id' => $advocate,
            'title' => $title,
            'enforce_attach_window' => false,
        ]);
    }
}
