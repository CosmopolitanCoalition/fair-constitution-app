<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\CertificationPipeline;
use App\Domain\Forms\Contracts\FormHandler;
use App\Domain\Forms\Support\BoardProvenance;
use App\Models\Election;
use App\Models\ElectionAudit;
use App\Models\ElectionCertification;
use App\Models\Tabulation;
use App\Models\User;
use App\Services\ConstitutionalVersionService;
use App\Services\ElectionCertificationReconciliationService;
use Illuminate\Support\Facades\DB;

/**
 * F-ELB-004 — Election Results Certification (R-08).
 *
 * PHASE B / WI-B4 SCOPE — THE CERTIFICATION ENTRY POINT. This handler
 * owns the constitutional gate:
 *
 *  - every race of the election has a COMPLETE tabulation with a sealed
 *    record_hash (the audit chain already holds them);
 *  - idempotency: exactly one current certification per election; a
 *    second filing is only lawful as the superseding certification after
 *    an audit re-run with outcome 'corrected' (F-ELB-006 path);
 *  - board-member provenance: human actors certify through their seated
 *    member row on THIS board; the bootstrap board certifies through its
 *    synthetic system member row (certified_by_member_id is effectively
 *    NOT NULL — engine check, design §A B-9).
 *
 * THE SEAM (design §C / WI-B5): after the certification row commits state
 * (election → 'certified', count_record_hash sealed), the handler calls
 * CertificationPipeline::certify() INSIDE the same engine transaction.
 * WI-B5 rebinds the pipeline to the real seating block (winners →
 * legislature_members + terms, legislature forming → active, CLK-01 /
 * CLK-10 arming, election N+1 approval open — design §B.2.5). WI-B4
 * binds NoopCertificationPipeline, which records the deferral.
 */
class ElectionResultsCertification implements FormHandler
{
    public function __construct(
        private readonly CertificationPipeline $pipeline,
    ) {}

    public function module(): string
    {
        return 'elections';
    }

    public function event(): string
    {
        return 'election.certified';
    }

    public function requiredRoles(): array
    {
        return ['R-08'];
    }

    public function systemOnly(): bool
    {
        return false;
    }

    public function handle(?User $actor, array $payload): array
    {
        if ($actor !== null) {
            app(\App\Services\AchievementService::class)->awardSelf($actor, 'ACH-ELB-003');
        }

        $result = DB::transaction(fn () => $this->certifyWithinTransaction($actor, $payload));

        // Lane milestones (W-0706): the place's first certified election and first seated
        // legislature. A savepoint keeps a milestone failure from undoing the certification.
        try {
            DB::transaction(fn () => app(\App\Services\Milestones\PlaceMilestones::class)
                ->afterCertification((string) ($result['election_id'] ?? '')));
        } catch (\Throwable $e) {
            report($e);
        }

        return $result;
    }

    private function certifyWithinTransaction(?User $actor, array $payload): array
    {
        // Serialize first certification and audit retries on the same election.
        $election = Election::query()->lockForUpdate()->find($payload['election_id'] ?? null);

        if ($election === null) {
            throw new ConstitutionalViolation(
                __('F-ELB-004 targets an unknown election.'),
                'CGA Forms Catalog (F-ELB-004)'
            );
        }

        if (! in_array($election->status, [Election::STATUS_TABULATING, Election::STATUS_AUDIT_RERUN], true)) {
            throw new ConstitutionalViolation(
                __('Election [:election_id] is not certifiable (status: :status; requires tabulating or audit_rerun).', ['election_id' => $election->id, 'status' => $election->status]),
                'CGA Forms Catalog (F-ELB-004)'
            );
        }

        // G-VER — the count is sealed under the constitutional_version pinned when
        // the election opened, never the deployed one. The freeze (Art. II §7) should
        // make a mid-contest bump impossible; this is the belt-and-suspenders at the
        // certification boundary — if the version moved under a live count, REFUSE
        // rather than seal a result re-ruled by code that arrived mid-game. Elections
        // that predate version-pinning (null) are grandfathered.
        $pinned = $election->constitutional_version;

        $versions = app(ConstitutionalVersionService::class);
        // A narrowly reviewed release pair may change legislative thresholds
        // without changing this STV contest. Never rewrite its pinned version.
        if (! $versions->permitsElectionCertification($pinned, $election->kind, $election->voting_method)) {
            throw new ConstitutionalViolation(
                __('Election [:election_id] opened under constitutional_version [:pinned] but the deployed version has changed: certifying would seal a count under rules that moved mid-contest. A constitutional-version upgrade cannot disrupt an electoral process in flight.', ['election_id' => $election->id, 'pinned' => $pinned]),
                'Art. II §7'
            );
        }

        $recordHashes = $this->raceRecordHashes($election);
        $member = BoardProvenance::resolveMember($actor, $election, 'F-ELB-004');

        $superseded = $this->resolveIdempotency($election);
        $isGeneralCorrection = $superseded !== null && $election->kind === Election::KIND_GENERAL;

        // Hash over all race record hashes, order-independent (sorted by
        // race id) — sealed into the chain with this entry.
        ksort($recordHashes);
        $countRecordHash = hash('sha256', implode("\n", array_map(
            fn (string $raceId) => $raceId.':'.$recordHashes[$raceId],
            array_keys($recordHashes),
        )));

        $certification = ElectionCertification::query()->create([
            'election_id' => (string) $election->id,
            'election_board_id' => (string) $member->election_board_id,
            'certified_by_member_id' => (string) $member->id,
            'certified_at' => now(),
            'count_record_hash' => $countRecordHash,
            'status' => ElectionCertification::STATUS_CERTIFIED,
        ]);

        $election->forceFill([
            'status' => Election::STATUS_CERTIFIED,
            // This is the original cycle anchor. The new certification row
            // separately records when its corrected count was accepted.
            'certified_at' => $isGeneralCorrection ? $election->certified_at : now(),
        ])->save();

        $election->races()->update(['status' => Election::STATUS_CERTIFIED]);

        // WI-B5 seam — seating block runs here once the real pipeline is
        // bound; the no-op records the deferral in the audit payload.
        $pipelineExtra = $isGeneralCorrection
            ? app(ElectionCertificationReconciliationService::class)->reconcile(
                $election, $certification, ElectionCertification::findOrFail($superseded), $recordHashes, $actor,
            )
            : $this->pipeline->certify($election, $certification);

        return array_merge([
            'election_id' => (string) $election->id,
            'certification_id' => (string) $certification->id,
            'count_record_hash' => $countRecordHash,
            'races_certified' => count($recordHashes),
            'superseded_certification' => $superseded,
            'election_constitutional_version' => $pinned,
            'deployed_constitutional_version' => $versions->derive(),
            'counting_compatibility' => $pinned !== null && $pinned !== $versions->derive()
                ? 'D021_tiny_chamber_only_STV_unchanged' : null,
        ], $pipelineExtra);
    }

    /**
     * Every race must carry a complete tabulation with a record hash —
     * the latest complete run per race wins (audit re-runs supersede).
     *
     * @return array<string, string> race_id => record_hash
     */
    private function raceRecordHashes(Election $election): array
    {
        $races = $election->races()->get(['id']);

        if ($races->isEmpty()) {
            throw new ConstitutionalViolation(
                __('Election has no races to certify.'),
                'CGA Forms Catalog (F-ELB-004)'
            );
        }

        $hashes = [];

        foreach ($races as $race) {
            $tabulation = Tabulation::query()
                ->where('race_id', (string) $race->id)
                ->where('status', Tabulation::STATUS_COMPLETE)
                ->whereNotNull('record_hash')
                ->orderByDesc('completed_at')
                ->first(['id', 'record_hash']);

            if ($tabulation === null) {
                throw new ConstitutionalViolation(
                    __('Race [:race_id] has no complete tabulation with a sealed record hash: certification requires every race counted.', ['race_id' => $race->id]),
                    'CGA Forms Catalog (F-ELB-004)'
                );
            }

            $hashes[(string) $race->id] = (string) $tabulation->record_hash;
        }

        return $hashes;
    }

    /**
     * One current certification per election; superseding requires a
     * resolved audit re-run with outcome 'corrected' (F-ELB-006 path).
     *
     * @return string|null id of the certification this filing supersedes
     */
    private function resolveIdempotency(Election $election): ?string
    {
        $current = ElectionCertification::query()
            ->where('election_id', (string) $election->id)
            ->where('status', ElectionCertification::STATUS_CERTIFIED)
            ->first();

        if ($current === null) {
            return null;
        }

        $corrected = ElectionAudit::query()
            ->where('election_id', (string) $election->id)
            ->where('outcome', ElectionAudit::OUTCOME_CORRECTED)
            ->exists();

        if (! $corrected) {
            throw new ConstitutionalViolation(
                __('Election [:election_id] is already certified. A second certification requires an audit re-run with outcome \'corrected\' (F-ELB-006).', ['election_id' => $election->id]),
                'CGA Forms Catalog (F-ELB-004)'
            );
        }

        $current->forceFill(['status' => ElectionCertification::STATUS_SUPERSEDED_BY_AUDIT])->save();

        return (string) $current->id;
    }
}
