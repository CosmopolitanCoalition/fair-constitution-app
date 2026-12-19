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
    ];

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        $petition = $this->petition($payload);

        return match ($id) {
            'petition.read' => $this->read($petition, $holder),
            'petition.count' => $this->count($petition, $holder),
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
        $lines[] = self::line('pt_rule', ['need' => $need, 'pct' => rtrim(rtrim(number_format((float) $p->threshold_pct, 2, '.', ''), '0'), '.'),
            'pop' => (int) $p->population_basis]);
        $lines[] = self::line('pt_count', ['have' => $live, 'need' => $need]);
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
        $lines = [self::line('pt_count', ['have' => $live, 'need' => $need])];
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

    /** @return array{key: string, args: object, keys: object} */
    private static function line(string $key, array $args = []): array
    {
        return ChamberVoteGuide::line($key, $args);
    }
}
