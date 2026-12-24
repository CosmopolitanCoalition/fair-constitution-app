<?php

namespace App\Services\Flows\Practice\Worlds;

use App\Models\Bill;
use App\Models\Committee;
use App\Models\LegislatureMember;
use App\Models\Petition;
use App\Models\User;
use App\Services\BillService;
use App\Services\PetitionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane GF5-A: the sample worlds of the flows speaker-session, committee-meeting and sign-petition
 * (scenario builders `leg-session`, `leg-committee`, `leg-petition` of Practice\Scenarios). Each is
 * built inside the rehearsal's rolled-back transaction on every practice request. Nothing here runs
 * outside a rehearsal. The rows are real rows of the real tables; the acts on them go through the
 * real engine and its gates.
 *
 *   leg-session    a sample place and its legislature of one chamber. The person practising holds
 *                  a seat and is the Speaker; the cast members named in `members` hold the other
 *                  seats. No session is open: the Speaker calls the first one.
 *   leg-committee  a sample place, its legislature, and one seated committee named `name`. The
 *                  person practising holds a seat and chairs the committee; the cast members named
 *                  in `members` hold the other seats of the chamber and of the committee. One sample
 *                  bill (`bill`) is before the committee, and its committee vote is open (opened by
 *                  the real path, BillService::openCommitteeVote).
 *   leg-petition   a sample place where the person practising and the cast members named in
 *                  `members` are residents, and one petition (`title`) gathering signatures. The
 *                  threshold is the engine's own math (PetitionService::thresholdCount) over the
 *                  sample `population` at the default 5 percent. Every member but the last one has
 *                  signed already; the last one signs by script after the person. With `board`
 *                  (work row W-0870) the place has an active election board where that cast member
 *                  holds a seat, and a general election taking candidacies, which carries a
 *                  referendum question once one is queued.
 */
final class LegislatureWorlds
{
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
        $names = array_values(array_filter((array) ($with['members'] ?? []), fn ($n) => is_string($n) && isset($cast[$n])));

        return match ($make) {
            'leg-session' => $this->session($holder, $cast, $names),
            'leg-sitting' => $this->sitting($holder, $cast, $names, (string) ($with['seat'] ?? 'member')),
            'leg-committee' => $this->committee($holder, $cast, $names, $with),
            'leg-petition' => $this->petition($holder, $cast, $names, $with),
        };
    }

    private function session(User $holder, array $cast, array $names): array
    {
        $place = SampleOffices::place(__('Sample town'));
        [$legislature, $members] = $this->chamber($place, $holder, $cast, $names, 'F-SPK-001');
        DB::table('legislatures')->where('id', $legislature)->update(['speaker_id' => $members['holder']]);
        DB::table('legislature_members')->where('id', $members['holder'])->update(['is_speaker' => true]);
        SampleOffices::forget($holder);

        return ['id' => $legislature, 'jurisdiction_id' => $place, 'serving' => count($members), 'member_id' => $members['holder']];
    }

    /**
     * Work rows W-0889, W-0890: a sample chamber with an open sitting. The first cast member is the
     * Speaker and opens the sitting through the real form. The person practising is a member
     * (`seat` member) or staff of the administrative office of the chamber (`seat` clerk).
     */
    private function sitting(User $holder, array $cast, array $names, string $seat): array
    {
        if ($names === []) {
            return [];
        }
        $now = now();
        $place = SampleOffices::place(__('Sample town'));
        $speaker = $cast[$names[0]]['user'];
        $others = array_slice($names, 1);
        $all = $cast;
        if ($seat !== 'clerk') {
            $all['the-person'] = ['user' => $holder, 'name' => ''];
            $others[] = 'the-person';
        }
        [$legislature, $members] = $this->chamber($place, $speaker, $all, $others, 'F-SPK-001');
        DB::table('legislatures')->where('id', $legislature)->update(['speaker_id' => $members['holder']]);
        DB::table('legislature_members')->where('id', $members['holder'])->update(['is_speaker' => true]);
        if ($seat === 'clerk') {
            $office = (string) Str::uuid();
            DB::table('admin_offices')->insert(['id' => $office, 'legislature_id' => $legislature, 'status' => 'staffed',
                'created_at' => $now, 'updated_at' => $now]);
            DB::table('appointments')->insert(['id' => (string) Str::uuid(), 'appointable_type' => 'admin_offices', 'appointable_id' => $office,
                'nominee_user_id' => (string) $holder->getKey(), 'status' => 'seated', 'created_at' => $now, 'updated_at' => $now]);
        }
        SampleOffices::forget($holder);
        $opened = app(\App\Services\Flows\Civic\SpeakerSessionFlow::class)->run('speaker.open',
            \App\Services\Flows\FlowHolder::person($speaker), ['legislature_id' => $legislature]);

        return ['id' => $legislature, 'jurisdiction_id' => $place, 'serving' => count($members), 'opened' => ($opened['status'] ?? null) === 'accepted',
            'member_id' => $members['the-person'] ?? null];
    }

    private function committee(User $holder, array $cast, array $names, array $with): array
    {
        $now = now();
        $place = SampleOffices::place(__('Sample town'));
        [$legislature, $members] = $this->chamber($place, $holder, $cast, $names, 'F-CHR-001');
        $committee = (string) Str::uuid();
        DB::table('committees')->insert(['id' => $committee, 'legislature_id' => $legislature,
            'name' => (string) ($with['name'] ?? __('Sample committee')), 'purpose' => __('A sample committee of a practice run.'),
            'seats' => count($members), 'chair_member_id' => $members['holder'], 'status' => Committee::STATUS_SEATED,
            'created_at' => $now, 'updated_at' => $now]);
        foreach ($members as $memberId) {
            DB::table('committee_seats')->insert(['id' => (string) Str::uuid(), 'committee_id' => $committee, 'member_id' => $memberId,
                'status' => 'seated', 'seated_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        }
        SampleOffices::forget($holder);
        foreach ($names as $name) {
            SampleOffices::forget($cast[$name]['user']);
        }

        $bill = (string) Str::uuid();
        $sponsor = $members[$names[0] ?? 'holder'];
        DB::table('bills')->insert(['id' => $bill, 'legislature_id' => $legislature, 'jurisdiction_id' => $place, 'sponsor_member_id' => $sponsor,
            'title' => (string) ($with['bill'] ?? __('Sample bill')), 'act_type' => Bill::TYPE_ORDINARY, 'scale' => json_encode([$place]),
            'status' => Bill::STATUS_IN_COMMITTEE, 'committee_id' => $committee, 'current_version_no' => 1, 'introduced_at' => $now,
            'created_at' => $now, 'updated_at' => $now]);
        DB::table('bill_versions')->insert(['id' => (string) Str::uuid(), 'bill_id' => $bill, 'version_no' => 1,
            'law_text' => __('Sample text of a sample bill. It has no effect.'), 'changed_by_member_id' => $sponsor,
            'change_kind' => 'introduction', 'created_at' => $now]);
        $vote = app(BillService::class)->openCommitteeVote(Bill::query()->findOrFail($bill), $committee,
            LegislatureMember::query()->findOrFail($members['holder']));

        return ['id' => $committee, 'legislature_id' => $legislature, 'jurisdiction_id' => $place, 'bill_id' => $bill,
            'vote_id' => (string) $vote->id, 'member_id' => $members['holder']];
    }

    private function petition(User $holder, array $cast, array $names, array $with): array
    {
        $now = now();
        $place = SampleOffices::place(__('Sample town'));
        $residency = [];
        foreach (['holder' => $holder] + array_combine($names, array_map(fn ($n) => $cast[$n]['user'], $names)) as $key => $user) {
            $residency[$key] = (string) Str::uuid();
            DB::table('residency_confirmations')->insert(['id' => $residency[$key], 'user_id' => (string) $user->getKey(),
                'jurisdiction_id' => $place, 'days_confirmed' => 30, 'confirmed_at' => $now, 'voting_right_active' => true,
                'candidacy_right_active' => true, 'is_active' => true, 'depth' => 0, 'created_at' => $now, 'updated_at' => $now]);
            SampleOffices::forget($user);
        }
        $population = max(1, (int) ($with['population'] ?? 100));
        $pct = 5.00;
        $petition = (string) Str::uuid();
        $creator = $names[0] ?? null;
        DB::table('petitions')->insert(['id' => $petition, 'creator_user_id' => (string) ($creator !== null ? $cast[$creator]['user']->getKey() : $holder->getKey()),
            'jurisdiction_id' => $place, 'title' => (string) ($with['title'] ?? __('Sample petition')),
            'law_text' => __('Sample text of a sample petition. It has no effect.'), 'act_type' => 'ordinary', 'scale' => json_encode([$place]),
            'population_basis' => $population, 'threshold_pct' => $pct, 'threshold_count' => PetitionService::thresholdCount($population, $pct),
            'status' => Petition::STATUS_GATHERING, 'created_at' => $now, 'updated_at' => $now]);
        // Every member but the last has signed: the last one signs by script after the person.
        foreach (array_slice($names, 0, max(0, count($names) - 1)) as $name) {
            DB::table('petition_signatures')->insert(['id' => (string) Str::uuid(), 'petition_id' => $petition,
                'user_id' => (string) $cast[$name]['user']->getKey(), 'association_id' => $residency[$name], 'signed_at' => $now]);
        }

        // Work row W-0870: the election board of the place and its next election. The cast member
        // named in `board` holds a seat; the board audits the signatures (F-ELB-005) after the
        // threshold, and the next general election carries the referendum question.
        $board = is_string($with['board'] ?? null) && isset($cast[$with['board']]) ? $cast[$with['board']]['user'] : null;
        $out = ['id' => $petition, 'jurisdiction_id' => $place];
        if ($board !== null) {
            $boardId = (string) Str::uuid();
            DB::table('election_boards')->insert(['id' => $boardId, 'jurisdiction_id' => $place, 'is_bootstrap' => false,
                'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
            DB::table('election_board_members')->insert(['id' => (string) Str::uuid(), 'election_board_id' => $boardId,
                'user_id' => (string) $board->getKey(), 'status' => 'seated', 'term_starts_on' => $now->toDateString(),
                'created_at' => $now, 'updated_at' => $now]);
            SampleOffices::trained($board, 'F-ELB-005');
            SampleOffices::forget($board);
            $election = (string) Str::uuid();
            DB::table('elections')->insert(['id' => $election, 'jurisdiction_id' => $place, 'kind' => 'general', 'voting_method' => 'stv_droop',
                'status' => \App\Models\Election::STATUS_APPROVAL_OPEN, 'trigger' => 'scheduled', 'election_board_id' => $boardId,
                'approval_opens_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
            $out += ['board_id' => $boardId, 'election_id' => $election];
        }

        return $out;
    }

    /**
     * One sample legislature of one chamber: the person practising and the named cast members, each
     * seated. The person and each cast member with a scripted move hold the sample training of the
     * legislature track (one track gates every form of these flows).
     *
     * @return array{string, array<string, string>} the legislature id, and the member id by cast name ("holder" for the person)
     */
    private function chamber(string $place, User $holder, array $cast, array $names, string $form): array
    {
        $now = now();
        $legislature = (string) Str::uuid();
        $seats = 1 + count($names);
        DB::table('legislatures')->insert(['id' => $legislature, 'jurisdiction_id' => $place, 'term_number' => 1, 'status' => 'active',
            'total_seats' => $seats, 'type_a_seats' => $seats, 'type_b_seats' => 0, 'quorum_required' => intdiv($seats, 2) + 1,
            'created_at' => $now, 'updated_at' => $now]);
        $members = [];
        foreach (['holder' => $holder] + array_combine($names, array_map(fn ($n) => $cast[$n]['user'], $names)) as $key => $user) {
            $id = (string) Str::uuid();
            DB::table('legislature_members')->insert(['id' => $id, 'legislature_id' => $legislature, 'user_id' => (string) $user->getKey(),
                'seat_type' => 'a', 'status' => LegislatureMember::STATUS_SEATED, 'seat_no' => count($members) + 1,
                'seated_on' => $now->toDateString(), 'seated_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
            $members[$key] = $id;
            if ($key === 'holder' || ($cast[$key]['acts'] ?? true)) {
                SampleOffices::trained($user, $form);
            }
            SampleOffices::forget($user);
        }

        return [$legislature, $members];
    }
}
