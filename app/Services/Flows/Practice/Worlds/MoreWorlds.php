<?php

namespace App\Services\Flows\Practice\Worlds;

use App\Models\Committee;
use App\Models\Election;
use App\Models\LegislatureMember;
use App\Models\Petition;
use App\Models\ReferendumQuestion;
use App\Models\User;
use App\Services\Legislature\CommitteeService;
use App\Services\PetitionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

/**
 * Lane GF9: the sample worlds of the flows vote-referendum, start-petition, committee-preferences,
 * emergency-powers and department-governors (scenario builders `more-referendum`, `more-town`,
 * `more-committees`, `more-emergency`, `more-department` of Practice\Scenarios). Each is built inside
 * the rehearsal's rolled-back transaction on every practice request. Nothing here runs outside a
 * rehearsal. The rows are real rows of the real tables; every act on them goes through the real
 * engine and its gates.
 *
 * An id a screen keeps from one request to the next (a place, a committee, a resident named as a
 * nominee) is the same on every request of one person: a name-based UUID of the person and the part.
 * Every row of the person practising is in a sample place or a sample body, so no rule of "one per
 * person" meets a row the person holds for real.
 *
 *   more-referendum  a sample place where the person and the cast `members` live. A sample petition
 *                    of the first member reached the ballot: its question is on a sample election
 *                    whose vote is open now. With `super` ({yes, no}, work row W-0873) a second sample
 *                    question of the place needed a supermajority: its vote is closed, its counted
 *                    result is the sample `yes` and `no`, and the real certification of the
 *                    referendum (ReferendumService::certifyForElection, the two PROTECTED threshold
 *                    functions) decides it. The world writes the counted result and does not count
 *                    sealed ballots: the count of a referendum runs only in the box's tally job.
 *   more-town        a sample place where the person and the cast `members` live. No petition yet.
 *   more-committees  a sample legislature of two chambers. The person and the cast `members` hold
 *                    seats; the last `panel` members sit in the panel chamber (Type B), the rest in
 *                    the district chamber (Type A). `speaker` is the Speaker. Three sample committees
 *                    wait for their members. Each member has a vote share; the person's is the
 *                    lowest, and the first two other district members put the first committee first.
 *                    With `elected` the person is newly certified: elected, not yet seated, so the
 *                    oath (F-LEG-001) seats them (work row W-0877).
 *   more-emergency   a sample place and its legislature of one chamber. The person and the cast
 *                    `members` hold seats. No emergency power is in force.
 *   more-department  a sample place, its legislature (the person and the cast `members` hold seats),
 *                    its executive (the person holds a principal seat), one department under a
 *                    sample charter, and the department's board with three vacant governor seats.
 *                    The cast `residents` live in the place and may be nominated.
 */
final class MoreWorlds
{
    /** The committees of the more-committees world, in the order they were made. @return list<string> */
    public static function committeeNames(): array
    {
        return [__('Sample budget committee'), __('Sample works committee'), __('Sample health committee')];
    }

    /**
     * @param  array<string, array{user: User, name: string, acts?: bool}>  $cast
     * @return array<string, mixed>
     */
    public function build(string $make, ?User $holder, array $cast, array $with): array
    {
        SampleOffices::assertRehearsal();
        if ($holder === null) {
            return [];
        }
        $names = fn (string $key) => array_values(array_filter((array) ($with[$key] ?? []), fn ($n) => is_string($n) && isset($cast[$n])));
        $key = fn (string $part): string => Uuid::uuid5(Uuid::NAMESPACE_URL, 'statecraft-practice:'.$make.':'.$holder->getKey().':'.$part)->toString();

        return match ($make) {
            'more-referendum' => $this->referendum($holder, $cast, $names('members'), $key, (array) ($with['super'] ?? [])),
            'more-town' => $this->town($holder, $cast, $names('members'), $key),
            'more-committees' => $this->committees($holder, $cast, $names('members'), $with, $key),
            'more-emergency' => $this->emergency($holder, $cast, $names('members'), $key),
            'more-department' => $this->department($holder, $cast, $names('members'), $names('residents'), $key),
        };
    }

    private function referendum(User $holder, array $cast, array $names, \Closure $key, array $super = []): array
    {
        $now = now();
        $place = $this->place($key('place'), __('Sample town'));
        $this->residents($place, $holder, $cast, $names, $key);
        $creator = $names[0] ?? null;
        $petition = $key('petition');
        DB::table('petitions')->insert(['id' => $petition, 'creator_user_id' => (string) ($creator !== null ? $cast[$creator]['user']->getKey() : $holder->getKey()),
            'jurisdiction_id' => $place, 'title' => __('Sample question: shall the sample town open a library on Sundays?'),
            'law_text' => __('Sample text of a sample law. The sample library opens on Sundays. It has no effect.'), 'act_type' => 'ordinary',
            'scale' => json_encode([$place]), 'population_basis' => 1 + count($names), 'threshold_pct' => 5.00,
            'threshold_count' => PetitionService::thresholdCount(1 + count($names), 5.00), 'status' => Petition::STATUS_ON_BALLOT,
            'created_at' => $now, 'updated_at' => $now]);
        $election = $key('election');
        DB::table('elections')->insert(['id' => $election, 'jurisdiction_id' => $place, 'kind' => 'general', 'voting_method' => 'stv_droop',
            'status' => Election::STATUS_RANKED_OPEN, 'trigger' => 'scheduled', 'ranked_opens_at' => $now->copy()->subDay(),
            'ranked_closes_at' => $now->copy()->addDay(), 'created_at' => $now, 'updated_at' => $now]);
        // The step that opens a vote makes its ballot key (W-0762).
        app(\App\Domain\Ballots\BallotBox::class)->ensureElectionKey(Election::query()->findOrFail($election));
        $question = $key('question');
        DB::table('referendum_questions')->insert(['id' => $question, 'jurisdiction_id' => $place, 'origin' => ReferendumQuestion::ORIGIN_PETITION,
            'petition_id' => $petition, 'question' => __('Sample question: shall the sample town open a library on Sundays?'),
            'law_text' => __('Sample text of a sample law. The sample library opens on Sundays. It has no effect.'), 'act_type' => 'ordinary',
            'threshold' => ReferendumQuestion::THRESHOLD_MAJORITY, 'election_id' => $election, 'status' => ReferendumQuestion::STATUS_SCHEDULED,
            'created_at' => $now, 'updated_at' => $now]);
        DB::table('petitions')->where('id', $petition)->update(['referendum_question_id' => $question]);
        $out = ['id' => $question, 'question_id' => $question, 'election_id' => $election, 'jurisdiction_id' => $place];

        // Work row W-0873: a supermajority question of the place, voted and counted, that the certification decides.
        if (isset($super['yes'], $super['no'])) {
            $yes = max(0, (int) $super['yes']);
            $no = max(0, (int) $super['no']);
            $closed = $key('super-election');
            DB::table('elections')->insert(['id' => $closed, 'jurisdiction_id' => $place, 'kind' => 'general', 'voting_method' => 'stv_droop',
                'status' => Election::STATUS_TABULATING, 'trigger' => 'scheduled', 'ranked_opens_at' => $now->copy()->subDays(8),
                'ranked_closes_at' => $now->copy()->subDay(), 'created_at' => $now, 'updated_at' => $now]);
            $text = __('Sample question: shall the sample town change its charter to elect its board every three years?');
            $law = __('Sample text of a sample charter change. It has no effect.');
            $superPetition = $key('super-petition');
            DB::table('petitions')->insert(['id' => $superPetition, 'creator_user_id' => (string) $holder->getKey(),
                'jurisdiction_id' => $place, 'title' => $text, 'law_text' => $law, 'act_type' => 'supermajority', 'scale' => json_encode([$place]),
                'population_basis' => 1 + count($names), 'threshold_pct' => 5.00, 'threshold_count' => PetitionService::thresholdCount(1 + count($names), 5.00),
                'status' => Petition::STATUS_ON_BALLOT, 'created_at' => $now, 'updated_at' => $now]);
            $superQuestion = $key('super-question');
            DB::table('referendum_questions')->insert(['id' => $superQuestion, 'jurisdiction_id' => $place, 'origin' => ReferendumQuestion::ORIGIN_PETITION,
                'petition_id' => $superPetition, 'question' => $text, 'law_text' => $law, 'act_type' => 'supermajority',
                'threshold' => ReferendumQuestion::THRESHOLD_SUPERMAJORITY, 'election_id' => $closed, 'status' => ReferendumQuestion::STATUS_VOTED,
                'yes_count' => $yes, 'no_count' => $no, 'eligible_population' => 1 + count($names), 'created_at' => $now, 'updated_at' => $now]);
            DB::table('petitions')->where('id', $superPetition)->update(['referendum_question_id' => $superQuestion]);
            app(\App\Services\ReferendumService::class)->certifyForElection(Election::query()->findOrFail($closed), null);
            $out['super_question_id'] = $superQuestion;
        }

        return $out;
    }

    private function town(User $holder, array $cast, array $names, \Closure $key): array
    {
        $place = $this->place($key('place'), __('Sample town'));
        $this->residents($place, $holder, $cast, $names, $key);

        return ['id' => $place, 'jurisdiction_id' => $place];
    }

    private function committees(User $holder, array $cast, array $names, array $with, \Closure $key): array
    {
        $now = now();
        $place = $this->place($key('place'), __('Sample town'));
        $panel = max(0, min(count($names), (int) ($with['panel'] ?? 0)));
        $districtNames = array_slice($names, 0, count($names) - $panel);
        $panelNames = array_slice($names, count($names) - $panel);
        $legislature = $key('legislature');
        $seats = 1 + count($names);
        DB::table('legislatures')->insert(['id' => $legislature, 'jurisdiction_id' => $place, 'term_number' => 1, 'status' => 'active',
            'total_seats' => $seats, 'type_a_seats' => 1 + count($districtNames), 'type_b_seats' => count($panelNames),
            'quorum_required' => intdiv($seats, 2) + 1, 'created_at' => $now, 'updated_at' => $now]);
        // The vote shares (normalized, as the count writes them): the person's is the lowest.
        $members = [];
        $speaker = is_string($with['speaker'] ?? null) && isset($cast[$with['speaker']]) ? (string) $with['speaker'] : null;
        $people = ['holder' => [$holder, 'a', 0.9]];
        foreach ($districtNames as $i => $n) {
            $people[$n] = [$cast[$n]['user'], 'a', 1.3 - $i * 0.1];
        }
        foreach ($panelNames as $i => $n) {
            $people[$n] = [$cast[$n]['user'], 'b', 1.1 - $i * 0.1];
        }
        foreach ($people as $ref => [$user, $type, $share]) {
            $id = $key('member:'.$ref);
            $elected = $ref === 'holder' && ($with['elected'] ?? false) === true;
            DB::table('legislature_members')->insert(['id' => $id, 'legislature_id' => $legislature, 'user_id' => (string) $user->getKey(),
                'seat_type' => $type, 'status' => $elected ? LegislatureMember::STATUS_ELECTED : LegislatureMember::STATUS_SEATED,
                'seat_no' => count($members) + 1, 'vote_share_norm' => $share, 'is_speaker' => $ref === $speaker, 'seated_on' => $now->toDateString(),
                'seated_at' => $elected ? null : $now, 'created_at' => $now, 'updated_at' => $now]);
            $members[$ref] = $id;
            if ($ref === 'holder') {
                SampleOffices::trained($user, 'F-LEG-010');
            } elseif ($ref === $speaker) {
                SampleOffices::trained($user, 'F-SPK-005');
            }
            SampleOffices::forget($user);
        }
        if ($speaker !== null) {
            DB::table('legislatures')->where('id', $legislature)->update(['speaker_id' => $members[$speaker]]);
        }
        // Three committees of two seats, made in this order. Each holds its split of the two sides.
        $a = 1 + count($districtNames);
        $b = count($panelNames);
        $split = CommitteeService::kindSplit(2, $a, $b);
        $committees = [];
        foreach (self::committeeNames() as $i => $name) {
            $id = $key('committee:'.$i);
            DB::table('committees')->insert(['id' => $id, 'legislature_id' => $legislature, 'name' => $name,
                'purpose' => __('A sample committee of a practice run.'), 'seats' => 2,
                'type_a_seats' => $b === 0 ? null : $split['type_a'], 'type_b_seats' => $b === 0 ? null : $split['type_b'],
                'status' => Committee::STATUS_CREATED, 'created_at' => $now->copy()->addSeconds($i), 'updated_at' => $now]
                + ($b === 0 ? [] : CommitteeService::splitBasisColumns($a, $b)));
            $committees[] = $id;
        }
        // The first two other district members put the first committee first.
        foreach (array_slice($districtNames, 0, 2) as $n) {
            DB::table('committee_preferences')->insert(['id' => $key('preference:'.$n), 'legislature_id' => $legislature, 'member_id' => $members[$n],
                'rankings' => json_encode($committees), 'submitted_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        }

        return ['id' => $legislature, 'jurisdiction_id' => $place, 'member_id' => $members['holder'], 'committees' => $committees];
    }

    private function emergency(User $holder, array $cast, array $names, \Closure $key): array
    {
        $place = $this->place($key('place'), __('Sample town'));
        [$legislature, $members] = $this->chamber($place, $holder, $cast, $names, 'F-LEG-024', $key);

        return ['id' => $legislature, 'jurisdiction_id' => $place, 'member_id' => $members['holder']];
    }

    private function department(User $holder, array $cast, array $names, array $residents, \Closure $key): array
    {
        $now = now();
        $place = $this->place($key('place'), __('Sample town'));
        [$legislature, $members] = $this->chamber($place, $holder, $cast, $names, 'F-LEG-004', $key);
        $this->residents($place, null, $cast, $residents, $key);
        $executive = $key('executive');
        DB::table('executives')->insert(['id' => $executive, 'jurisdiction_id' => $place, 'type' => 'committee', 'term_number' => 1,
            'status' => 'delegated', 'source_legislature_id' => $legislature, 'delegated_member_count' => 5, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('executive_members')->insert(['id' => $key('principal'), 'executive_id' => $executive, 'user_id' => (string) $holder->getKey(),
            'role' => 'principal', 'rank' => 0, 'joined_at' => $now->toDateString(), 'selection' => 'delegated_proportional', 'status' => 'seated',
            'created_at' => $now, 'updated_at' => $now]);
        SampleOffices::trained($holder, 'F-EXE-001');
        SampleOffices::forget($holder);
        $law = $key('charter');
        DB::table('laws')->insert(['id' => $law, 'jurisdiction_id' => $place, 'legislature_id' => $legislature, 'act_number' => __('Act :number', ['number' => $now->year.'-1']),
            'title' => __('Sample charter of the sample parks department'), 'kind' => 'charter', 'scale' => json_encode([$place]), 'origin' => 'bill',
            'status' => 'in_force', 'current_version_no' => 1, 'effective_at' => $now, 'enacted_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        $department = $key('department');
        $board = $key('board');
        DB::table('departments')->insert(['id' => $department, 'jurisdiction_id' => $place, 'executive_id' => $executive, 'kind' => 'other',
            'name' => __('Sample parks department'), 'charter_law_id' => $law, 'status' => 'oversight_assigned', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('boards')->insert(['id' => $board, 'boardable_type' => 'departments', 'boardable_id' => $department, 'owner_seats' => 3,
            'worker_seats' => 0, 'status' => 'forming', 'created_at' => $now, 'updated_at' => $now]);
        for ($no = 1; $no <= 3; $no++) {
            DB::table('board_seats')->insert(['id' => $key('seat:'.$no), 'board_id' => $board, 'seat_class' => 'governor', 'seat_no' => $no,
                'status' => 'vacant', 'created_at' => $now, 'updated_at' => $now]);
        }
        DB::table('departments')->where('id', $department)->update(['board_id' => $board]);

        return ['id' => $department, 'department_id' => $department, 'jurisdiction_id' => $place, 'legislature_id' => $legislature,
            'executive_id' => $executive, 'board_id' => $board];
    }

    /** A sample place with an id that is the same on every request of the person. */
    private function place(string $id, string $name): string
    {
        DB::table('jurisdictions')->insert(['id' => $id, 'name' => $name, 'slug' => 'practice-'.$id, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** An active residency in the place for the person (when given) and each named cast member. */
    private function residents(string $place, ?User $holder, array $cast, array $names, \Closure $key): void
    {
        $now = now();
        $people = ($holder !== null ? ['holder' => $holder] : []) + array_combine($names, array_map(fn ($n) => $cast[$n]['user'], $names));
        foreach ($people as $ref => $user) {
            DB::table('residency_confirmations')->insert(['id' => $key('residency:'.$ref), 'user_id' => (string) $user->getKey(),
                'jurisdiction_id' => $place, 'days_confirmed' => 30, 'confirmed_at' => $now, 'voting_right_active' => true,
                'candidacy_right_active' => true, 'is_active' => true, 'depth' => 0, 'created_at' => $now, 'updated_at' => $now]);
            SampleOffices::forget($user);
        }
    }

    /**
     * A sample legislature of one chamber: the person and the named cast members, each seated. The
     * person and each cast member with a scripted move hold the sample training of the legislature
     * track (one track gates every legislature form).
     *
     * @return array{string, array<string, string>} the legislature id, and the member id by cast name ("holder" for the person)
     */
    private function chamber(string $place, User $holder, array $cast, array $names, string $form, \Closure $key): array
    {
        $now = now();
        $legislature = $key('legislature');
        $seats = 1 + count($names);
        DB::table('legislatures')->insert(['id' => $legislature, 'jurisdiction_id' => $place, 'term_number' => 1, 'status' => 'active',
            'total_seats' => $seats, 'type_a_seats' => $seats, 'type_b_seats' => 0, 'quorum_required' => intdiv($seats, 2) + 1,
            'created_at' => $now, 'updated_at' => $now]);
        $members = [];
        foreach (['holder' => $holder] + array_combine($names, array_map(fn ($n) => $cast[$n]['user'], $names)) as $ref => $user) {
            $id = $key('member:'.$ref);
            DB::table('legislature_members')->insert(['id' => $id, 'legislature_id' => $legislature, 'user_id' => (string) $user->getKey(),
                'seat_type' => 'a', 'status' => LegislatureMember::STATUS_SEATED, 'seat_no' => count($members) + 1,
                'seated_on' => $now->toDateString(), 'seated_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
            $members[$ref] = $id;
            if ($ref === 'holder' || ($cast[$ref]['acts'] ?? true)) {
                SampleOffices::trained($user, $form);
            }
            SampleOffices::forget($user);
        }

        return [$legislature, $members];
    }
}
