<?php

namespace App\Services\Flows\Civic;

use App\Models\CourtCase;
use App\Models\Judiciary;
use App\Services\Flows\FlowHolder;
use Illuminate\Support\Facades\DB;

/**
 * Lane GF14: the services of the flow `file-case` (resources/flows/file-case.json). A resident files
 * a civil or administrative case before a court (F-IND-017, Handlers\CaseFiling). Standing is the
 * residency alone (Art. I): the engine's role gate asks for R-03. The case opens at `filed`; the
 * court then accepts it and forms its panel (F-JDG-001).
 *
 *   fc.court   (read) the court of the run, whether it hears cases, whether the person is a
 *              resident. Answers may_act and why not.
 *   fc.file    files F-IND-017 before that court. The case arises under the court's own place.
 *   fc.docket  (read) the newest case the person filed before that court: its number and state.
 */
final class CaseFilingGuide
{
    /** Every catalogue key a line may carry. The lane's tests hold each to the English catalogue. */
    public const KEYS = [
        'fc_none', 'gate_practice', 'fc_court', 'fc_place', 'fc_open', 'fc_closed', 'fc_resident', 'fc_not_resident', 'fc_cases',
        'fc_doc_none', 'fc_doc_filed', 'fc_doc_state', 'fc_doc_record', 'fc_state_filed', 'fc_state_accepted', 'fc_state_other',
    ];

    public const WHO = ['R-03'];

    public const KINDS = [CourtCase::KIND_CIVIL, CourtCase::KIND_ADMINISTRATIVE];

    public const SEVERITIES = [CourtCase::SEVERITY_MINOR, CourtCase::SEVERITY_MODERATE, CourtCase::SEVERITY_SERIOUS];

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        $court = $this->court($payload, $holder);

        return match ($id) {
            'fc.court' => $this->read($court, $holder),
            'fc.file' => CivicFiling::file('F-IND-017', $holder->user, [
                'judiciary_id' => $court !== null ? (string) $court->id : null,
                'jurisdiction_id' => $court !== null ? (string) $court->jurisdiction_id : null,
                'kind' => in_array($payload['kind'] ?? null, self::KINDS, true) ? $payload['kind'] : null,
                'claimed_severity' => in_array($payload['severity'] ?? null, self::SEVERITIES, true) ? $payload['severity'] : null,
                'title' => trim((string) ($payload['title'] ?? '')),
                'statement_of_claim' => trim((string) ($payload['statement'] ?? '')),
            ]),
            'fc.docket' => $this->docket($court, $holder),
        };
    }

    /** The court of the run: the act's court, the subject, else the nearest court above a home place of the person. */
    private function court(array $payload, FlowHolder $holder): ?Judiciary
    {
        $subject = (array) ($payload['subject'] ?? []);
        $id = $payload['judiciary_id'] ?? (! isset($subject['kind']) || $subject['kind'] === 'judiciary' ? ($subject['id'] ?? null) : null);
        if (is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id)) {
            return Judiciary::query()->find($id);
        }
        if (isset($subject['kind']) || ! $holder->isPerson()) {
            return null;
        }
        $places = DB::table('residency_confirmations')->where('user_id', (string) $holder->userId())->where('is_active', true)
            ->orderBy('depth')->orderBy('id')->limit(8)->pluck('jurisdiction_id')->map(fn ($p) => (string) $p)->all();
        foreach ($places as $place) {
            for ($at = $place, $i = 0; $at !== null && $i < 16; $i++) {
                $court = Judiciary::query()->general()->where('jurisdiction_id', $at)->whereIn('status', Judiciary::OPERATING_STATUSES)
                    ->whereNull('deleted_at')->orderBy('id')->first();
                if ($court !== null) {
                    return $court;
                }
                $parent = DB::table('jurisdictions')->where('id', $at)->value('parent_id');
                $at = $parent !== null ? (string) $parent : null;
            }
        }

        return null;
    }

    private function resident(FlowHolder $holder): bool
    {
        return $holder->isPerson() && DB::table('residency_confirmations')->where('user_id', (string) $holder->userId())
            ->where('is_active', true)->exists();
    }

    private function read(?Judiciary $court, FlowHolder $holder): array
    {
        $base = ['status' => 'read', 'words' => '', 'who' => self::WHO];
        $resident = $this->resident($holder);
        if ($court === null) {
            return $base + ['found' => false, 'may_act' => false, 'offer_practice' => true, 'why' => $resident ? 'none' : 'not_resident',
                'lines' => [self::line('fc_none'), self::line('gate_practice')]];
        }
        $lines = [self::line('fc_court', ['court' => (string) $court->court_name])];
        $place = DB::table('jurisdictions')->where('id', $court->jurisdiction_id)->value('name');
        if ($place !== null) {
            $lines[] = self::line('fc_place', ['place' => (string) $place]);
        }
        $open = in_array($court->status, Judiciary::OPERATING_STATUSES, true);
        $lines[] = self::line($open ? 'fc_open' : 'fc_closed');
        $lines[] = self::line('fc_cases', ['n' => DB::table('cases')->where('judiciary_id', $court->id)->whereNull('deleted_at')
            ->whereNotIn('status', [CourtCase::STATUS_CLOSED, CourtCase::STATUS_DISMISSED])->count()]);
        $lines[] = self::line($resident ? 'fc_resident' : 'fc_not_resident');
        $may = $open && $resident;
        if (! $may) {
            $lines[] = self::line('gate_practice');
        }

        return $base + ['found' => true, 'may_act' => $may, 'offer_practice' => ! $may,
            'why' => $may ? null : ($resident ? 'not_now' : 'not_resident'), 'judiciary_id' => (string) $court->id, 'lines' => $lines];
    }

    private function docket(?Judiciary $court, FlowHolder $holder): array
    {
        $case = $court === null || ! $holder->isPerson() ? null : CourtCase::query()->where('judiciary_id', $court->id)
            ->where('filed_by_user_id', (string) $holder->userId())->where('filed_via_form', 'F-IND-017')
            ->orderByDesc('created_at')->orderByDesc('id')->first();
        if ($case === null) {
            return ['status' => 'read', 'lines' => [self::line('fc_doc_none')]];
        }
        $lines = [self::line('fc_doc_filed', ['no' => (string) $case->docket_no, 'title' => (string) $case->title])];
        $state = match ($case->status) {
            CourtCase::STATUS_FILED => 'fc_state_filed', CourtCase::STATUS_ACCEPTED, CourtCase::STATUS_PANELED => 'fc_state_accepted', default => 'fc_state_other',
        };
        $lines[] = self::line('fc_doc_state', [], ['state' => $state]);
        if (DB::table('public_records')->where('subject_type', 'cases')->where('subject_id', $case->id)->exists()) {
            $lines[] = self::line('fc_doc_record');
        }

        return ['status' => 'read', 'case_id' => (string) $case->id, 'docket_no' => (string) $case->docket_no, 'lines' => $lines];
    }

    private static function line(string $key, array $args = [], array $keys = []): array
    {
        return ChamberVoteGuide::line($key, $args, $keys);
    }
}
