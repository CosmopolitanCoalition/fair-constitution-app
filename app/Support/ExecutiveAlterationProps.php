<?php

namespace App\Support;

use App\Models\ConstituentConsent;
use App\Models\Executive;
use App\Models\User;
use App\Services\Executive\ExecutiveAlterationService;
use Illuminate\Support\Facades\Schema;

/**
 * Lane exec-articles (W-0686): the alteration card of the executive office
 * page. Rows come from ExecutiveAlterationService::forOffice. The action
 * flags only show a button; the engine checks the seat again on filing.
 */
final class ExecutiveAlterationProps
{
    /** @return array<string, mixed> */
    public static function for(?User $user, Executive $executive): array
    {
        $rows = app(ExecutiveAlterationService::class)->forOffice($executive);
        $seats = ViewerSeats::byJurisdiction($user);

        // Pending constituent decisions this viewer can move to a vote.
        $processIds = array_values(array_filter(array_map(
            fn ($row) => ($row['process']['status'] ?? null) === 'open' ? $row['process']['id'] : null,
            $rows
        )));

        $pending = $processIds === [] || $seats === [] || ! Schema::hasTable('constituent_consents') ? collect() : ConstituentConsent::query()
            ->whereIn('process_id', $processIds)
            ->whereIn('jurisdiction_id', array_keys($seats))
            ->where('result', ConstituentConsent::RESULT_PENDING)
            ->whereNull('chamber_vote_id')
            ->get(['process_id', 'jurisdiction_id']);

        foreach ($rows as &$row) {
            $match = $row['process'] !== null ? $pending->firstWhere('process_id', $row['process']['id']) : null;
            $row['open_consent_as'] = $match !== null ? ($seats[(string) $match->jurisdiction_id] ?? null) : null;
        }
        unset($row);

        $sourceJurisdiction = (string) $executive->jurisdiction_id;

        return [
            'rows' => $rows,
            // One open alteration per office (ExecutiveAlterationService::assertNoneOpen).
            'can_propose' => $executive->status === Executive::STATUS_ELECTED
                && isset($seats[$sourceJurisdiction])
                && ! in_array('open', array_column($rows, 'status'), true),
            'propose_url' => '/executives/'.$executive->id.'/alterations',
            'current_type' => $executive->type,
        ];
    }
}
