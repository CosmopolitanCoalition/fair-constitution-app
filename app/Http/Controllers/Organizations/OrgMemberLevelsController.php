<?php

namespace App\Http\Controllers\Organizations;

use App\Http\Controllers\Controller;
use App\Services\Credentials\AssetOwners;
use App\Services\Node\BoxAddress;
use App\Services\Organizations\OrgDues;
use App\Services\Organizations\OrgMemberCard;
use App\Services\Organizations\OrgMemberLevels;
use App\Services\Organizations\OrgMemberReport;
use App\Services\Organizations\OrgReferrals;
use App\Services\Organizations\OrgSeatGroups;
use App\Services\Payments\Money;
use App\Services\Payments\PaymentAccounts;
use App\Services\Payments\PaymentButtons;
use App\Services\Payments\Providers\PaymentProviders;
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

    /** W-1104: the members with their level, for the officer who moves one to another level. */
    public function levelMembers(Request $r, string $organization): JsonResponse
    {
        $d = $r->validate(['q' => 'nullable|string|max:80']);

        return $this->act(fn () => $this->levels->levelMembers($r->user(), $organization, (string) ($d['q'] ?? '')) + ['levels' => $this->levels->levelFacts($organization)]);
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

    /** W-1104: the price of each level as this person pays it, and their own dues. */
    public function dues(Request $r, string $organization, OrgDues $dues): JsonResponse
    {
        return response()->json(['prices' => (object) $dues->prices($organization, (string) $r->user()->getKey()), 'mine' => $dues->mine($r->user(), $organization)]);
    }

    /** W-1104: a member pays their dues. The answer is the address of the provider's own page. */
    public function payDues(Request $r, string $organization, OrgDues $dues): JsonResponse
    {
        $d = $r->validate(['level_id' => 'nullable|uuid', 'amount' => 'nullable|string|max:12']);

        return $this->act(fn () => ['url' => $dues->pay($r->user(), $organization, $d['level_id'] ?? null, $d['amount'] ?? null)]);
    }

    /** W-1104: a member stops the repeat payment of their dues. The time that is paid stays paid. */
    public function stopDues(Request $r, string $organization, OrgDues $dues): JsonResponse
    {
        return $this->act(function () use ($r, $organization, $dues) {
            $dues->stop($r->user(), $organization);

            return ['mine' => $dues->mine($r->user(), $organization)];
        });
    }

    /** W-1104: the prices of the levels and the connected providers, for the people who set the prices. */
    public function levelPrices(Request $r, string $organization, PaymentButtons $buttons, PaymentAccounts $accounts, AssetOwners $owners): JsonResponse
    {
        if (! $owners->manages($r->user(), 'organization', $organization, 'spending')) {
            return response()->json(['message' => __('Only a person who acts for the money of the organization sets a price.')], 403);
        }
        $names = array_column(PaymentProviders::forms(), null, 'id');

        return response()->json([
            'prices' => (object) $buttons->levelPriceForms($organization),
            'providers' => array_map(fn (array $a) => ['id' => $a['provider'], 'name' => $names[$a['provider']]['name'], 'recurring' => $names[$a['provider']]['recurring']], $accounts->forOwner('organization', $organization)),
            'currencies' => Money::CURRENCIES, 'intervals' => PaymentButtons::INTERVALS,
            'problems' => app(\App\Services\Payments\PaymentSubscriptions::class)->problems($organization),
        ]);
    }

    /** W-1104: set the price of a level: fixed or chosen by the member, and by place. */
    public function savePrice(Request $r, string $organization, string $level, OrgDues $dues, PaymentButtons $buttons): JsonResponse
    {
        $d = $r->validate([
            'provider' => 'required|string|max:16', 'currency' => 'required|string|size:3', 'interval' => 'required|string|max:8', 'amount' => 'nullable|string|max:12',
            'minimum' => 'nullable|string|max:12', 'suggested' => 'nullable|array|max:'.PaymentButtons::MAX_SUGGESTED, 'suggested.*' => 'nullable|string|max:12',
            'places' => 'nullable|array|max:'.PaymentButtons::MAX_PLACES, 'places.*.id' => 'required|uuid', 'places.*.amount' => 'required|string|max:12',
        ]);

        return $this->act(function () use ($r, $organization, $level, $d, $dues, $buttons) {
            $dues->setPrice($r->user(), $organization, $level, $d);

            return ['prices' => (object) $buttons->levelPriceForms($organization)];
        });
    }

    public function clearPrice(Request $r, string $organization, string $level, OrgDues $dues, PaymentButtons $buttons): JsonResponse
    {
        return $this->act(function () use ($r, $organization, $level, $dues, $buttons) {
            $dues->clearPrice($r->user(), $organization, $level);

            return ['prices' => (object) $buttons->levelPriceForms($organization)];
        });
    }

    /** W-1105: the link of the member who is signed in, and the people who joined by it. */
    public function myLink(Request $r, string $organization, OrgReferrals $referrals): JsonResponse
    {
        return response()->json($this->linkView($referrals->mine($r->user(), $organization), $r));
    }

    public function makeMyLink(Request $r, string $organization, OrgReferrals $referrals): JsonResponse
    {
        return $this->act(function () use ($r, $organization, $referrals) {
            $referrals->make($r->user(), $organization);

            return $this->linkView($referrals->mine($r->user(), $organization), $r);
        });
    }

    private function linkView(array $mine, Request $r): array
    {
        return ['on' => $mine['on'], 'url' => $mine['link'] !== null ? BoxAddress::link('/i/'.$mine['link']->handle, $r) : null, 'joined' => $mine['joined'], 'paid' => $mine['paid']];
    }

    /** W-1105: an officer reads which members brought people, and switches the links on or off. */
    public function referrals(Request $r, string $organization, OrgReferrals $referrals): JsonResponse
    {
        return $this->act(fn () => $referrals->forOfficer($r->user(), $organization));
    }

    public function allowLinks(Request $r, string $organization, OrgReferrals $referrals): JsonResponse
    {
        $d = $r->validate(['on' => 'required|boolean']);

        return $this->act(function () use ($r, $organization, $referrals, $d) {
            $referrals->allow($r->user(), $organization, (bool) $d['on']);

            return $referrals->forOfficer($r->user(), $organization);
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
