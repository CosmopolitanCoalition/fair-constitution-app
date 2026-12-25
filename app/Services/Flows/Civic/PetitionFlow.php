<?php

namespace App\Services\Flows\Civic;

use App\Models\Petition;
use App\Services\Flows\FlowHolder;
use Illuminate\Support\Facades\DB;

/**
 * Lane GF5-A: the read services of the flow `sign-petition` (resources/flows/sign-petition.json).
 * The signature itself is the real form F-IND-010, filed by the flow's act step.
 *
 *   petition.read   (read) the petition: its title and place, its state, the threshold and how the
 *                   code computes it (PetitionService::thresholdCount: the civic population counted
 *                   when the petition was made, times the percent in force then, rounded up), the
 *                   live signatures, and whether the person may sign: an active residency in the
 *                   petition's place is the only gate (PetitionService::sign).
 *   petition.count  (read) the live signatures against the threshold, and what happens next.
 *   petition.board  (read, work row W-0870) after the threshold: the election board's signature
 *                   audit (F-ELB-005) with its counts, the review, and the referendum question with
 *                   its state and the majority it needs.
 *   petition.ballot (write, work row W-0870; a scripted move of the practice world only) the review
 *                   of a place with no seated court (PetitionService::stubConstitutionalReview, the
 *                   code's own path for such a place) queues the referendum question, and the place's
 *                   open election takes it (ReferendumService::attachQueued, the path the election
 *                   lifecycle runs). Refused outside a rehearsal: a real petition goes on by the court's
 *                   real review (F-JDG-008) and the real election clock.
 */
final class PetitionFlow
{
    /** Every catalogue key a line may carry. The lane's tests hold each to the English catalogue. */
    public const KEYS = [
        'pt_none', 'gate_practice', 'pt_name', 'pt_place', 'pt_rule', 'pt_count', 'pt_you_may', 'pt_you_signed', 'pt_you_no_residency',
        'pt_you_closed', 'pt_public', 'pt_revoke', 'pt_n_left', 'pt_n_reached', 'pt_n_audit', 'pt_n_review', 'pt_n_ballot', 'pt_n_closed',
        'pt_status_created', 'pt_status_gathering', 'pt_status_threshold_reached', 'pt_status_signature_audit',
        'pt_status_constitutional_review', 'pt_status_validated', 'pt_status_on_ballot', 'pt_status_adopted', 'pt_status_rejected',
        'pt_status_invalidated',
        // Work row W-0870: the board's signature audit and the referendum after the threshold.
        'pt_b_wait', 'pt_b_audit', 'pt_b_failed', 'pt_b_review', 'pt_b_ref_queued', 'pt_b_ref_open', 'pt_b_ref_none', 'pt_b_ref_threshold_majority',
        'pt_b_ref_threshold_supermajority',
    ];

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        $petition = $this->petition($payload);

        return match ($id) {
            'petition.read' => $this->read($petition, $holder),
            'petition.count' => $this->count($petition, $holder),
            'petition.board' => $this->board($petition),
            'petition.ballot' => $this->ballot($payload),
        };
    }

    private function petition(array $payload): ?Petition
    {
        $subject = (array) ($payload['subject'] ?? []);
        if (isset($subject['kind']) && $subject['kind'] !== 'petition') {
            return null;
        }
        $id = $subject['id'] ?? null;

        return is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) ? Petition::query()->find($id) : null;
    }

    private function signed(Petition $p, FlowHolder $holder): bool
    {
        return DB::table('petition_signatures')->where('petition_id', $p->id)->where('user_id', (string) $holder->userId())
            ->whereNull('revoked_at')->exists();
    }

    private function read(?Petition $p, FlowHolder $holder): array
    {
        $base = ['status' => 'read', 'words' => '', 'who' => ['R-03']];
        if ($p === null) {
            return $base + ['found' => false, 'may_act' => false, 'offer_practice' => true, 'why' => 'none',
                'lines' => [self::line('pt_none'), self::line('gate_practice')]];
        }
        $live = $p->liveSignatureCount();
        $need = (int) $p->threshold_count;
        $lines = [self::line('pt_name', ['title' => (string) $p->title])];
        $place = DB::table('jurisdictions')->where('id', $p->jurisdiction_id)->value('name');
        if ($place !== null) {
            $lines[] = self::line('pt_place', ['place' => (string) $place]);
        }
        $lines[] = self::line('pt_status_'.$p->status);
        $lines[] = self::line('pt_rule', ['need' => $need, 'count' => $need, 'pct' => \App\Support\ReaderLanguage::number((float) $p->threshold_pct, 2, false, true),
            'pop' => (int) $p->population_basis]);
        $lines[] = self::line('pt_count', ['have' => $live, 'need' => $need, 'count' => $need]);
        $open = in_array($p->status, Petition::SIGNABLE_STATUSES, true);
        $resident = DB::table('residency_confirmations')->where('user_id', (string) $holder->userId())
            ->where('jurisdiction_id', (string) $p->jurisdiction_id)->where('is_active', true)->exists();
        $signed = $this->signed($p, $holder);
        $why = null;
        if (! $open) {
            $lines[] = self::line('pt_you_closed');
            $why = 'not_now';
        } elseif ($signed) {
            $lines[] = self::line('pt_you_signed');
            $why = 'not_now';
        } elseif (! $resident) {
            $lines[] = self::line('pt_you_no_residency');
            $lines[] = self::line('gate_practice');
            $why = 'not_now';
        } else {
            $lines[] = self::line('pt_you_may');
        }

        return $base + ['found' => true, 'may_act' => $why === null, 'offer_practice' => ! $resident, 'why' => $why, 'lines' => $lines,
            'meter' => ['have' => $live, 'need' => $need]];
    }

    private function count(?Petition $p, FlowHolder $holder): array
    {
        if ($p === null) {
            return ['status' => 'read', 'words' => '', 'lines' => [self::line('pt_none')]];
        }
        $p->refresh();
        $live = $p->liveSignatureCount();
        $need = (int) $p->threshold_count;
        $lines = [self::line('pt_count', ['have' => $live, 'need' => $need, 'count' => $need])];
        if ($this->signed($p, $holder)) {
            $lines[] = self::line('pt_you_signed');
        }
        if ($p->status === Petition::STATUS_GATHERING) {
            $lines[] = self::line('pt_n_left', ['more' => max(0, $need - $live)]);
        } elseif (in_array($p->status, Petition::SIGNABLE_STATUSES, true)) {
            $lines[] = self::line('pt_n_reached');
            $lines[] = self::line('pt_n_audit');
            $lines[] = self::line('pt_n_review');
            $lines[] = self::line('pt_n_ballot');
        } else {
            $lines[] = self::line('pt_status_'.$p->status);
            $lines[] = self::line('pt_n_closed');
        }
        $lines[] = self::line('pt_public');
        if (in_array($p->status, Petition::SIGNABLE_STATUSES, true)) {
            $lines[] = self::line('pt_revoke');
        }

        return ['status' => 'read', 'words' => '', 'lines' => $lines, 'meter' => ['have' => $live, 'need' => $need]];
    }

    private function board(?Petition $p): array
    {
        if ($p === null) {
            return ['status' => 'read', 'words' => '', 'lines' => [self::line('pt_none')]];
        }
        $p->refresh();
        $lines = [self::line('pt_status_'.$p->status)];
        $audit = is_array($p->audit_result) ? $p->audit_result : (is_string($p->audit_result) ? json_decode($p->audit_result, true) : null);
        if (! is_array($audit)) {
            $lines[] = self::line('pt_b_wait');

            return ['status' => 'read', 'words' => '', 'lines' => $lines, 'audited' => false, 'referendum' => null];
        }
        $lines[] = self::line('pt_b_audit', ['checked' => (int) ($audit['checked'] ?? 0), 'count' => (int) ($audit['checked'] ?? 0), 'valid' => (int) ($audit['valid'] ?? 0),
            'need' => (int) $p->threshold_count]);
        if (empty($audit['passed'])) {
            $lines[] = self::line('pt_b_failed');
        } elseif ($p->status === Petition::STATUS_CONSTITUTIONAL_REVIEW) {
            $lines[] = self::line('pt_b_review');
        }
        $question = $p->referendum_question_id !== null
            ? DB::table('referendum_questions')->where('id', $p->referendum_question_id)->first(['id', 'status', 'threshold', 'election_id']) : null;
        if ($question === null) {
            $lines[] = self::line('pt_b_ref_none');
        } else {
            $lines[] = self::line($question->status === 'queued' ? 'pt_b_ref_queued' : 'pt_b_ref_open');
            $lines[] = self::line('pt_b_ref_threshold_'.($question->threshold === 'supermajority' ? 'supermajority' : 'majority'));
        }

        return ['status' => 'read', 'words' => '', 'lines' => $lines, 'audited' => true, 'audit' => [
            'checked' => (int) ($audit['checked'] ?? 0), 'valid' => (int) ($audit['valid'] ?? 0), 'passed' => ! empty($audit['passed'])],
            'referendum' => $question === null ? null : ['status' => (string) $question->status, 'threshold' => (string) $question->threshold,
                'on_election' => $question->election_id !== null]];
    }

    private function ballot(array $payload): array
    {
        if (! \App\Services\Flows\Practice\Rehearsal::open()) {
            return ['status' => 'refused', 'reason' => __('A real petition goes on to the ballot by the court\'s review and the election calendar.')];
        }
        $p = is_string($payload['petition_id'] ?? null) ? Petition::query()->find($payload['petition_id']) : null;
        if ($p === null) {
            return ['status' => 'refused', 'reason' => __('No petition.')];
        }
        try {
            app(\App\Services\PetitionService::class)->stubConstitutionalReview($p);
        } catch (\App\Domain\Engine\ConstitutionalViolation $e) {
            return ['status' => 'refused', 'reason' => $e->getMessage()];
        }
        $attached = 0;
        $elections = \App\Models\Election::query()->where('jurisdiction_id', (string) $p->jurisdiction_id)
            ->whereIn('status', [\App\Models\Election::STATUS_SCHEDULED, \App\Models\Election::STATUS_APPROVAL_OPEN])->get();
        foreach ($elections as $election) {
            $attached += app(\App\Services\ReferendumService::class)->attachQueued($election);
        }

        return ['status' => 'accepted', 'attached' => $attached];
    }

    /** @return array{key: string, args: object, keys: object} */
    private static function line(string $key, array $args = []): array
    {
        return ChamberVoteGuide::line($key, $args);
    }
}
