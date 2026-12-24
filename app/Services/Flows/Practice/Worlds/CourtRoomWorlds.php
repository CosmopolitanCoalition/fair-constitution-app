<?php

namespace App\Services\Flows\Practice\Worlds;

use App\Models\CaseFiling;
use App\Models\CaseParty;
use App\Models\CourtCase;
use App\Models\User;
use App\Models\Verdict;
use App\Services\Judiciary\CaseFilingService;
use App\Services\Judiciary\CaseService;
use App\Services\Judiciary\JuryService;
use App\Services\Matrix\MatrixIdentityProvisioner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane GF6-A: the sample worlds of the court room guides (scenario builders `heard-case`,
 * `jury-case`, `witness-case` and `appeal-case` of Practice\Scenarios). Each one CONTINUES the
 * sample court of `court-hearing` (Worlds\CourtWorld: one sample place, an appointed court of five
 * seats, a civil case at `paneled` with its panel) and then moves the case on with the real case
 * services, the same calls the forms make. Built inside the rehearsal on every practice request
 * and rolled back with it. Nothing here runs outside a rehearsal.
 *
 *   heard-case    the person practising presides (CourtWorld as for `court-hearing`); the hearing
 *                 is open (CaseService::advanceToHearing, docketed as the hearing order docks it).
 *                 The next lawful step is the deliberation order.
 *   jury-case     the first cast judge presides. The case is criminal and entitled to a jury. The
 *                 person practising and the cast `members` are the residents of the sample place,
 *                 and the real draw (JuryService::empanel, F-JDG-002) summons all of them.
 *   witness-case  the first cast judge presides; the hearing is open. The person practising is a
 *                 resident with a chat name (MatrixIdentityProvisioner, as the room makes one).
 *   appeal-case   the first cast judge presides. The person practising is a resident of the place
 *                 and a party to the case (respondent). The panel has decided: the hearing, the
 *                 deliberation and the verdict ran through CaseService (all judges for: liable).
 */
final class CourtRoomWorlds
{
    /**
     * @param  array<string, array{user: User, name: string, acts?: bool}>  $cast
     * @param  array<string, mixed>  $with
     * @return array<string, mixed>
     */
    public function build(string $make, ?User $person, array $cast, array $with): array
    {
        SampleOffices::assertRehearsal();
        if ($person === null) {
            return [];
        }
        $judges = array_values(array_filter((array) ($with['judges'] ?? []), fn ($n) => is_string($n) && isset($cast[$n])));
        $court = ['title' => $with['title'] ?? __('Sample case'), 'court' => $with['court'] ?? __('Sample court')];

        if ($make === 'heard-case') {
            $world = app(CourtWorld::class)->build($person, $cast, $court + ['judges' => $judges]);
            $this->hearing((string) $world['id'], $person);

            return $world;
        }

        // The first cast judge presides; the person practising is not on the bench.
        $presiding = $judges === [] ? null : $cast[array_shift($judges)]['user'];
        if ($presiding === null) {
            return [];
        }
        $world = app(CourtWorld::class)->build($presiding, $cast, $court + ['judges' => $judges]);
        $case = (string) $world['id'];
        $place = (string) $world['jurisdiction_id'];
        $world['presiding_id'] = (string) $presiding->getKey();

        return match ($make) {
            'jury-case' => $this->jury($world, $case, $place, $person, $cast, (array) ($with['members'] ?? [])),
            'witness-case' => $this->witness($world, $case, $place, $person, $presiding),
            'appeal-case' => $this->appeal($world, $case, $place, $person, $presiding),
        };
    }

    /** The hearing opens, as F-JDG-011 opens it (HearingOrder). */
    private function hearing(string $case, User $by): void
    {
        $row = CourtCase::query()->findOrFail($case);
        app(CaseService::class)->advanceToHearing($row);
        app(CaseFilingService::class)->docket($row->refresh(), [
            'filing_form' => 'F-JDG-011', 'filing_kind' => CaseFiling::KIND_ORDER, 'filed_by_user_id' => (string) $by->getKey(),
            'filed_by_role' => 'R-19', 'title' => __('Hearing order: arguments open'), 'enforce_attach_window' => false,
        ]);
    }

    /** An active residency of the person in the sample place (R-03, and the jury pool). */
    private function resident(User $user, string $place): void
    {
        DB::table('residency_confirmations')->insert([
            'id' => (string) Str::uuid(), 'user_id' => (string) $user->getKey(), 'jurisdiction_id' => $place, 'days_confirmed' => 30,
            'confirmed_at' => now(), 'voting_right_active' => true, 'candidacy_right_active' => true, 'is_active' => true,
            'depth' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        SampleOffices::forget($user);
    }

    /** @param  array<string, array{user: User}>  $cast */
    private function jury(array $world, string $case, string $place, User $person, array $cast, array $members): array
    {
        // Accepted as a criminal case with a jury (CaseService::accept sets these two facts).
        DB::table('cases')->where('id', $case)->update(['kind' => CourtCase::KIND_CRIMINAL, 'jury_entitled' => true, 'jury_waived' => false]);
        $pool = [$person];
        foreach ($members as $name) {
            if (is_string($name) && isset($cast[$name])) {
                $pool[] = $cast[$name]['user'];
            }
        }
        foreach ($pool as $user) {
            $this->resident($user, $place);
        }
        // The real draw: every resident of the sample place is summoned (seats = the pool, no alternates).
        $jury = app(JuryService::class)->empanel(CourtCase::query()->findOrFail($case), 'sample-draw', count($pool), 0);
        foreach ($pool as $user) {
            SampleOffices::forget($user);
        }

        // The summons of each drawn person, in the order of the pool (the person first), for the
        // sample judge who clears each juror by script.
        $members = [];
        foreach ($pool as $i => $user) {
            $members['member_'.($i + 1)] = (string) DB::table('jury_members')->where('jury_id', (string) $jury->id)->where('user_id', (string) $user->getKey())->value('id');
        }

        return $world + ['jury_id' => (string) $jury->id, 'jurors' => count($pool)] + $members;
    }

    private function witness(array $world, string $case, string $place, User $person, User $presiding): array
    {
        $this->hearing($case, $presiding);
        $this->resident($person, $place);
        $handle = (string) app(MatrixIdentityProvisioner::class)->ensureFor($person)->matrix_user_id;

        return $world + ['person_handle' => $handle, 'person_id' => (string) $person->getKey()];
    }

    private function appeal(array $world, string $case, string $place, User $person, User $presiding): array
    {
        $this->resident($person, $place);
        DB::table('case_parties')->insert(['id' => (string) Str::uuid(), 'case_id' => $case, 'party_role' => 'respondent', 'party_type' => 'individual',
            'party_user_id' => (string) $person->getKey(), 'status' => CaseParty::STATUS_ACTIVE, 'created_at' => now(), 'updated_at' => now()]);
        $this->hearing($case, $presiding);
        $cases = app(CaseService::class);
        $cases->enterDeliberation(CourtCase::query()->findOrFail($case));
        $size = (int) $world['panel_size'];
        $cases->recordVerdict(CourtCase::query()->findOrFail($case), [
            'decided_by' => Verdict::BY_PANEL, 'outcome' => Verdict::OUTCOME_LIABLE, 'panel_vote_for' => $size, 'panel_vote_against' => 0,
            'summary' => __('Sample finding. The sample fence stands on the neighbour\'s land. The respondent pays for a new fence.'),
        ]);

        return $world;
    }
}
