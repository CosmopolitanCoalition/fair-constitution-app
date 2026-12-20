<?php

namespace App\Http\Controllers\Organizations;

use App\Http\Controllers\Controller;
use App\Services\Organizations\OrgMemberLevels;
use App\Services\Sites\SiteRefused;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-1045: the levels of membership of an organization, a member list from a CSV file, and the
 * offers a person answers. Officers (the agent or a person with the membership task) manage the
 * levels and import lists. Each person answers only their own offers.
 */
class OrgMemberLevelsController extends Controller
{
    public function __construct(private readonly OrgMemberLevels $levels) {}

    public function index(Request $r, string $organization): JsonResponse
    {
        if (! $this->levels->mayManage($r->user(), $organization)) {
            return response()->json(['message' => 'You do not manage the members of that organization.'], 403);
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

    private function act(callable $fn): JsonResponse
    {
        try {
            return response()->json($fn());
        } catch (SiteRefused $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
