<?php

namespace App\Services\Executive;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\Election;
use App\Models\ElectionRace;
use App\Models\Executive;
use App\Models\ExecutiveAlteration;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Models\MultiJurisdictionVote;
use App\Services\AuditService;
use App\Services\PublicRecordService;
use App\Support\ReaderLanguage;
use Illuminate\Support\Facades\Schema;

/**
 * Lane exec-articles (W-0686): apply a passed alteration of an elected
 * executive office (WF-EXE-03, Art. III §2).
 *
 * An alteration may change the two fields a conversion act carries: the
 * executive type (committee or individual) and the seat count. The vote is
 * the constituent supermajority only (registry key exec_office_alter, opened
 * by ExecutiveFormationService::openAlteration). This class stores the change
 * the constituents vote on and applies it when the vote closes.
 *
 * The change applies the way a conversion applies: the same
 * ExecutiveFormationService::scheduleConversionElection schedules an
 * executive election for the new shape. The current officeholders keep their
 * seats until that election is certified. Certification then retires them,
 * seats the winners and sets the office type from the race shape
 * (CertificationService::certifyExecutive). So the effect date is the
 * certification of that election. A failed vote changes nothing.
 */
class ExecutiveAlterationService
{
    /** The fields an alteration may carry. */
    public const FIELDS = ['target_type', 'member_count'];

    public function __construct(
        private readonly AuditService $audit,
        private readonly PublicRecordService $records,
        private readonly ExecutiveFormationService $formation,
    ) {
    }

    /**
     * Check the requested change and return it in its stored shape. The type
     * defaults to the office's current type. An individual office has one
     * seat. The committee floor is checked by the conversion assert.
     *
     * @return array{target_type: string, member_count: int}
     */
    public static function normalizeChanges(Executive $executive, array $changes): array
    {
        $unknown = array_diff(array_keys($changes), self::FIELDS);

        if ($unknown !== []) {
            throw new ConstitutionalViolation(
                __('An alteration may change only the executive type and the seat count (not: :fields).', ['fields' => ReaderLanguage::list($unknown)]),
                'Art. III §2'
            );
        }

        $type = (string) ($changes['target_type'] ?? $executive->type ?? '');
        $count = isset($changes['member_count']) && $changes['member_count'] !== '' ? (int) $changes['member_count'] : null;

        if ($type === Executive::TYPE_INDIVIDUAL) {
            $count = 1;
        }

        ExecutiveFormationService::assertConversionTarget($type, $count);

        return ['target_type' => $type, 'member_count' => (int) $count];
    }

    /**
     * One open alteration per office. A second vote opened while the first is
     * open would schedule a second election shape against the same office;
     * the later one could only wait.
     */
    public static function assertNoneOpen(Executive $executive): void
    {
        if (! Schema::hasTable('executive_alterations')) {
            return;
        }

        $open = ExecutiveAlteration::query()
            ->where('executive_id', (string) $executive->id)
            ->where('status', ExecutiveAlteration::STATUS_OPEN)
            ->exists();

        if ($open) {
            throw new ConstitutionalViolation(
                __('This office already has an alteration before the constituent legislatures. Wait until it is decided.'),
                'Art. III §2'
            );
        }
    }

    /** Store the change under its constituent vote. */
    public function record(
        MultiJurisdictionVote $process,
        Executive $executive,
        Legislature $legislature,
        array $normalized,
        ?LegislatureMember $proposer = null,
    ): ?ExecutiveAlteration {
        if (! Schema::hasTable('executive_alterations')) {
            return null;
        }

        return ExecutiveAlteration::create([
            'executive_id' => (string) $executive->id,
            'legislature_id' => (string) $legislature->id,
            'process_id' => (string) $process->id,
            'proposed_by_member_id' => $proposer?->id,
            'target_type' => $normalized['target_type'],
            'member_count' => $normalized['member_count'],
            'prior_type' => $executive->type,
            'status' => ExecutiveAlteration::STATUS_OPEN,
        ]);
    }

    /**
     * The constituent vote has closed. Passed: schedule the executive election
     * for the new shape through the conversion path. Failed or expired: record
     * the result; the office is not touched. Runs once per alteration.
     */
    public function onProcessDecided(MultiJurisdictionVote $process, Executive $executive, Legislature $legislature): void
    {
        if ($process->status === MultiJurisdictionVote::STATUS_OPEN || ! Schema::hasTable('executive_alterations')) {
            return;
        }

        $alteration = ExecutiveAlteration::query()->where('process_id', (string) $process->id)->first();

        if ($alteration === null || $alteration->status !== ExecutiveAlteration::STATUS_OPEN) {
            return;
        }

        if ($process->status !== MultiJurisdictionVote::STATUS_PASSED) {
            $alteration->forceFill(['status' => ExecutiveAlteration::STATUS_FAILED, 'decided_at' => now()])->save();

            $this->audit->append(
                module: 'executive',
                event: 'executive.alteration_failed',
                payload: [
                    'executive_id' => (string) $executive->id,
                    'process_id' => (string) $process->id,
                    'alteration_id' => (string) $alteration->id,
                    'status' => $process->status,
                ],
                ref: 'F-LEG-015',
                jurisdictionId: (string) $legislature->jurisdiction_id,
            );

            $this->records->publish(
                kind: 'act',
                title: __('Executive office alteration not approved'),
                body: __('The constituent vote closed :status (:yes yes, :no no of :total; :required needed). The office keeps its current shape.', [
                    'status' => $process->status,
                    'yes' => (int) $process->yes_count,
                    'no' => (int) $process->no_count,
                    'total' => (int) $process->constituent_total,
                    'required' => (int) $process->required,
                ]),
                attrs: [
                    'jurisdiction_id' => (string) $legislature->jurisdiction_id,
                    'legislature_id' => (string) $legislature->id,
                    'via_form' => 'F-LEG-015',
                    'subject_type' => 'executives',
                    'subject_id' => (string) $executive->id,
                ],
            );

            return;
        }

        $payload = ['target_type' => (string) $alteration->target_type, 'member_count' => (int) $alteration->member_count];

        // The same scheduling call a passed conversion makes.
        $this->formation->scheduleConversionElection($executive, $legislature, $payload);

        $election = $this->pendingElection($executive);
        $matches = $election !== null && $this->raceMatches($election, $payload);

        $alteration->forceFill([
            'status' => $matches ? ExecutiveAlteration::STATUS_SCHEDULED : ExecutiveAlteration::STATUS_WAITING,
            'election_id' => $election?->id,
            'decided_at' => now(),
            'note' => $matches ? null : __('An office election with another shape was already pending. The change waits until it ends.'),
        ])->save();

        $this->audit->append(
            module: 'executive',
            event: 'executive.alteration_applied',
            payload: [
                'executive_id' => (string) $executive->id,
                'process_id' => (string) $process->id,
                'alteration_id' => (string) $alteration->id,
                'target_type' => $payload['target_type'],
                'member_count' => $payload['member_count'],
                'prior_type' => $alteration->prior_type,
                'election_id' => $election !== null ? (string) $election->id : null,
                'status' => $alteration->status,
            ],
            ref: 'F-LEG-015',
            jurisdictionId: (string) $legislature->jurisdiction_id,
        );

        $this->records->publish(
            kind: 'act',
            title: __('Executive office alteration approved'),
            body: trans_choice('{1} The constituent jurisdictions approved the change (:yes yes of :total; :required needed). The office becomes :type with :seats seat. The change takes effect when the office election is certified.|[2,*] The constituent jurisdictions approved the change (:yes yes of :total; :required needed). The office becomes :type with :seats seats. The change takes effect when the office election is certified.', (int) $payload['member_count'], [
                'yes' => (int) $process->yes_count,
                'total' => (int) $process->constituent_total,
                'required' => (int) $process->required,
                'type' => $payload['target_type'],
                'seats' => $payload['member_count'],
            ]),
            attrs: [
                'jurisdiction_id' => (string) $legislature->jurisdiction_id,
                'legislature_id' => (string) $legislature->id,
                'via_form' => 'F-LEG-015',
                'subject_type' => 'executives',
                'subject_id' => (string) $executive->id,
            ],
        );
    }

    /**
     * An office election has ended (certified). A passed alteration that
     * waited for it now applies: its own election is scheduled through the
     * conversion path. When the ended election already had the asked shape,
     * the alteration is in effect through it. Returns the alteration moved,
     * or null when none waited.
     */
    public function onOfficeElectionEnded(Executive $executive, Legislature $legislature, Election $ended): ?ExecutiveAlteration
    {
        if (! Schema::hasTable('executive_alterations')) {
            return null;
        }

        $alteration = ExecutiveAlteration::query()
            ->where('executive_id', (string) $executive->id)
            ->where('status', ExecutiveAlteration::STATUS_WAITING)
            ->orderBy('decided_at')
            ->orderBy('created_at')
            ->first();

        if ($alteration === null) {
            return null;
        }

        $payload = ['target_type' => (string) $alteration->target_type, 'member_count' => (int) $alteration->member_count];

        if ($this->raceMatches($ended, $payload)) {
            $election = $ended;
        } else {
            $this->formation->scheduleConversionElection($executive, $legislature, $payload);
            $election = $this->pendingElection($executive);
        }

        $matches = $election !== null && $this->raceMatches($election, $payload);

        if (! $matches) {
            return null;
        }

        $alteration->forceFill([
            'status' => ExecutiveAlteration::STATUS_SCHEDULED,
            'election_id' => (string) $election->id,
            'note' => null,
        ])->save();

        $this->audit->append(
            module: 'executive',
            event: 'executive.alteration_applied',
            payload: [
                'executive_id' => (string) $executive->id,
                'process_id' => (string) $alteration->process_id,
                'alteration_id' => (string) $alteration->id,
                'target_type' => $payload['target_type'],
                'member_count' => $payload['member_count'],
                'prior_type' => $alteration->prior_type,
                'election_id' => (string) $election->id,
                'after_election_id' => (string) $ended->id,
                'status' => $alteration->status,
            ],
            ref: 'F-LEG-015',
            jurisdictionId: (string) $legislature->jurisdiction_id,
        );

        return $alteration;
    }

    /**
     * The alterations of one office, newest first, for the office page.
     *
     * @return list<array<string, mixed>>
     */
    public function forOffice(Executive $executive, int $limit = 10): array
    {
        if (! Schema::hasTable('executive_alterations')) {
            return [];
        }

        $rows = ExecutiveAlteration::query()
            ->where('executive_id', (string) $executive->id)
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $processes = MultiJurisdictionVote::query()
            ->whereIn('id', $rows->pluck('process_id')->filter()->all())
            ->get()
            ->keyBy('id');

        $electionIds = $rows->pluck('election_id')->filter()->all();
        $elections = $electionIds === [] ? collect() : Election::query()
            ->whereIn('id', $electionIds)
            ->get()
            ->keyBy('id');

        return $rows->map(function (ExecutiveAlteration $row) use ($processes, $elections) {
            $process = $processes[$row->process_id] ?? null;
            $election = $row->election_id !== null ? ($elections[$row->election_id] ?? null) : null;
            $certified = $election !== null && in_array($election->status, [Election::STATUS_CERTIFIED, Election::STATUS_FINAL], true);

            return [
                'id' => (string) $row->id,
                'status' => $certified ? 'in_effect' : $row->status,
                'target_type' => $row->target_type,
                'member_count' => (int) $row->member_count,
                'prior_type' => $row->prior_type,
                'note' => $row->note,
                'proposed_at' => $row->created_at?->toDateString(),
                'decided_at' => $row->decided_at?->toDateString(),
                'process' => $process !== null ? [
                    'id' => (string) $process->id,
                    'status' => $process->status,
                    'total' => (int) $process->constituent_total,
                    'required' => (int) $process->required,
                    'yes' => (int) $process->yes_count,
                    'no' => (int) $process->no_count,
                ] : null,
                'election' => $election !== null ? [
                    'id' => (string) $election->id,
                    'href' => '/elections/'.$election->id,
                    'status' => $election->status,
                    'voting_closes_on' => $election->ranked_closes_at?->toDateString(),
                    'certified_on' => $election->certified_at?->toDateString(),
                ] : null,
            ];
        })->values()->all();
    }

    private function pendingElection(Executive $executive): ?Election
    {
        return Election::query()
            ->where('executive_id', (string) $executive->id)
            ->where('kind', Election::KIND_EXECUTIVE)
            ->whereNotIn('status', [Election::STATUS_FINAL, Election::STATUS_CANCELLED, Election::STATUS_CERTIFIED])
            ->orderByDesc('created_at')
            ->first();
    }

    /** True when the election's race has the shape the alteration asks for. */
    private function raceMatches(Election $election, array $payload): bool
    {
        $committee = $payload['target_type'] === Executive::TYPE_COMMITTEE;
        $kind = $committee ? ElectionRace::SEAT_KIND_EXEC_COMMITTEE : ElectionRace::SEAT_KIND_SINGLE;
        $seats = $committee ? (int) $payload['member_count'] : 1;

        $race = ElectionRace::query()->where('election_id', (string) $election->id)->first();

        return $race !== null && $race->seat_kind === $kind && (int) $race->seats === $seats;
    }
}
