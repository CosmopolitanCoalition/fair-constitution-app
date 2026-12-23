<?php

namespace App\Support;

use App\Models\ConstitutionalChallenge;
use App\Models\ConstitutionalFinding;
use App\Models\JudicialSeat;
use App\Models\Law;
use App\Models\LegislatureMember;
use App\Models\User;
use App\Services\Judiciary\MultiLawFindings;

/**
 * The finding page block for a finding that names several laws (W-0688,
 * court chain lane). It lists every named law with the state of its remedy
 * window and its veto window, and gives the page the hints for the per-law
 * controls. The hints drive a button's enabled state only; the engine decides.
 * Every read is bounded: one finding's rows, one seat check, one membership check.
 */
class FindingLawsPresenter
{
    /** The most laws a judge may pick from when naming several laws. */
    private const LAW_OPTION_LIMIT = 100;

    public function __construct(private readonly MultiLawFindings $multi) {}

    /** @return array<string, mixed> */
    public function forChallenge(?ConstitutionalChallenge $challenge, ?User $viewer): array
    {
        if ($challenge === null) {
            return ['laws' => [], 'options' => [], 'can' => ['recommend' => false, 'override' => false, 'remedy' => false, 'nameSeveral' => false]];
        }

        $finding = $challenge->finding_id !== null
            ? ConstitutionalFinding::query()->find((string) $challenge->finding_id)
            : null;

        $laws = $finding !== null ? $this->multi->lawStates($finding) : [];

        $seated = false;
        $member = false;

        if ($viewer !== null) {
            $seated = JudicialSeat::query()
                ->where('judiciary_id', (string) $challenge->judiciary_id)
                ->where('user_id', (string) $viewer->getKey())
                ->where('status', JudicialSeat::STATUS_SEATED)
                ->exists();

            $law = Law::query()->find((string) $challenge->challenged_law_id);
            $member = $law !== null && $law->legislature_id !== null
                && LegislatureMember::query()
                    ->where('legislature_id', (string) $law->legislature_id)
                    ->where('user_id', (string) $viewer->getKey())
                    ->whereIn('status', LegislatureMember::CURRENT_STATUSES)
                    ->exists();
        }

        $windowOpen = in_array($challenge->status, [
            ConstitutionalChallenge::STATUS_FINDING_ISSUED,
            ConstitutionalChallenge::STATUS_LEGISLATIVE_WINDOW_OPEN,
        ], true);
        $underReview = $challenge->status === ConstitutionalChallenge::STATUS_UNDER_REVIEW;

        return [
            'laws' => $laws,
            // Laws a judge may name in a finding: in force in the challenged law's jurisdiction.
            'options' => $seated && $underReview ? $this->lawOptions($challenge) : [],
            'can' => [
                'nameSeveral' => $seated && $underReview,
                'recommend' => $seated && $windowOpen,
                'override' => $member && $challenge->status === ConstitutionalChallenge::STATUS_LEGISLATIVE_WINDOW_OPEN,
                'remedy' => $seated && $challenge->status === ConstitutionalChallenge::STATUS_LEGISLATIVE_WINDOW_OPEN,
            ],
        ];
    }

    /** @return list<array{id:string, label:string}> */
    private function lawOptions(ConstitutionalChallenge $challenge): array
    {
        $jurisdictionId = Law::query()->whereKey((string) $challenge->challenged_law_id)->value('jurisdiction_id')
            ?? $challenge->jurisdiction_id;

        return Law::query()
            ->where('jurisdiction_id', (string) $jurisdictionId)
            ->whereIn('status', [Law::STATUS_IN_FORCE, Law::STATUS_AMENDED])
            ->orderBy('act_number')
            ->limit(self::LAW_OPTION_LIMIT)
            ->get(['id', 'act_number', 'title'])
            ->map(fn (Law $law) => [
                'id' => (string) $law->id,
                'label' => $law->title !== null ? __('Act :act_number: :title', ['act_number' => $law->act_number, 'title' => $law->title]) : __('Act :act_number', ['act_number' => $law->act_number]),
            ])
            ->values()
            ->all();
    }
}
