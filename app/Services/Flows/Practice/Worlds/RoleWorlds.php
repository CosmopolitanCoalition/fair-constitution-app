<?php

namespace App\Services\Flows\Practice\Worlds;

use App\Models\LegislatureMember;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/**
 * Lane GF14: the sample worlds of the role flows file-case, budget-act, nominate-judge,
 * department-report and schedule-election (scenario builders `role-court`, `role-budget`,
 * `role-bench`, `role-department`, `role-schedule` of Practice\Scenarios). Each is built inside the
 * rehearsal's rolled-back transaction on every practice request; nothing here runs outside one. The
 * rows are real rows of the real tables, complete as PostgreSQL holds them, and every act on them
 * goes through the real engine and its gates.
 *
 * An id a screen keeps from one request to the next is the same on every request of one person: a
 * name-based UUID of the person and the part (as Worlds\MoreWorlds makes them). Every row of the
 * person practising is in a sample place or a sample body, so no rule of "one per person" meets a
 * row the person holds for real.
 *
 *   role-court       a sample town where the person lives, and its appointed court. No case yet.
 *                    With `judges` the cast judges hold seats of the court; with `members` the town
 *                    has a chamber of those cast members and one law in force that it enacted, which
 *                    a resident may challenge (work row W-0874).
 *   role-budget      a sample town, its legislature of one chamber (the person and the cast
 *                    `members` hold seats), its delegated executive, and its currency (the town is
 *                    the top of its own sample tree, so the currency is the root's).
 *   role-bench       a sample region with an appointed court of five seats. Four seats hold the
 *                    cast `judges`; one seat is vacant and belongs to the sample town below the
 *                    region (constituent nomination). The region's legislature (the cast `council`)
 *                    created the court and consents. The town's legislature holds the person and the
 *                    cast `members`. The cast `residents` live in the region and may be nominated.
 *   role-challenge   the sample court of role-court with the person on its bench, and a challenge of
 *                    the sample law filed by the cast `challenger` (work row W-0886).
 *   role-union       a sample union of two towns with a chamber each, and the person's own town
 *                    outside it (work row W-0888).
 *   role-department  a sample town, its legislature and delegated executive, an operating department
 *                    under a sample charter that reports every six months, and its board of three
 *                    governor seats: the person holds one, two wait. A periodic report is due.
 *   role-schedule    a sample town, its legislature (its term ends in two years), its active election
 *                    board where the person holds a seat, and a general election that is scheduled
 *                    with one race and no dates yet.
 */
final class RoleWorlds
{
    /** The six-month reporting cadence of the sample department. */
    public const REPORT_MONTHS = 6;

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
            'role-court' => $this->court($holder, $key, $cast, $names('judges'), $names('members')),
            'role-budget' => $this->budget($holder, $cast, $names('members'), $key),
            'role-bench' => $this->bench($holder, $cast, $names('members'), $names('judges'), $names('council'), $names('residents'), $key),
            'role-department' => $this->department($holder, $key),
            'role-schedule' => $this->schedule($holder, $key),
            'role-union' => $this->union($holder, $cast, $names('members'), $names('first'), $names('second'), $key),
            'role-challenge' => $this->challenge($holder, $key, $cast, $names('judges'), $names('members'),
                is_string($with['challenger'] ?? null) && isset($cast[$with['challenger']]) ? $cast[$with['challenger']]['user'] : null),
        };
    }

    private function court(User $holder, \Closure $key, array $cast = [], array $judges = [], array $members = []): array
    {
        $now = now();
        $place = $this->place($key('place'), __('Sample town'));
        $this->resident($place, $holder, $key('residency:holder'));
        $court = $key('court');
        DB::table('judiciaries')->insert(['id' => $court, 'jurisdiction_id' => $place, 'court_name' => __('Sample town court'), 'type' => 'appointed',
            'min_judges' => 5, 'judge_count' => 5, 'term_years' => 10, 'status' => 'appointed', 'created_at' => $now, 'updated_at' => $now]);
        $out = ['id' => $court, 'judiciary_id' => $court, 'jurisdiction_id' => $place];

        // Work row W-0874: the bench, the town's chamber and one law in force, for a constitutional challenge.
        // Every judge and member files in the practice (the court's chain and the override vote), so each holds the sample training.
        foreach ($judges as $i => $n) {
            DB::table('judicial_seats')->insert(['id' => $key('seat:'.$n), 'judiciary_id' => $court, 'user_id' => (string) $cast[$n]['user']->getKey(),
                'seat_number' => $i + 1, 'status' => 'seated', 'seat_class' => 'committee_nominated', 'term_starts_on' => $now->toDateString(),
                'term_ends_on' => $now->copy()->addYears(10)->toDateString(), 'created_at' => $now, 'updated_at' => $now]);
            foreach (['F-JDG-001', 'F-JDG-004', 'F-JDG-005'] as $form) {
                SampleOffices::trained($cast[$n]['user'], $form);
            }
            SampleOffices::forget($cast[$n]['user']);
        }
        if ($members !== []) {
            $legislature = $key('legislature:town');
            $this->legislature($legislature, $place, count($members));
            foreach ($members as $i => $n) {
                $this->member($legislature, $cast[$n]['user'], $key('member:town:'.$n), $i + 1, 'F-LEG-035');
                SampleOffices::trained($cast[$n]['user'], 'F-LEG-004');
            }
            $law = $key('law');
            $title = __('Sample act: residents need a permit to speak in the town square');
            DB::table('laws')->insert(['id' => $law, 'jurisdiction_id' => $place, 'legislature_id' => $legislature, 'act_number' => __('Act :number', ['number' => $now->year.'-1']),
                'title' => $title, 'kind' => 'ordinary', 'scale' => json_encode([$place]), 'origin' => 'bill', 'status' => 'in_force',
                'current_version_no' => 1, 'effective_at' => $now, 'enacted_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
            $text = __('Sample text of a sample law. A resident asks the town for a permit before speaking in the town square. It has no effect.');
            DB::table('law_versions')->insert(['id' => $key('law-version'), 'law_id' => $law, 'version_no' => 1, 'text' => $text,
                'text_hash' => hash('sha256', $text), 'source' => 'enactment', 'created_at' => $now]);
            $out += ['legislature_id' => $legislature, 'law_id' => $law];
        }

        return $out;
    }

    /**
     * Work row W-0886: the sample court of `role-court` with the person practising on its bench, and a
     * challenge of the sample law filed by the cast `challenger` through the real form (F-IND-016).
     * The court opened its case (ConstitutionalChallengeService::file opens the hearing case); the
     * challenge is under review and waits for the bench.
     */
    private function challenge(User $holder, \Closure $key, array $cast, array $judges, array $members, ?User $challenger): array
    {
        $now = now();
        $out = $this->court($holder, $key, $cast, $judges, $members);
        DB::table('judicial_seats')->insert(['id' => $key('seat:holder'), 'judiciary_id' => $out['id'], 'user_id' => (string) $holder->getKey(),
            'seat_number' => count($judges) + 1, 'status' => 'seated', 'seat_class' => 'committee_nominated', 'term_starts_on' => $now->toDateString(),
            'term_ends_on' => $now->copy()->addYears(10)->toDateString(), 'created_at' => $now, 'updated_at' => $now]);
        SampleOffices::trained($holder, 'F-JDG-004');
        SampleOffices::forget($holder);
        if ($challenger === null || ! isset($out['law_id'])) {
            return $out;
        }
        $this->resident($out['jurisdiction_id'], $challenger, $key('residency:challenger'));
        $filed = \App\Services\Flows\Civic\CivicFiling::file('F-IND-016', $challenger, [
            'challenged_law_id' => $out['law_id'], 'jurisdiction_id' => $out['jurisdiction_id'],
            'claim_text' => __('Sample claim. The act asks for a permit before a resident speaks in the town square. That limits the freedom of expression of Art. I.'),
            'claimed_basis' => \App\Models\ConstitutionalChallenge::BASIS_CONSTITUTION,
        ]);
        if ($filed['status'] !== 'accepted') {
            throw new \LogicException('The sample challenge was not filed: '.($filed['reason'] ?? ''));
        }

        return $out + ['challenge_id' => (string) DB::table('constitutional_challenges')->where('judiciary_id', $out['id'])
            ->where('filed_by_user_id', (string) $challenger->getKey())->value('id')];
    }

    /**
     * Work row W-0888: a sample union of two towns, each with its own chamber (the cast `first` and
     * `second`), and a third town outside the union whose chamber holds the person and the cast
     * `members`. The third town may ask to join the union (F-LEG-029).
     */
    private function union(User $holder, array $cast, array $members, array $first, array $second, \Closure $key): array
    {
        $union = $this->place($key('union'), __('Sample union'));
        $out = ['id' => $union, 'union_id' => $union];
        foreach (['b' => $first, 'c' => $second] as $tag => $names) {
            $town = $this->place($key('town:'.$tag), __('Sample town :letter', ['letter' => strtoupper($tag)]), $union);
            $chamber = $key('legislature:'.$tag);
            $this->legislature($chamber, $town, count($names));
            foreach ($names as $i => $n) {
                $this->member($chamber, $cast[$n]['user'], $key('member:'.$tag.':'.$n), $i + 1, 'F-LEG-004');
            }
            $out['legislature_'.$tag] = $chamber;
        }
        $town = $this->place($key('town:a'), __('Sample town :letter', ['letter' => 'A']));
        [$legislature, $seats] = $this->chamber($town, $holder, $cast, $members, 'F-LEG-029', $key, 'a');

        return $out + ['jurisdiction_id' => $town, 'legislature_id' => $legislature, 'member_id' => $seats['holder']];
    }

    private function budget(User $holder, array $cast, array $members, \Closure $key): array
    {
        $now = now();
        $place = $this->place($key('place'), __('Sample town'));
        [$legislature] = $this->chamber($place, $holder, $cast, $members, 'F-LEG-004', $key, 'town');
        $executive = $this->executive($place, $legislature, $key);
        $currency = $key('currency');
        DB::table('currencies')->insert(['id' => $currency, 'jurisdiction_id' => $place, 'name' => __('Sample credit'),
            'code' => 'S'.strtoupper(substr(str_replace('-', '', $currency), 0, 7)), 'symbol' => 'SC', 'precision' => 2, 'unit_kind' => 'abstract',
            'created_at' => $now, 'updated_at' => $now]);

        return ['id' => $legislature, 'legislature_id' => $legislature, 'jurisdiction_id' => $place, 'executive_id' => $executive, 'currency_id' => $currency];
    }

    private function bench(User $holder, array $cast, array $members, array $judges, array $council, array $residents, \Closure $key): array
    {
        $now = now();
        $region = $this->place($key('region'), __('Sample region'));
        $town = $this->place($key('town'), __('Sample town'), $region);
        // The region's legislature created the court; it consents to each judge.
        $regionChamber = $key('legislature:region');
        $this->legislature($regionChamber, $region, count($council));
        foreach ($council as $i => $n) {
            $this->member($regionChamber, $cast[$n]['user'], $key('member:region:'.$n), $i + 1, ($cast[$n]['acts'] ?? true) ? 'F-LEG-004' : null);
        }
        [$townChamber, $seats] = $this->chamber($town, $holder, $cast, $members, 'F-LEG-004', $key, 'town');
        // The court of the region: five seats, nominated by its one constituent, the town.
        $court = $key('court');
        DB::table('judiciaries')->insert(['id' => $court, 'jurisdiction_id' => $region, 'court_name' => __('Sample region court'), 'type' => 'appointed',
            'min_judges' => 5, 'judge_count' => 5, 'term_years' => 10, 'status' => 'appointed', 'nomination_mode' => 'constituent',
            'source_legislature_id' => $regionChamber, 'created_at' => $now, 'updated_at' => $now]);
        $vacant = $key('seat:5');
        for ($no = 1; $no <= 5; $no++) {
            $judge = $judges[$no - 1] ?? null;
            $user = $judge !== null && $no < 5 ? $cast[$judge]['user'] : null;
            DB::table('judicial_seats')->insert(['id' => $key('seat:'.$no), 'judiciary_id' => $court, 'user_id' => $user?->getKey(), 'seat_number' => $no,
                'status' => $user !== null ? 'seated' : 'vacant', 'seat_class' => 'constituent_nominated', 'nominating_jurisdiction_id' => $town,
                'term_starts_on' => $user !== null ? $now->toDateString() : null, 'term_ends_on' => $user !== null ? $now->copy()->addYears(10)->toDateString() : null,
                'created_at' => $now, 'updated_at' => $now]);
            if ($user !== null) {
                SampleOffices::forget($user);
            }
        }
        // The people who may be nominated live in the region (an active association in the court's place).
        foreach ($residents as $n) {
            $this->resident($region, $cast[$n]['user'], $key('residency:'.$n));
        }

        // Work row W-0881: the committee path. The town has its own court. The town has no places
        // below it, so its chamber (which created the court) names a committee to nominate the
        // judges (F-LEG-038), and a member of that committee proposes a person in the committee
        // (F-LEG-037). The committee holds the person and the cast `members`; its meeting is open,
        // because a committee vote is cast in an open meeting. The cast `residents` live in the town too.
        $townCourt = $key('court:town');
        DB::table('judiciaries')->insert(['id' => $townCourt, 'jurisdiction_id' => $town, 'court_name' => __('Sample town court'), 'type' => 'appointed',
            'min_judges' => 5, 'judge_count' => 5, 'term_years' => 10, 'status' => 'appointed', 'nomination_mode' => 'committee',
            'source_legislature_id' => $townChamber, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('judicial_seats')->insert(['id' => $key('seat:town:1'), 'judiciary_id' => $townCourt, 'seat_number' => 1, 'status' => 'vacant',
            'seat_class' => 'committee_nominated', 'created_at' => $now, 'updated_at' => $now]);
        $committee = $key('committee');
        DB::table('committees')->insert(['id' => $committee, 'legislature_id' => $townChamber, 'name' => __('Sample committee on the courts'),
            'purpose' => __('A sample committee of a practice run.'), 'seats' => count($seats), 'chair_member_id' => $seats['holder'],
            'status' => 'seated', 'created_at' => $now, 'updated_at' => $now]);
        foreach ($seats as $ref => $memberId) {
            DB::table('committee_seats')->insert(['id' => $key('committee-seat:'.$ref), 'committee_id' => $committee, 'member_id' => $memberId,
                'status' => 'seated', 'seated_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
            SampleOffices::forget($ref === 'holder' ? $holder : $cast[$ref]['user']);
        }
        DB::table('committee_meetings')->insert(['id' => $key('committee-meeting'), 'committee_id' => $committee, 'called_by_member_id' => $seats['holder'],
            'scheduled_for' => $now, 'agenda' => '[]', 'opened_at' => $now, 'status' => 'open', 'created_at' => $now, 'updated_at' => $now]);
        foreach ($residents as $n) {
            $this->resident($town, $cast[$n]['user'], $key('residency:town:'.$n));
        }

        return ['id' => $court, 'judiciary_id' => $court, 'jurisdiction_id' => $town, 'court_place' => $region,
            'legislature_id' => $townChamber, 'member_id' => $seats['holder'], 'seat_id' => $vacant,
            'committee_court' => $townCourt, 'committee_id' => $committee];
    }

    private function department(User $holder, \Closure $key): array
    {
        $now = now();
        $place = $this->place($key('place'), __('Sample town'));
        $legislature = $key('legislature');
        $this->legislature($legislature, $place, 5);
        $executive = $this->executive($place, $legislature, $key);
        $law = $key('charter');
        DB::table('laws')->insert(['id' => $law, 'jurisdiction_id' => $place, 'legislature_id' => $legislature, 'act_number' => __('Act :number', ['number' => $now->year.'-1']),
            'title' => __('Sample charter of the sample parks department'), 'kind' => 'charter', 'scale' => json_encode([$place]), 'origin' => 'bill',
            'status' => 'in_force', 'current_version_no' => 1, 'effective_at' => $now, 'enacted_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        $department = $key('department');
        $board = $key('board');
        DB::table('departments')->insert(['id' => $department, 'jurisdiction_id' => $place, 'executive_id' => $executive, 'kind' => 'other',
            'name' => __('Sample parks department'), 'charter_law_id' => $law, 'reporting_interval_months' => self::REPORT_MONTHS, 'status' => 'operating',
            'created_at' => $now, 'updated_at' => $now]);
        DB::table('boards')->insert(['id' => $board, 'boardable_type' => 'departments', 'boardable_id' => $department, 'owner_seats' => 3,
            'worker_seats' => 0, 'status' => 'forming', 'created_at' => $now, 'updated_at' => $now]);
        for ($no = 1; $no <= 3; $no++) {
            DB::table('board_seats')->insert(['id' => $key('seat:'.$no), 'board_id' => $board, 'seat_class' => 'governor', 'seat_no' => $no,
                'holder_user_id' => $no === 1 ? (string) $holder->getKey() : null, 'status' => $no === 1 ? 'seated' : 'vacant',
                'created_at' => $now, 'updated_at' => $now]);
        }
        DB::table('departments')->where('id', $department)->update(['board_id' => $board]);
        DB::table('department_reports')->insert(['id' => $key('report'), 'department_id' => $department, 'kind' => 'periodic',
            'period_label' => __('Sample first half'), 'due_on' => $now->copy()->addDays(7)->toDateString(), 'recipients' => json_encode(['executive', 'legislature']),
            'status' => 'due', 'created_at' => $now, 'updated_at' => $now]);
        SampleOffices::trained($holder, 'F-BOG-002');
        SampleOffices::forget($holder);

        return ['id' => $department, 'department_id' => $department, 'jurisdiction_id' => $place, 'executive_id' => $executive,
            'legislature_id' => $legislature, 'board_id' => $board];
    }

    private function schedule(User $holder, \Closure $key): array
    {
        $now = now();
        $place = $this->place($key('place'), __('Sample town'));
        $legislature = $key('legislature');
        $this->legislature($legislature, $place, 5, $now->copy()->addYears(2)->toDateString());
        $board = $key('board');
        DB::table('election_boards')->insert(['id' => $board, 'jurisdiction_id' => $place, 'legislature_id' => $legislature, 'is_bootstrap' => false,
            'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('election_board_members')->insert(['id' => $key('board-member'), 'election_board_id' => $board, 'user_id' => (string) $holder->getKey(),
            'status' => 'seated', 'term_starts_on' => $now->toDateString(), 'created_at' => $now, 'updated_at' => $now]);
        SampleOffices::trained($holder, 'F-ELB-001');
        SampleOffices::forget($holder);
        $election = $key('election');
        DB::table('elections')->insert(['id' => $election, 'jurisdiction_id' => $place, 'kind' => 'general', 'voting_method' => 'stv_droop',
            'status' => 'scheduled', 'trigger' => 'scheduled', 'election_board_id' => $board, 'legislature_id' => $legislature,
            'created_at' => $now, 'updated_at' => $now]);
        DB::table('election_races')->insert(['id' => $key('race'), 'election_id' => $election, 'jurisdiction_id' => $place, 'seat_kind' => 'type_a',
            'seats' => 5, 'finalist_count' => 10, 'electorate_type' => 'residents', 'status' => 'scheduled', 'created_at' => $now, 'updated_at' => $now]);

        return ['id' => $board, 'election_board_id' => $board, 'election_id' => $election, 'jurisdiction_id' => $place, 'legislature_id' => $legislature];
    }

    /** A sample place with an id that is the same on every request of the person. */
    private function place(string $id, string $name, ?string $parent = null): string
    {
        DB::table('jurisdictions')->insert(['id' => $id, 'name' => $name, 'slug' => 'practice-'.$id, 'parent_id' => $parent,
            'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** An active residency of the person in the place. */
    private function resident(string $place, User $user, string $id): void
    {
        $now = now();
        DB::table('residency_confirmations')->insert(['id' => $id, 'user_id' => (string) $user->getKey(), 'jurisdiction_id' => $place,
            'days_confirmed' => 30, 'confirmed_at' => $now, 'voting_right_active' => true, 'candidacy_right_active' => true, 'is_active' => true,
            'depth' => 0, 'created_at' => $now, 'updated_at' => $now]);
        SampleOffices::forget($user);
    }

    /** A sample legislature of one chamber with no member yet. */
    private function legislature(string $id, string $place, int $seats, ?string $termEnds = null): void
    {
        DB::table('legislatures')->insert(['id' => $id, 'jurisdiction_id' => $place, 'term_number' => 1, 'status' => 'active',
            'term_starts_on' => now()->toDateString(), 'term_ends_on' => $termEnds, 'total_seats' => max(1, $seats), 'type_a_seats' => max(1, $seats),
            'type_b_seats' => 0, 'quorum_required' => intdiv(max(1, $seats), 2) + 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** One seated member. With a form, the member holds the sample training of its track. */
    private function member(string $legislature, User $user, string $id, int $no, ?string $form): void
    {
        $now = now();
        DB::table('legislature_members')->insert(['id' => $id, 'legislature_id' => $legislature, 'user_id' => (string) $user->getKey(),
            'seat_type' => 'a', 'status' => LegislatureMember::STATUS_SEATED, 'seat_no' => $no, 'seated_on' => $now->toDateString(),
            'seated_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        if ($form !== null) {
            SampleOffices::trained($user, $form);
        }
        SampleOffices::forget($user);
    }

    /**
     * A sample legislature of one chamber: the person and the named cast members, each seated. The
     * person and each cast member with a scripted move hold the sample training of the legislature
     * track (one track gates every legislature form).
     *
     * @return array{string, array<string, string>} the legislature id, and the member id by cast name ("holder" for the person)
     */
    private function chamber(string $place, User $holder, array $cast, array $names, string $form, \Closure $key, string $tag): array
    {
        $legislature = $key('legislature:'.$tag);
        $this->legislature($legislature, $place, 1 + count($names));
        $members = [];
        foreach (['holder' => $holder] + array_combine($names, array_map(fn ($n) => $cast[$n]['user'], $names)) as $ref => $user) {
            $members[$ref] = $key('member:'.$tag.':'.$ref);
            $this->member($legislature, $user, $members[$ref], count($members), $ref === 'holder' || ($cast[$ref]['acts'] ?? true) ? $form : null);
        }

        return [$legislature, $members];
    }

    /** The delegated executive of the place (a budget needs one to administer it; a department answers to it). */
    private function executive(string $place, string $legislature, \Closure $key): string
    {
        $now = now();
        $executive = $key('executive');
        DB::table('executives')->insert(['id' => $executive, 'jurisdiction_id' => $place, 'type' => 'committee', 'term_number' => 1,
            'status' => 'delegated', 'source_legislature_id' => $legislature, 'delegated_member_count' => 5, 'created_at' => $now, 'updated_at' => $now]);

        return $executive;
    }
}
