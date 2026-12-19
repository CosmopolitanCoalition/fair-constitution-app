<?php

namespace App\Services\Flows\Civic;

use App\Models\ChamberVote;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use Illuminate\Support\Facades\DB;

/**
 * Lane B1 (operator ruling floor-vote-closing, 2026-12-19): the practice move "the closing time
 * passed". A practice run has no hours to wait, so this move sets the closing time of the SAMPLE
 * vote to a moment ago, and then the sample Speaker closes the vote by the real act (F-SPK-012),
 * with every gate of the engine. It runs only inside a rehearsal (one transaction that always
 * rolls back). Outside a rehearsal it changes nothing and says so.
 */
final class ChamberClosing
{
    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        if (! Rehearsal::open()) {
            return ['status' => 'refused', 'reason' => __('This step is part of a practice only.')];
        }
        $voteId = $payload['vote_id'] ?? null;
        $vote = is_string($voteId) && preg_match('/^[0-9a-f-]{36}$/i', $voteId) ? ChamberVote::query()->find($voteId) : null;
        if ($vote !== null && $vote->status === ChamberVote::STATUS_OPEN) {
            DB::table('chamber_votes')->where('id', $vote->id)->update(['closes_at' => now()->subMinute()]);
        }

        return CivicFiling::file('F-SPK-012', $holder->user, ['vote_id' => $vote?->id]);
    }
}
