<?php

namespace App\Http\Controllers\Organizations;

use App\Http\Controllers\Controller;
use App\Services\Organizations\OrgMemberCard;
use App\Services\Organizations\OrgMemberLevels;
use App\Services\Organizations\OrgMemberReport;
use App\Services\Organizations\OrgSeatGroups;
use App\Services\Sites\SiteRefused;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-1045: the levels of membership of an organization, a member list from a CSV file, and the
 * offers a person answers. Officers (the agent or a person with the membership task) manage the
 * levels and import lists. Each person answers only their own offers.
 *
 * Wave W (W-1095 to W-1101): seats one member holds for others, the membership card, the badge, the
 * lock and the cost text of a level, the report over time, and the reason of a member who leaves.
 */
class OrgMemberLevelsController extends Controller
{
    public function __construct(private readonly OrgMemberLevels $levels) {}

    public function index(Request $r, string $organization): JsonResponse
    {
        if (! $this->levels->mayManage($r->user(), $organization)) {
            return response()->json(['message' => __('You do not manage the members of that organization.')], 403);
        }

        return response()->json(['levels' => $this->levels->levels($organization)]);
    }

    public function store(Request $r, string $organization): JsonResponse
    {
        $d = $r->validate(['name' => 'required|string|max:60']);

        return $this->act(fn () => ['id' => $this->levels->addLevel($r->user(), $organization, $d['name']), 'levels' => $this->levels->levels($organization)]);
    }

    /** A member list as a CSV file: one line per person, the first line names the columns. */
    public function import(Request $r, string $organization): JsonResponse
    {
        $r->validate(['file' => 'required|file|max:20480']);

        return $this->act(fn () => $this->levels->importCsv($r->user(), $organization, (string) $r->file('file')->getRealPath()));
    }

    public function offers(Request $r): JsonResponse
    {
        return response()->json(['offers' => $this->levels->offersFor($r->user())]);
    }

    public function accept(Request $r, string $offer): JsonResponse
    {
        return $this->act(fn () => ['membership_id' => $this->levels->accept($r->user(), $offer), 'offers' => $this->levels->offersFor($r->user())]);
    }

    public function decline(Request $r, string $offer): JsonResponse
    {
        return $this->act(function () use ($r, $offer) {
            $this->levels->decline($r->user(), $offer);

            return ['offers' => $this->levels->offersFor($r->user())];
        });
    }

    /** W-1099: what a person who wants to join reads: each level with its cost text, its badge and its lock. */
    public function joinLevels(Request $r, string $organization): JsonResponse
    {
        return response()->json(['levels' => $this->levels->levelFacts($organization)]);
    }

    /** W-1097 to W-1099: an officer changes the lock, the cost text or the badge of a level. */
    public function update(Request $r, string $organization, string $level): JsonResponse
    {
        $d = $r->validate(['locked' => 'sometimes|boolean', 'cost_text' => 'sometimes|nullable|string|max:'.OrgMemberLevels::MAX_COST_TEXT, 'badge' => 'sometimes|nullable|string|max:16']);

        return $this->act(function () use ($r, $organization, $level, $d) {
            $this->levels->saveLevel($r->user(), $organization, $level, $d);

            return ['levels' => $this->levels->levelFacts($organization)];
        });
    }

    /** W-1098: an officer moves a member to a level. */
    public function memberLevel(Request $r, string $organization, string $user): JsonResponse
    {
        $d = $r->validate(['level_id' => 'present|nullable|uuid']);

        return $this->act(function () use ($r, $organization, $user, $d) {
            $this->levels->setMemberLevel($r->user(), $organization, $user, $d['level_id']);

            return ['ok' => true];
        });
    }

    /** W-1096: the membership card of the person who is signed in. No card after the membership ends. */
    public function card(Request $r, string $organization, OrgMemberCard $cards): JsonResponse
    {
        $card = $cards->card($r->user(), $organization);

        return $card === null ? response()->json(['message' => __('You have no membership card in that organization.')], 404) : response()->json(['card' => $card]);
    }

    /** W-1101: the member leaves, with a reason in their own words when they want. */
    public function leave(Request $r, string $organization): JsonResponse
    {
        $d = $r->validate(['note' => 'nullable|string|max:'.OrgMemberLevels::MAX_LEAVE_NOTE]);

        return $this->act(function () use ($r, $organization, $d) {
            $this->levels->leave($r->user(), $organization, $d['note'] ?? null);

            return ['ok' => true];
        });
    }

    /** W-1101: an officer reads the reasons members wrote. */
    public function leaveNotes(Request $r, string $organization): JsonResponse
    {
        return $this->act(fn () => ['notes' => $this->levels->leaveNotes($r->user(), $organization)]);
    }

    /** W-1100: joined, left and present for each month and level, for an officer. */
    public function report(Request $r, string $organization, OrgMemberReport $report): JsonResponse
    {
        if (! $this->levels->mayManage($r->user(), $organization)) {
            return response()->json(['message' => __('You do not manage the members of that organization.')], 403);
        }
        $d = $r->validate(['months' => 'nullable|integer|min:1|max:'.OrgMemberReport::MAX_MONTHS]);

        return response()->json($report->report($organization, (int) ($d['months'] ?? 12)));
    }

    /** W-1095: the seats this member holds for others. */
    public function seats(Request $r, string $organization, OrgSeatGroups $seats): JsonResponse
    {
        return response()->json(['group' => $seats->mine($r->user(), $organization), 'dues_factor' => $seats->duesFactor((string) $r->user()->getKey(), $organization)]);
    }

    public function openSeats(Request $r, string $organization, OrgSeatGroups $seats): JsonResponse
    {
        $d = $r->validate(['seats' => 'required|integer|min:1|max:'.OrgSeatGroups::MAX_SEATS, 'level_id' => 'nullable|uuid']);

        return $this->act(function () use ($r, $organization, $seats, $d) {
            $seats->open($r->user(), $organization, (int) $d['seats'], $d['level_id'] ?? null);

            return ['group' => $seats->mine($r->user(), $organization)];
        });
    }

    public function giveSeat(Request $r, string $organization, OrgSeatGroups $seats): JsonResponse
    {
        $d = $r->validate(['email' => 'required|string|max:254']);

        return $this->act(function () use ($r, $organization, $seats, $d) {
            $id = $seats->give($r->user(), $organization, $d['email']);

            return ['seat_id' => $id, 'group' => $seats->mine($r->user(), $organization)];
        });
    }

    public function takeSeat(Request $r, string $organization, string $seat, OrgSeatGroups $seats): JsonResponse
    {
        return $this->act(function () use ($r, $organization, $seat, $seats) {
            $seats->takeBack($r->user(), $organization, $seat);

            return ['group' => $seats->mine($r->user(), $organization)];
        });
    }

    private function act(callable $fn): JsonResponse
    {
        try {
            return response()->json($fn());
        } catch (SiteRefused $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
