<?php

namespace App\Services\Flows\Offers;

use App\Models\LegislatureMember;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Work row W-0866: the open work of each office of a person, for the office cards of the
 * community home (SpacesController::community).
 *
 * One kind of work now: a floor vote that is open in a legislature where the person holds a current
 * seat and has not cast yet (the same fact as OfferFacts::openVote, the `open-vote` offer of the
 * chamber-vote flow). It belongs to the office R-09 (legislator). Each row names the bill or the
 * motion and opens the chamber-vote flow on that vote, at the step where the member chooses the
 * vote (`value`, the first step of the vote chapter). The rows are read now and never stored.
 */
final class OfficeWork
{
    /** The rows one office card shows at most. */
    public const LIMIT = 5;

    /** The step of chamber-vote where a member chooses the vote. */
    public const CAST_STEP = 'value';

    /**
     * @return array<string, list<array{kind: string, vote_id: string, title: ?string, votable: string, place: ?string, href: string}>>
     *     rows by office id
     */
    public function for(?User $user): array
    {
        if ($user === null || ! OfferFacts::has('chamber_votes') || ! OfferFacts::has('legislature_members')) {
            return [];
        }
        $uid = (string) $user->getKey();
        $rows = rescue(fn () => DB::table('chamber_votes as v')
            ->join('legislature_members as m', 'm.legislature_id', '=', 'v.legislature_id')
            ->leftJoin('legislatures as l', 'l.id', '=', 'v.legislature_id')
            ->leftJoin('jurisdictions as j', 'j.id', '=', 'l.jurisdiction_id')
            ->leftJoin('bills as b', function ($join) {
                $join->on('b.id', '=', 'v.votable_id')->where('v.votable_type', '=', 'bill');
            })
            ->where('m.user_id', $uid)->whereIn('m.status', LegislatureMember::CURRENT_STATUSES)->whereNull('m.deleted_at')
            ->where('v.body_type', 'legislature')->where('v.status', 'open')
            ->whereNotExists(fn ($q) => $q->from('vote_casts as c')->whereColumn('c.vote_id', 'v.id')->whereColumn('c.member_id', 'm.id'))
            ->orderByDesc('v.opened_at')->orderBy('v.id')->limit(self::LIMIT)
            ->get(['v.id', 'v.votable_type', 'b.title', 'j.name as place']), collect(), false);
        if ($rows->isEmpty()) {
            return [];
        }

        return ['R-09' => $rows->map(fn ($v) => [
            'kind' => 'open-vote',
            'vote_id' => strtolower((string) $v->id),
            'title' => is_string($v->title) && trim($v->title) !== '' ? trim($v->title) : null,
            'votable' => (string) $v->votable_type,
            'place' => is_string($v->place) ? $v->place : null,
            'href' => self::castHref((string) $v->id),
        ])->values()->all()];
    }

    /** The chamber-vote flow on one vote, opened at the step where the member chooses the vote. */
    public static function castHref(string $voteId): string
    {
        return '/flows/chamber-vote?subject='.rawurlencode('vote:'.strtolower($voteId)).'&at='.self::CAST_STEP;
    }
}
