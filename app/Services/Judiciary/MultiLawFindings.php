<?php

namespace App\Services\Judiciary;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\Bill;
use App\Models\ChamberVote;
use App\Models\ConstitutionalChallenge;
use App\Models\ConstitutionalFinding;
use App\Models\FindingOffendingLaw;
use App\Models\Law;
use App\Models\RemedyRecommendation;
use App\Services\AuditService;
use App\Services\ClockService;
use App\Services\PublicRecordService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * A constitutional finding that names several offending laws (W-0688, court
 * chain lane). Art. IV §5.2 says the court informs the legislature "of what
 * laws are in error". When a finding names two or more laws, each law is one
 * finding_offending_laws row, and each row runs the same Art. IV §5 machine as
 * a one-law challenge, on its own:
 *
 *   - its own remedy recommendation (F-JDG-005, with law_id);
 *   - its own remedy window (CLK-12) and veto window (CLK-11), armed through
 *     the existing ClockService exactly as the one-law path arms them;
 *   - its own path: a legislative remedy (a remedial bill), a supermajority
 *     override (F-LEG-035), or the court's direct law edit (F-JDG-006, the
 *     same JudicialRemedyService::editLawText the one-law path uses).
 *
 * The challenge itself stays legislative_window_open until every named law is
 * resolved. Then it closes with the path of the last law resolved; each row
 * keeps its own path. A one-law finding writes no rows here and never enters
 * this class: ConstitutionalChallengeService, JudicialRemedyService and
 * JudiciaryOverrideService only delegate when rows exist.
 *
 * No threshold, window length or vote rule is decided here. The judge sets the
 * day counts; the override vote is the existing supermajority vote type.
 */
class MultiLawFindings
{
    /** The law is named; no remedy has been recommended for it yet. */
    public const LAW_NAMED = 'named';

    /** The law's remedy window and veto window are armed. */
    public const LAW_WINDOW_OPEN = 'legislative_window_open';

    public const LAW_AMENDED = 'amended_by_legislature';

    public const LAW_OVERRIDDEN = 'overridden';

    public const LAW_REMEDIED = 'judicial_remedy_applied';

    /** States in which a named law still waits for a resolution. */
    public const OPEN_STATES = [self::LAW_NAMED, self::LAW_WINDOW_OPEN];

    public function __construct(
        private readonly PublicRecordService $records,
        private readonly AuditService $audit,
        private readonly ClockService $clocks,
    ) {}

    /**
     * Distinct, non-empty law ids in the order given.
     *
     * @return list<string>
     */
    public static function normalizeIds(mixed $ids): array
    {
        if (is_string($ids)) {
            $ids = $ids === '' ? [] : explode(',', $ids);
        }

        if (! is_array($ids)) {
            return [];
        }

        $out = [];

        foreach ($ids as $id) {
            $id = trim((string) $id);

            if ($id !== '' && ! in_array($id, $out, true)) {
                $out[] = $id;
            }
        }

        return $out;
    }

    /** Whether the challenge's finding names several laws (rows exist). */
    public function isMultiLawChallenge(ConstitutionalChallenge $challenge): bool
    {
        if (! Schema::hasTable('finding_offending_laws') || ! Schema::hasColumn('finding_offending_laws', 'status')) {
            return false;
        }

        $findingId = $challenge->finding_id
            ?? ConstitutionalChallenge::query()->whereKey($challenge->id)->value('finding_id');

        if ($findingId === null) {
            return false;
        }

        return FindingOffendingLaw::query()->where('finding_id', (string) $findingId)->exists();
    }

    // =========================================================================
    // F-JDG-004 — name the laws
    // =========================================================================

    /**
     * Record one row per named law. Called by recordFinding for a finding of
     * contradiction that names two or more laws.
     *
     * @param  list<string>  $lawIds
     */
    public function attachLaws(ConstitutionalChallenge $challenge, ConstitutionalFinding $finding, array $lawIds): void
    {
        $acts = [];

        foreach ($lawIds as $lawId) {
            $law = Law::query()->find($lawId);

            if ($law === null) {
                throw new ConstitutionalViolation(__('A finding names only laws that exist (Art. IV §5.2).'), 'Art. IV §5');
            }

            FindingOffendingLaw::create([
                'finding_id' => (string) $finding->id,
                'law_id' => (string) $law->id,
                'version_no' => (int) $law->current_version_no,
                'status' => self::LAW_NAMED,
            ]);

            $acts[] = (string) $law->act_number;
        }

        $this->audit->append(
            module: 'judiciary',
            event: 'challenge.finding_laws_named',
            payload: [
                'challenge_id' => (string) $challenge->id,
                'finding_id' => (string) $finding->id,
                'laws' => $acts,
            ],
            ref: 'F-JDG-004',
            jurisdictionId: (string) $challenge->jurisdiction_id,
        );
    }

    // =========================================================================
    // F-JDG-005 — one remedy and two windows per law
    // =========================================================================

    /**
     * Recommend the remedy for one law (attrs.law_id) or for several laws
     * (attrs.remedies, a list of per-law entries). Each law gets its own
     * CLK-12 remedy window and CLK-11 veto window. The first recommendation
     * moves the challenge to legislative_window_open; later ones may follow
     * while it is open. Returns the first recommendation written.
     */
    public function recommend(ConstitutionalChallenge $challenge, array $attrs): RemedyRecommendation
    {
        return DB::transaction(function () use ($challenge, $attrs): RemedyRecommendation {
            $fresh = ConstitutionalChallenge::query()->whereKey($challenge->id)->lockForUpdate()->firstOrFail();

            if (! in_array($fresh->status, [ConstitutionalChallenge::STATUS_FINDING_ISSUED, ConstitutionalChallenge::STATUS_LEGISLATIVE_WINDOW_OPEN], true)) {
                throw new ConstitutionalViolation(
                    __('A remedy is recommended after a contradiction finding (status: :status).', ['status' => $fresh->status]),
                    'Art. IV §5'
                );
            }

            $finding = ConstitutionalFinding::query()->findOrFail((string) $fresh->finding_id);

            if (! $finding->finds_contradiction) {
                throw new ConstitutionalViolation(__('No remedy attaches to a finding of no contradiction.'), 'Art. IV §5');
            }

            $entries = is_array($attrs['remedies'] ?? null) && $attrs['remedies'] !== []
                ? array_values($attrs['remedies'])
                : [$attrs];

            $first = null;
            $seen = [];

            foreach ($entries as $entry) {
                $entry = (array) $entry;
                $lawId = trim((string) ($entry['law_id'] ?? ''));

                if ($lawId === '') {
                    throw new ConstitutionalViolation(
                        __('This finding names several laws. Each remedy names the law it remedies (law_id).'),
                        'Art. IV §5'
                    );
                }

                if (isset($seen[$lawId])) {
                    throw new ConstitutionalViolation(__('Each law gets one remedy. This law is listed twice.'), 'Art. IV §5');
                }

                $seen[$lawId] = true;

                // A malformed id never reaches the uuid column.
                if (! Str::isUuid($lawId)) {
                    throw new ConstitutionalViolation(__('This law is not named in the finding.'), 'Art. IV §5');
                }

                $row = FindingOffendingLaw::query()
                    ->where('finding_id', (string) $finding->id)
                    ->where('law_id', $lawId)
                    ->lockForUpdate()
                    ->first();

                if ($row === null) {
                    throw new ConstitutionalViolation(__('This law is not named in the finding.'), 'Art. IV §5');
                }

                if ($row->remedy_recommendation_id !== null) {
                    throw new ConstitutionalViolation(__('This law already has a remedy and its own windows.'), 'Art. IV §5');
                }

                $recommendation = $this->recommendOne($fresh, $finding, $row, $entry);
                $first ??= $recommendation;
            }

            if ($fresh->status === ConstitutionalChallenge::STATUS_FINDING_ISSUED) {
                $fresh->forceFill([
                    'remedy_id' => (string) $first->id,
                    'status' => ConstitutionalChallenge::STATUS_LEGISLATIVE_WINDOW_OPEN,
                ])->save();

                $this->challenges()->maybeCloseCase($fresh);
            }

            return $first;
        });
    }

    private function recommendOne(
        ConstitutionalChallenge $challenge,
        ConstitutionalFinding $finding,
        FindingOffendingLaw $row,
        array $entry,
    ): RemedyRecommendation {
        $v = $this->challenges()->validatedRemedy($entry);

        $issuedAt = CarbonImmutable::now('UTC');
        $remedyDueAt = $issuedAt->addDays($v['timeframe_days']);
        $vetoClosesAt = $issuedAt->addDays($v['veto_days']);
        // CLK-11 fires at the later of the two deadlines, as on the one-law path.
        $clk11FiresAt = $remedyDueAt->greaterThan($vetoClosesAt) ? $remedyDueAt : $vetoClosesAt;

        $recommendation = RemedyRecommendation::create([
            'finding_id' => (string) $finding->id,
            'challenge_id' => (string) $challenge->id,
            'judiciary_id' => (string) $challenge->judiciary_id,
            'law_id' => (string) $row->law_id,
            'remedy_kind' => $v['kind'],
            'recommended_text' => $v['kind'] === RemedyRecommendation::KIND_MODIFY ? $v['recommended_text'] : null,
            'rationale_text' => $v['rationale'],
            'remedy_timeframe_days' => $v['timeframe_days'],
            'veto_window_days' => $v['veto_days'],
            'remedy_due_at' => $remedyDueAt,
            'veto_closes_at' => $vetoClosesAt,
            'issued_at' => $issuedAt,
        ]);

        $timerPayload = [
            'remedy_id' => (string) $recommendation->id,
            'challenge_id' => (string) $challenge->id,
            'finding_law_id' => (string) $row->id,
            'law_id' => (string) $row->law_id,
        ];

        $clk12 = $this->clocks->arm(
            clockId: 'CLK-12',
            jurisdictionId: (string) $challenge->jurisdiction_id,
            subjectType: 'constitutional_challenges',
            subjectId: (string) $challenge->id,
            firesAt: $remedyDueAt,
            payload: $timerPayload + ['step' => 'remedy_timeframe'],
        );
        $clk12->forceFill(['override_value' => [
            'days' => $v['timeframe_days'],
            'set_by_finding' => (string) $finding->id,
            'fires_workflow' => 'auto-remedy trigger',
        ]])->save();

        $clk11 = $this->clocks->arm(
            clockId: 'CLK-11',
            jurisdictionId: (string) $challenge->jurisdiction_id,
            subjectType: 'constitutional_challenges',
            subjectId: (string) $challenge->id,
            firesAt: $clk11FiresAt,
            payload: $timerPayload + ['step' => 'veto_window'],
        );
        $clk11->forceFill(['override_value' => [
            'days' => $v['veto_days'],
            'set_by_finding' => (string) $finding->id,
            'fires_workflow' => 'override deadline',
        ]])->save();

        $recommendation->forceFill([
            'clk11_timer_id' => (string) $clk11->id,
            'clk12_timer_id' => (string) $clk12->id,
        ])->save();

        $law = Law::query()->find((string) $row->law_id);

        $record = $this->records->publish(
            kind: 'act',
            title: sprintf(
                'Remedy recommended — Act %s: %s within %d days; override window %d days',
                $law?->act_number ?? '?',
                $v['kind'],
                $v['timeframe_days'],
                $v['veto_days']
            ),
            body: $v['rationale'],
            attrs: [
                'jurisdiction_id' => (string) $challenge->jurisdiction_id,
                'via_form' => 'F-JDG-005',
                'subject_type' => 'constitutional_challenges',
                'subject_id' => (string) $challenge->id,
            ],
        );

        $recommendation->forceFill(['record_id' => (string) $record->id])->save();

        $row->forceFill([
            'remedy_recommendation_id' => (string) $recommendation->id,
            'status' => self::LAW_WINDOW_OPEN,
        ])->save();

        $this->audit->append(
            module: 'judiciary',
            event: 'challenge.remedy_recommended',
            payload: [
                'challenge_id' => (string) $challenge->id,
                'finding_law_id' => (string) $row->id,
                'law' => $law?->act_number,
                'remedy_id' => (string) $recommendation->id,
                'remedy_kind' => $v['kind'],
                'clk11_override' => $clk11->override_value,
                'clk12_override' => $clk12->override_value,
                'remedy_due_at' => $remedyDueAt->toIso8601String(),
                'veto_closes_at' => $vetoClosesAt->toIso8601String(),
                'clk11_fires_at' => $clk11FiresAt->toIso8601String(),
            ],
            ref: 'F-JDG-005',
            jurisdictionId: (string) $challenge->jurisdiction_id,
        );

        return $recommendation;
    }

    // =========================================================================
    // Path 3 — the court edits the law directly (F-JDG-006 / CLK-11 fire)
    // =========================================================================

    /**
     * Apply the court's remedy to one named law ($findingLawId), or to every
     * open law whose two windows have both closed (no id: the clock sweep or a
     * job with no law named). Returns the last law edited, or null when there
     * was nothing to apply.
     */
    public function applyRemedy(ConstitutionalChallenge $challenge, ?string $findingLawId = null): ?Law
    {
        return DB::transaction(function () use ($challenge, $findingLawId): ?Law {
            $fresh = ConstitutionalChallenge::query()->whereKey($challenge->id)->lockForUpdate()->first();

            if ($fresh === null || $fresh->status !== ConstitutionalChallenge::STATUS_LEGISLATIVE_WINDOW_OPEN) {
                return null;
            }

            $rows = $this->rowsFor($fresh, $findingLawId, [self::LAW_WINDOW_OPEN]);

            if ($findingLawId !== null) {
                $row = $rows[0] ?? null;

                if ($row === null) {
                    return null; // already amended, overridden or remedied
                }

                $recommendation = RemedyRecommendation::query()->find((string) $row->remedy_recommendation_id);

                if ($recommendation === null || ! $this->bothWindowsClosed($recommendation)) {
                    throw new ConstitutionalViolation(
                        'The judiciary applies its own remedy only AFTER both the remedy timeframe and the veto '
                        .'window have expired (Art. IV §5.5).',
                        'Art. IV §5'
                    );
                }

                $targets = [$row];
            } else {
                $targets = array_values(array_filter($rows, function (FindingOffendingLaw $row): bool {
                    $recommendation = RemedyRecommendation::query()->find((string) $row->remedy_recommendation_id);

                    return $recommendation !== null && $this->bothWindowsClosed($recommendation);
                }));
            }

            $last = null;
            $lastRef = null;

            foreach ($targets as $row) {
                [$last, $lastRef] = $this->remedyOne($fresh, $row);
            }

            if ($last !== null) {
                $this->closeIfDone($fresh, ConstitutionalChallenge::PATH_JUDICIAL_REMEDY, 'law_versions', $lastRef);
            }

            return $last;
        });
    }

    /** @return array{0:Law, 1:?string} the law and its new version id */
    private function remedyOne(ConstitutionalChallenge $challenge, FindingOffendingLaw $row): array
    {
        $recommendation = RemedyRecommendation::query()->findOrFail((string) $row->remedy_recommendation_id);
        $law = Law::query()->whereKey((string) $row->law_id)->lockForUpdate()->firstOrFail();

        $this->remedies()->editLawText($law, $recommendation, (string) $challenge->id);

        $law->refresh();
        $newVersionId = $this->latestVersionId($law);
        $newVersionNo = (int) $law->current_version_no;
        $newVersionHash = DB::table('law_versions')
            ->where('law_id', (string) $law->id)
            ->where('version_no', $newVersionNo)
            ->value('text_hash');

        $this->challenges()->cancelTimers($recommendation, 'subject resolved — judicial remedy applied (Path 3)');

        $this->records->publish(
            kind: 'act',
            title: sprintf(
                'Judicial remedy applied — Act %s v%d: law brought into constitutional order (Art. IV §5)',
                $law->act_number,
                $newVersionNo
            ),
            body: 'The legislature neither modified this law nor overrode the finding on it within its '
                .'windows; the judiciary applied its own remedy directly (Art. IV §5.5). Version history is '
                .'preserved — the superseded version remains in the record.',
            attrs: [
                'jurisdiction_id' => (string) $challenge->jurisdiction_id,
                'via_form' => 'F-JDG-006',
                'subject_type' => 'constitutional_challenges',
                'subject_id' => (string) $challenge->id,
            ],
        );

        $this->resolveRow($row, self::LAW_REMEDIED, ConstitutionalChallenge::PATH_JUDICIAL_REMEDY, 'law_versions', $newVersionId);

        $this->audit->append(
            module: 'judiciary',
            event: 'challenge.judicial_remedy_applied',
            payload: [
                'challenge_id' => (string) $challenge->id,
                'finding_law_id' => (string) $row->id,
                'law' => $law->act_number,
                'remedy_kind' => $recommendation->remedy_kind,
                'version_no' => $newVersionNo,
                'text_hash' => $newVersionHash,
                'law_status' => $law->status,
            ],
            ref: 'F-JDG-006',
            jurisdictionId: (string) $challenge->jurisdiction_id,
        );

        return [$law, $newVersionId];
    }

    // =========================================================================
    // Path 1 — a remedial bill enacted inside a law's remedy window
    // =========================================================================

    /**
     * A remedial bill tagged to this challenge was enacted. It resolves the
     * law it names (bills.targets_finding_law_id), else the named law it
     * amended in place, else every open law. Each law resolves only while its
     * own remedy window is open. The caller holds the challenge row lock.
     */
    public function onRemedialEnactment(ConstitutionalChallenge $challenge, Bill $bill, Law $law): void
    {
        $open = $this->rowsFor($challenge, null, [self::LAW_WINDOW_OPEN]);
        $named = $bill->targets_finding_law_id ?? null;

        if ($named !== null) {
            $targets = array_values(array_filter($open, fn (FindingOffendingLaw $r) => (string) $r->id === (string) $named));
        } else {
            $same = array_values(array_filter($open, fn (FindingOffendingLaw $r) => (string) $r->law_id === (string) $law->id));
            $targets = $same !== [] ? $same : $open;
        }

        $versionId = $this->latestVersionId($law);
        $resolved = false;

        foreach ($targets as $row) {
            $recommendation = RemedyRecommendation::query()->find((string) $row->remedy_recommendation_id);

            if ($recommendation === null) {
                continue;
            }

            if ($recommendation->remedy_due_at !== null && now()->greaterThan($recommendation->remedy_due_at)) {
                continue; // too late for this law: its remedy window has closed
            }

            $this->challenges()->cancelTimers($recommendation, 'subject resolved — legislative amendment (Path 1)');

            $offending = Law::query()->find((string) $row->law_id);

            $this->records->publish(
                kind: 'act',
                title: sprintf(
                    'Constitutional finding resolved by legislative amendment — Act %s (by Act %s v%d)',
                    $offending?->act_number ?? '?',
                    $law->act_number,
                    (int) $law->current_version_no
                ),
                body: 'The legislature modified or removed this offending law within the judiciary\'s remedy '
                    .'timeframe (Art. IV §5.3).',
                attrs: [
                    'jurisdiction_id' => (string) $challenge->jurisdiction_id,
                    'via_form' => 'WF-JUD-05',
                    'subject_type' => 'constitutional_challenges',
                    'subject_id' => (string) $challenge->id,
                ],
            );

            $this->resolveRow($row, self::LAW_AMENDED, ConstitutionalChallenge::PATH_LEGISLATIVE_AMENDMENT, 'law_versions', $versionId);

            $this->audit->append(
                module: 'judiciary',
                event: 'challenge.resolved_legislative',
                payload: [
                    'challenge_id' => (string) $challenge->id,
                    'finding_law_id' => (string) $row->id,
                    'law' => $offending?->act_number,
                    'by_law' => $law->act_number,
                    'version_no' => (int) $law->current_version_no,
                    'bill_id' => (string) $bill->id,
                ],
                ref: 'WF-JUD-05',
                jurisdictionId: (string) $challenge->jurisdiction_id,
            );

            $resolved = true;
        }

        if ($resolved) {
            $this->closeIfDone($challenge, ConstitutionalChallenge::PATH_LEGISLATIVE_AMENDMENT, 'law_versions', $versionId);
        }
    }

    // =========================================================================
    // Path 2 — supermajority override, per law (F-LEG-035)
    // =========================================================================

    /**
     * Refuse an override when the named law (or, with no law named, every open
     * law) has no veto window still open (Art. IV §5.4).
     */
    public function assertOverridable(ConstitutionalChallenge $challenge, ?string $findingLawId): void
    {
        $rows = $this->rowsFor($challenge, $findingLawId, [self::LAW_WINDOW_OPEN]);

        foreach ($rows as $row) {
            $recommendation = RemedyRecommendation::query()->find((string) $row->remedy_recommendation_id);

            if ($recommendation !== null && now()->lessThanOrEqualTo($recommendation->veto_closes_at)) {
                return;
            }
        }

        throw new ConstitutionalViolation(
            $findingLawId !== null
                ? __('The veto window for this law has closed, or the law is already resolved (Art. IV §5.4).')
                : __('No named law has an open veto window. An override must be adopted within the set window (Art. IV §5.4).'),
            'Art. IV §5'
        );
    }

    /**
     * An adopted override overrules the finding on the named law, or on every
     * open law whose veto window is still open. Each law stands unchanged.
     */
    public function closeOverridden(ConstitutionalChallenge $challenge, ChamberVote $vote, int $yes, int $required, ?string $findingLawId): void
    {
        DB::transaction(function () use ($challenge, $vote, $yes, $required, $findingLawId): void {
            $fresh = ConstitutionalChallenge::query()->whereKey($challenge->id)->lockForUpdate()->firstOrFail();

            if ($fresh->status !== ConstitutionalChallenge::STATUS_LEGISLATIVE_WINDOW_OPEN) {
                return;
            }

            $resolved = false;

            foreach ($this->rowsFor($fresh, $findingLawId, [self::LAW_WINDOW_OPEN]) as $row) {
                $recommendation = RemedyRecommendation::query()->find((string) $row->remedy_recommendation_id);

                // A vote that closed after this law's veto window leaves the law open.
                if ($recommendation === null || now()->greaterThan($recommendation->veto_closes_at)) {
                    continue;
                }

                $this->challenges()->cancelTimers($recommendation, 'subject resolved — legislature override (Path 2)');

                $offending = Law::query()->find((string) $row->law_id);

                $this->records->publish(
                    kind: 'act',
                    title: sprintf(
                        'Legislature overruled constitutional finding — Act %s, supermajority %d/%d',
                        $offending?->act_number ?? '?',
                        $yes,
                        $required
                    ),
                    body: 'A supermajority of the legislature disagreed with the judiciary and overruled its '
                        .'judgement on this law within the judicial veto window (Art. IV §5.4). The law stands unchanged.',
                    attrs: [
                        'jurisdiction_id' => (string) $fresh->jurisdiction_id,
                        'via_form' => 'F-LEG-035',
                        'subject_type' => 'constitutional_challenges',
                        'subject_id' => (string) $fresh->id,
                    ],
                );

                $this->resolveRow($row, self::LAW_OVERRIDDEN, ConstitutionalChallenge::PATH_LEGISLATURE_OVERRIDE, 'chamber_votes', (string) $vote->id);

                $this->audit->append(
                    module: 'judiciary',
                    event: 'challenge.overridden',
                    payload: [
                        'challenge_id' => (string) $fresh->id,
                        'finding_law_id' => (string) $row->id,
                        'law' => $offending?->act_number,
                        'vote_id' => (string) $vote->id,
                        'yes' => $yes,
                        'required' => $required,
                    ],
                    ref: 'F-LEG-035',
                    jurisdictionId: (string) $fresh->jurisdiction_id,
                );

                $resolved = true;
            }

            if ($resolved) {
                $this->closeIfDone($fresh, ConstitutionalChallenge::PATH_LEGISLATURE_OVERRIDE, 'chamber_votes', (string) $vote->id);
            }
        });
    }

    // =========================================================================
    // Reads for the finding page
    // =========================================================================

    /**
     * Every named law of a finding with the state of its two windows.
     *
     * @return list<array<string, mixed>>
     */
    public function lawStates(ConstitutionalFinding $finding): array
    {
        if (! Schema::hasTable('finding_offending_laws') || ! Schema::hasColumn('finding_offending_laws', 'status')) {
            return [];
        }

        $now = now();

        return FindingOffendingLaw::query()
            ->where('finding_id', (string) $finding->id)
            ->with(['law', 'recommendation'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(function (FindingOffendingLaw $row) use ($now): array {
                $rec = $row->recommendation;
                $law = $row->law;
                $open = in_array($row->status ?? self::LAW_NAMED, self::OPEN_STATES, true);

                return [
                    'id' => (string) $row->id,
                    'law_id' => (string) $row->law_id,
                    'act_number' => $law?->act_number,
                    'title' => $law?->title,
                    'version_no' => (int) $row->version_no,
                    'state' => $row->status ?? self::LAW_NAMED,
                    'resolved_at' => $row->resolved_at?->toDateString(),
                    'remedy_kind' => $rec?->remedy_kind,
                    'remedy_text' => $rec?->recommended_text ?? $rec?->rationale_text,
                    'remedy_due_on' => $rec?->remedy_due_at?->toDateString(),
                    'veto_closes_on' => $rec?->veto_closes_at?->toDateString(),
                    'remedy_window_open' => $open && $rec !== null && $now->lessThanOrEqualTo($rec->remedy_due_at),
                    'veto_window_open' => $open && $rec !== null && $now->lessThanOrEqualTo($rec->veto_closes_at),
                    'both_windows_closed' => $rec !== null && $this->bothWindowsClosed($rec),
                ];
            })
            ->all();
    }

    // =========================================================================
    // Internals
    // =========================================================================

    /**
     * The finding's rows in the given states; one row when an id is given.
     *
     * @param  list<string>  $states
     * @return list<FindingOffendingLaw>
     */
    private function rowsFor(ConstitutionalChallenge $challenge, ?string $findingLawId, array $states): array
    {
        // A malformed id names no row (and never reaches the uuid column).
        if ($findingLawId !== null && ! Str::isUuid($findingLawId)) {
            return [];
        }

        $query = FindingOffendingLaw::query()
            ->where('finding_id', (string) $challenge->finding_id)
            ->where(function ($q) use ($states) {
                $q->whereIn('status', $states);

                if (in_array(self::LAW_NAMED, $states, true)) {
                    $q->orWhereNull('status');
                }
            })
            ->orderBy('created_at')
            ->orderBy('id');

        if ($findingLawId !== null) {
            $query->whereKey($findingLawId);
        }

        return $query->lockForUpdate()->get()->all();
    }

    private function resolveRow(FindingOffendingLaw $row, string $state, string $path, string $refType, ?string $refId): void
    {
        $row->forceFill([
            'status' => $state,
            'resolution_path' => $path,
            'resolution_ref_type' => $refType,
            'resolution_ref_id' => $refId,
            'resolved_at' => now(),
        ])->save();
    }

    /**
     * Close the challenge once no named law is left open. The challenge row
     * carries the path of the last law resolved; each law row keeps its own.
     */
    private function closeIfDone(ConstitutionalChallenge $challenge, string $path, string $refType, ?string $refId): void
    {
        $stillOpen = FindingOffendingLaw::query()
            ->where('finding_id', (string) $challenge->finding_id)
            ->where(fn ($q) => $q->whereIn('status', self::OPEN_STATES)->orWhereNull('status'))
            ->exists();

        if ($stillOpen) {
            return;
        }

        $terminal = match ($path) {
            ConstitutionalChallenge::PATH_LEGISLATIVE_AMENDMENT => ConstitutionalChallenge::STATUS_AMENDED_BY_LEGISLATURE,
            ConstitutionalChallenge::PATH_LEGISLATURE_OVERRIDE => ConstitutionalChallenge::STATUS_OVERRIDDEN,
            default => ConstitutionalChallenge::STATUS_JUDICIAL_REMEDY_APPLIED,
        };

        $challenge->forceFill([
            'status' => $terminal,
            'resolution_path' => $path,
            'resolution_ref_type' => $refType,
            'resolution_ref_id' => $refId,
            'closed_at' => now(),
        ])->save();

        $challenge->forceFill(['status' => ConstitutionalChallenge::STATUS_CLOSED])->save();

        $this->audit->append(
            module: 'judiciary',
            event: 'challenge.closed_all_laws_resolved',
            payload: ['challenge_id' => (string) $challenge->id, 'last_path' => $path],
            ref: 'WF-JUD-05',
            jurisdictionId: (string) $challenge->jurisdiction_id,
        );
    }

    private function bothWindowsClosed(RemedyRecommendation $recommendation): bool
    {
        if ($recommendation->veto_closes_at === null || $recommendation->remedy_due_at === null) {
            return false;
        }

        return now()->greaterThanOrEqualTo($recommendation->veto_closes_at)
            && now()->greaterThanOrEqualTo($recommendation->remedy_due_at);
    }

    private function latestVersionId(Law $law): ?string
    {
        $id = DB::table('law_versions')
            ->where('law_id', (string) $law->id)
            ->orderByDesc('version_no')
            ->value('id');

        return $id !== null ? (string) $id : null;
    }

    private function challenges(): ConstitutionalChallengeService
    {
        return app(ConstitutionalChallengeService::class);
    }

    private function remedies(): JudicialRemedyService
    {
        return app(JudicialRemedyService::class);
    }
}
