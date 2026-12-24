<?php

namespace App\Services\Flows\Practice\Worlds;

use App\Models\Bill;
use App\Models\LegislatureMember;
use App\Models\LegislatureSession;
use App\Models\User;
use App\Services\BillService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane GF3-A: the sample chamber of the practice flow `chamber-vote` (scenario builder `chamber`).
 *
 * One sample place with one legislature of one chamber. The person practising holds a seat. The
 * cast members named in `members` hold the other seats; the one named in `speaker` is the Speaker.
 * Two sessions are open, each with one sample bill on the floor:
 *
 *   session 1   every member is marked present. The vote on `bill` (vote_id) can pass or fail on
 *               the count of yes votes.
 *   session 2   the members named in `absent` are not marked present. In the practice too few
 *               members vote on `short_bill` (short_vote_id) before its closing time, and the vote
 *               closes without quorum. A member who votes is present: presence of a vote is the
 *               members who voted, and the members marked present in the session who did not
 *               (ChamberVoteService::presenceFor, operator ruling vote-counts-as-present).
 *
 * Work row W-0862: with `split_b`, a second sample legislature of TWO chambers. The person practising
 * and the cast named in `split_a` hold district seats (Type A); the cast named in `split_b` hold
 * panel seats (Type B). One bill (`split_bill`, split_vote_id) is on its floor. Each chamber is a lane
 * of the vote and passes on its own (ChamberVoteService::lanePlan, voteOutcome). In the practice
 * chamber A adopts and chamber B votes no, so the act fails.
 *
 * The floor votes are opened by the real path (BillService::moveToFloor, ChamberVoteService::open),
 * so their lanes and thresholds are the engine's own. The rows are real rows of the real tables,
 * made inside the rehearsal's rolled-back transaction.
 */
final class ChamberWorld
{
    /**
     * @param  array<string, array{user: User, name: string}>  $cast
     * @param  array{bill?: string, short_bill?: string, members?: list<string>, speaker?: string, absent?: list<string>, split_bill?: string, split_a?: list<string>, split_b?: list<string>}  $with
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
        $legislature = (string) Str::uuid();
        $names = array_values(array_filter((array) ($with['members'] ?? []), fn ($n) => is_string($n) && isset($cast[$n])));
        $seats = 1 + count($names);
        DB::table('legislatures')->insert(['id' => $legislature, 'jurisdiction_id' => $place, 'term_number' => 1, 'status' => 'active',
            'total_seats' => $seats, 'type_a_seats' => $seats, 'type_b_seats' => 0, 'quorum_required' => intdiv($seats, 2) + 1,
            'created_at' => $now, 'updated_at' => $now]);

        $members = [];
        $seat = function (string $key, User $user) use (&$members, $legislature, $now, $cast) {
            $id = (string) Str::uuid();
            DB::table('legislature_members')->insert(['id' => $id, 'legislature_id' => $legislature, 'user_id' => (string) $user->getKey(),
                'seat_type' => 'a', 'status' => LegislatureMember::STATUS_SEATED, 'seat_no' => count($members) + 1,
                'seated_on' => $now->toDateString(), 'seated_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
            $members[$key] = $id;
            // The sample training is for a member who votes: the person practising, and a cast member with a scripted move.
            if ($key === 'holder' || ($cast[$key]['acts'] ?? true)) {
                SampleOffices::trained($user, 'F-LEG-004');
            }
            SampleOffices::forget($user);
        };
        $seat('holder', $holder);
        foreach ($names as $name) {
            $seat($name, $cast[$name]['user']);
        }
        $speaker = is_string($with['speaker'] ?? null) && isset($members[$with['speaker']]) ? $with['speaker'] : null;
        if ($speaker !== null) {
            DB::table('legislatures')->where('id', $legislature)->update(['speaker_id' => $members[$speaker]]);
            DB::table('legislature_members')->where('id', $members[$speaker])->update(['is_speaker' => true]);
        }

        $absent = array_values(array_intersect((array) ($with['absent'] ?? []), $names));
        $sponsor = $members[$names[0] ?? 'holder'];
        $vote = $this->floorVote($legislature, $place, $members, [], $sponsor, 1, (string) ($with['bill'] ?? __('Sample bill')));
        $short = $this->floorVote($legislature, $place, $members, $absent, $sponsor, 2, (string) ($with['short_bill'] ?? __('Sample second bill')));

        $out = ['id' => $legislature, 'jurisdiction_id' => $place, 'vote_id' => $vote, 'short_vote_id' => $short,
            'serving' => $seats, 'member_id' => $members['holder']];
        $known = fn (string $key) => array_values(array_filter((array) ($with[$key] ?? []), fn ($n) => is_string($n) && isset($cast[$n])));
        if ($known('split_b') !== []) {
            // A place holds one legislature: the two-chamber sample has its own sample place.
            $out['split_vote_id'] = $this->splitVote($holder, $cast, SampleOffices::place(__('Sample county')), $known('split_a'), $known('split_b'), (string) ($with['split_bill'] ?? __('Sample third bill')));
        }

        return $out;
    }

    /**
     * Work row W-0862: a sample legislature of two chambers and the floor vote of one bill. The
     * holder and $a hold Type A seats, $b hold Type B seats. No Speaker: every member may vote.
     *
     * @param  array<string, array{user: User, name: string}>  $cast
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    private function splitVote(User $holder, array $cast, string $place, array $a, array $b, string $title): string
    {
        $now = now();
        $legislature = (string) Str::uuid();
        $typeA = 1 + count($a);
        $typeB = count($b);
        DB::table('legislatures')->insert(['id' => $legislature, 'jurisdiction_id' => $place, 'term_number' => 1, 'status' => 'active',
            'total_seats' => $typeA + $typeB, 'type_a_seats' => $typeA, 'type_b_seats' => $typeB,
            'quorum_required' => intdiv($typeA + $typeB, 2) + 1, 'created_at' => $now, 'updated_at' => $now]);
        $members = [];
        $seats = array_merge([['holder', $holder, 'a']], array_map(fn ($n) => [$n, $cast[$n]['user'], 'a'], $a),
            array_map(fn ($n) => [$n, $cast[$n]['user'], 'b'], $b));
        foreach ($seats as [$key, $user, $kind]) {
            $id = (string) Str::uuid();
            DB::table('legislature_members')->insert(['id' => $id, 'legislature_id' => $legislature, 'user_id' => (string) $user->getKey(),
                'seat_type' => $kind, 'status' => LegislatureMember::STATUS_SEATED, 'seat_no' => count($members) + 1,
                'seated_on' => $now->toDateString(), 'seated_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
            $members[$key] = $id;
            SampleOffices::trained($user, 'F-LEG-004');
            SampleOffices::forget($user);
        }

        return $this->floorVote($legislature, $place, $members, [], $members[$a[0] ?? 'holder'], 1, $title);
    }

    /** One open session with its attendance, one bill, and the bill's floor vote opened by the real path. */
    private function floorVote(string $legislature, string $place, array $members, array $absent, string $sponsor, int $no, string $title): string
    {
        $now = now();
        $serving = count($members);
        $session = (string) Str::uuid();
        DB::table('legislature_sessions')->insert(['id' => $session, 'legislature_id' => $legislature, 'session_no' => $no, 'status' => LegislatureSession::STATUS_OPEN,
            'scheduled_for' => $now, 'opened_at' => $now, 'serving_at_open' => $serving, 'quorum_required' => intdiv($serving, 2) + 1,
            'agenda' => '[]', 'created_at' => $now, 'updated_at' => $now]);
        foreach ($members as $key => $memberId) {
            DB::table('session_attendance')->insert(['id' => (string) Str::uuid(), 'session_id' => $session, 'member_id' => $memberId,
                'status' => in_array($key, $absent, true) ? 'absent' : 'present', 'recorded_via_form' => 'F-LEG-002', 'recorded_at' => $now]);
        }

        $bill = (string) Str::uuid();
        DB::table('bills')->insert(['id' => $bill, 'legislature_id' => $legislature, 'jurisdiction_id' => $place, 'sponsor_member_id' => $sponsor,
            'title' => $title, 'act_type' => Bill::TYPE_ORDINARY, 'scale' => json_encode([$place]), 'status' => Bill::STATUS_INTRODUCED,
            'current_version_no' => 1, 'introduced_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('bill_versions')->insert(['id' => (string) Str::uuid(), 'bill_id' => $bill, 'version_no' => 1,
            'law_text' => __('Sample text of a sample bill. It has no effect.'), 'changed_by_member_id' => $sponsor,
            'change_kind' => 'introduction', 'created_at' => $now]);

        $vote = app(BillService::class)->moveToFloor(
            Bill::query()->findOrFail($bill),
            LegislatureSession::query()->findOrFail($session),
            LegislatureMember::query()->findOrFail($sponsor),
        );

        return (string) $vote->id;
    }
}
