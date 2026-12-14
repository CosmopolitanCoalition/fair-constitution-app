<?php

namespace App\Services\PublicFinance;

use App\Domain\Engine\EngineResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane public-finance (W-0703): one row per public finance money movement.
 *
 * The row joins three records of the same movement: the ledger entry group (where the money
 * moved), the form that moved it, and the audit sequence number of that filing. The ledger
 * stays the only place money lives; this row holds no balance.
 *
 * A tax payment or refund is marked private. Only the filer and the treasury officers read it.
 */
class PublicFinanceEvents
{
    public function record(
        string $jurisdictionId,
        string $currencyId,
        string $kind,
        string $groupType,
        string $groupId,
        string $subjectType,
        string $subjectId,
        string $amount,
        string $entryGroup,
        string $formId,
        bool $private = false,
    ): string {
        $id = (string) Str::uuid();

        DB::table('public_finance_events')->insert([
            'id'              => $id,
            'jurisdiction_id' => $jurisdictionId,
            'currency_id'     => $currencyId,
            'kind'            => $kind,
            'group_type'      => $groupType,
            'group_id'        => $groupId,
            'subject_type'    => $subjectType,
            'subject_id'      => $subjectId,
            'amount'          => $amount,
            'entry_group'     => $entryGroup,
            'form_id'         => $formId,
            'private'         => $private,
            'created_at'      => now(),
        ]);

        return $id;
    }

    /**
     * After the engine sealed a filing, write its audit sequence number onto the movements the
     * filing made. The handler lists them under `finance_event_ids` in what it recorded.
     */
    public function stamp(EngineResult $result): void
    {
        $ids = array_values(array_filter((array) ($result->recorded['finance_event_ids'] ?? []), 'is_string'));
        $seq = $result->entry->seq ?? null;

        if ($ids === [] || $seq === null) {
            return;
        }

        DB::table('public_finance_events')->whereIn('id', $ids)->update(['audit_seq' => (int) $seq]);
    }
}
