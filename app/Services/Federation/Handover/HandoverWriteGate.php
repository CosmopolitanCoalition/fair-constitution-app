<?php

namespace App\Services\Federation\Handover;

use App\Domain\Engine\ConstitutionalViolation;
use App\Services\ConstitutionalValidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane authority-handover (W-0690): this node takes no changes for a place it is handing over or
 * has handed over.
 *
 * The ConstitutionalEngine asks this gate before it validates a filing. The gate finds the place
 * a filing names (jurisdiction_id, or the legislature, executive or court that belongs to one)
 * and refuses the filing with a plain sentence that names the other node:
 *
 *   sending    the handover passed and the transfer is on its way. Every filing for the place or
 *              a place inside it waits until the other node confirms or the operator undoes it.
 *   confirmed  the other node holds the place. Filings by a person are refused and sent to that
 *              node. Filings by the system (the clocks) are not refused here, so a clock tick does
 *              not write a refusal into the audit chain each minute.
 *
 * Ballots, candidacy and the other rights that need nothing beyond residency are never gated.
 *
 * Cost: one small indexed query per filing (does any handover hold a place). The walk up the
 * place tree, at most ANCESTOR_DEPTH rows by primary key, runs only when one does.
 */
class HandoverWriteGate
{
    /** The handover forms themselves. */
    public const OWN_FORMS = ['F-LEG-049', 'F-LEG-050'];

    /** Ballots and candidacy forms. Nothing may gate them. */
    public const NEVER_GATED = ['F-IND-007', 'F-IND-008', 'F-IND-011', 'F-CAN-001', 'F-CAN-002', 'F-CAN-003', 'F-ELB-002'];

    private const ANCESTOR_DEPTH = 40;

    private const CITATION = 'One node holds write authority over a place at a time (W-0690)';

    /** True once the handover table was found. A box before its update has none. */
    private ?bool $tableReady = null;

    /** The gate bound to the running app, made once per app (the ClosedLayerGate pattern). */
    public static function instance(): self
    {
        if (! app()->bound(self::class)) {
            app()->instance(self::class, new self);
        }

        return app(self::class);
    }

    /** Throws when the filing names a place this node is handing over or has handed over. */
    public static function assertOpen(string $canonicalFormId, array $payload, bool $byPerson): void
    {
        $refusal = null;
        try {
            $refusal = self::instance()->refusal($canonicalFormId, $payload, $byPerson);
        } catch (\Throwable) {
            // A fault while reading never blocks a filing. The handover rows are the record.
            $refusal = null;
        }
        if ($refusal !== null) {
            throw new ConstitutionalViolation($refusal, self::CITATION);
        }
    }

    /** The plain sentence of refusal, or null when the filing may go on. */
    public function refusal(string $canonicalFormId, array $payload, bool $byPerson): ?string
    {
        if (in_array($canonicalFormId, self::OWN_FORMS, true)
            || in_array($canonicalFormId, self::NEVER_GATED, true)
            || in_array($canonicalFormId, ConstitutionalValidator::RIGHTS_AUTOMATIC_FORMS, true)) {
            return null;
        }
        // Only a found table is kept, so a long-running worker sees the table once the update lands.
        if ($this->tableReady !== true) {
            $this->tableReady = Schema::hasTable(AuthorityHandovers::TABLE) ? true : null;
        }
        if ($this->tableReady !== true) {
            return null;
        }
        $statuses = $byPerson ? ['sending', 'confirmed'] : ['sending'];
        $active = DB::table(AuthorityHandovers::TABLE)->where('side', 'holder')->whereIn('status', $statuses)
            ->orderByDesc('updated_at')->limit(500)->get(['jurisdiction_id', 'status', 'peer_server_id', 'peer_name']);
        if ($active->isEmpty()) {
            return null;
        }
        $place = $this->placeOf($payload);
        if ($place === null) {
            return null;
        }

        // Walk up from the named place. The first handover row on the way decides.
        $byPlace = [];
        foreach ($active as $row) {
            $byPlace[(string) $row->jurisdiction_id][] = $row;
        }
        $current = $place;
        for ($depth = 0; $depth < self::ANCESTOR_DEPTH && $current !== null; $depth++) {
            foreach ($byPlace[$current] ?? [] as $row) {
                if ($row->status === 'sending') {
                    return __('This place is being handed to :node. Changes wait until the handover ends.', ['node' => $row->peer_name]);
                }
                // Confirmed: refused only while the other node still holds the place in this node's copy.
                $holder = DB::table('jurisdictions')->where('id', $place)->value('authoritative_server_id');
                if ($holder !== null && (string) $holder === (string) $row->peer_server_id) {
                    return __('This place is now held by :node. Make this change on :node.', ['node' => $row->peer_name]);
                }
            }
            $parent = DB::table('jurisdictions')->where('id', $current)->value('parent_id');
            $current = $parent !== null ? (string) $parent : null;
        }

        return null;
    }

    /** The place a filing names: its jurisdiction_id, or the place of the legislature, executive or court it names. */
    private function placeOf(array $payload): ?string
    {
        $id = $payload['jurisdiction_id'] ?? null;
        if (is_string($id) && Str::isUuid($id)) {
            return $id;
        }
        foreach (['legislature_id' => 'legislatures', 'executive_id' => 'executives', 'judiciary_id' => 'judiciaries'] as $key => $table) {
            $ref = $payload[$key] ?? null;
            if (is_string($ref) && Str::isUuid($ref) && Schema::hasTable($table)) {
                $place = DB::table($table)->where('id', $ref)->value('jurisdiction_id');
                if ($place !== null) {
                    return (string) $place;
                }
            }
        }

        return null;
    }
}
