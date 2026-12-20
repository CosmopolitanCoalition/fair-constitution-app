<?php

namespace Tests\Feature\Concerns;

use App\Models\Bill;
use App\Models\ChamberVote;
use App\Models\LegislatureMember;
use App\Models\LegislatureSession;
use App\Models\User;
use App\Services\BillService;
use App\Services\RoleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A chamber of five and a committee of it, for the tests of the vote rulings. The class that uses
 * it also uses CivicFlowFixture (person()) and boots the tables named in ChamberVoteRulingsTest.
 */
trait ChamberFixture
{
    /**
     * A seated committee of the chamber with one bill before it and its committee vote open.
     *
     * @param  list<string>  $seats  the members who sit on it; the first chairs it
     * @return array{string, ChamberVote}
     */
    protected function committee(ChamberVote $floor, array $members, array $seats): array
    {
        $now = now();
        $committee = (string) Str::uuid();
        DB::table('committees')->insert(['id' => $committee, 'legislature_id' => $floor->legislature_id, 'name' => 'Parks', 'purpose' => 'Parks.',
            'seats' => count($seats), 'chair_member_id' => $members[$seats[0]]->id, 'status' => 'seated', 'created_at' => $now, 'updated_at' => $now]);
        foreach ($seats as $name) {
            DB::table('committee_seats')->insert(['id' => (string) Str::uuid(), 'committee_id' => $committee, 'member_id' => $members[$name]->id,
                'status' => 'seated', 'seated_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        }
        $bill = (string) Str::uuid();
        DB::table('bills')->insert(['id' => $bill, 'legislature_id' => $floor->legislature_id, 'jurisdiction_id' => $floor->jurisdiction_id,
            'sponsor_member_id' => $members[$seats[0]]->id, 'title' => 'Park Benches Act', 'act_type' => 'ordinary',
            'scale' => json_encode([(string) $floor->jurisdiction_id]), 'status' => 'in_committee', 'committee_id' => $committee]);
        DB::table('bill_versions')->insert(['id' => (string) Str::uuid(), 'bill_id' => $bill, 'version_no' => 1, 'law_text' => 'Benches.',
            'change_kind' => 'introduction']);
        $vote = app(BillService::class)->openCommitteeVote(Bill::query()->findOrFail($bill), $committee, $members[$seats[0]]);
        app(RoleService::class)->flush();

        return [$committee, $vote];
    }

    /**
     * A chamber of five with one bill on the floor of an open sitting.
     *
     * @param  list<string>  $present  the members marked present by F-LEG-002
     * @return array{ChamberVote, array<string, LegislatureMember>, string}
     */
    protected function chamber(array $present, ?string $speaker = null): array
    {
        $now = now();
        $place = (string) Str::uuid();
        $legislature = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $place, 'name' => 'Riverton', 'slug' => 'riverton-'.Str::random(6)]);
        DB::table('legislatures')->insert(['id' => $legislature, 'jurisdiction_id' => $place, 'status' => 'active']);
        $members = [];
        foreach (['ann', 'bo', 'cy', 'di', 'eve'] as $i => $name) {
            $user = $this->person(ucfirst($name));
            $id = (string) Str::uuid();
            DB::table('legislature_members')->insert(['id' => $id, 'legislature_id' => $legislature, 'user_id' => $user->id,
                'seat_type' => 'a', 'status' => 'seated', 'seat_no' => $i + 1]);
            $members[$name] = LegislatureMember::query()->findOrFail($id);
        }
        if ($speaker !== null) {
            DB::table('legislatures')->where('id', $legislature)->update(['speaker_id' => $members[$speaker]->id]);
        }
        $session = (string) Str::uuid();
        DB::table('legislature_sessions')->insert(['id' => $session, 'legislature_id' => $legislature, 'session_no' => 1, 'status' => 'open',
            'opened_at' => $now, 'serving_at_open' => 5, 'quorum_required' => 3, 'agenda' => '[]']);
        foreach ($members as $name => $member) {
            DB::table('session_attendance')->insert(['id' => (string) Str::uuid(), 'session_id' => $session, 'member_id' => $member->id,
                'status' => in_array($name, $present, true) ? 'present' : 'absent',
                'recorded_via_form' => in_array($name, $present, true) ? 'F-LEG-002' : 'system']);
        }
        $bill = (string) Str::uuid();
        DB::table('bills')->insert(['id' => $bill, 'legislature_id' => $legislature, 'jurisdiction_id' => $place, 'sponsor_member_id' => $members['ann']->id,
            'title' => 'Clean Water Act', 'act_type' => 'ordinary', 'scale' => json_encode([$place]), 'status' => 'introduced']);
        DB::table('bill_versions')->insert(['id' => (string) Str::uuid(), 'bill_id' => $bill, 'version_no' => 1, 'law_text' => 'Water is kept clean.',
            'change_kind' => 'introduction']);
        $vote = app(BillService::class)->moveToFloor(Bill::query()->findOrFail($bill), LegislatureSession::query()->findOrFail($session),
            $members['ann']);

        return [$vote, $members, $session];
    }

    protected function userOf(LegislatureMember $member): User
    {
        return User::query()->findOrFail($member->user_id);
    }
}
