<?php

namespace App\Services\Powers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\ChamberVote;
use App\Models\ChamberVoteProposal;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Models\SettingChange;
use App\Services\AuditService;
use App\Services\ChamberVoteService;
use App\Services\EnactmentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * W-0715 and W-0716: two acts of reserved powers that ride the chamber vote.
 *
 *   war_declaration   F-LEG-045. Art. V §5: "by Super Majority vote of their Legislature".
 *                     The vote opens under committee_create, the supermajority class of the
 *                     vote type registry, the same registry-gap key the election board, union
 *                     and disintermediation acts use. The chamber engine snapshots the
 *                     threshold with ConstitutionalValidator::supermajority over ALL serving
 *                     members, one lane per chamber, so both chambers must agree.
 *   age_of_majority   F-LEG-047. Art. V §5 names no threshold, so the vote opens under
 *                     procedural_motion: an ordinary majority of all serving members, one
 *                     lane per chamber.
 *
 * The proposal and the vote are made the way ChamberActService::propose makes them. On
 * adoption ChamberActService::applyProposalAdoption calls adopt() here, in the same
 * transaction as the closing cast. A failed vote leaves a rejected proposal and changes nothing.
 */
class ReservedPowerActs
{
    public const KIND_WAR = 'war_declaration';

    public const KIND_AGE = 'age_of_majority';

    public const KINDS = [self::KIND_WAR, self::KIND_AGE];

    /** The vote type of each act, read from the registry in config/constitution/vote_types.php. */
    public const VOTE_TYPES = [self::KIND_WAR => 'committee_create', self::KIND_AGE => 'procedural_motion'];

    public function __construct(
        private readonly ChamberVoteService $votes,
        private readonly PowerRegistry $powers,
    ) {}

    /** @return array{proposal_id: string, vote_id: string} */
    public function proposeWar(Legislature $legislature, LegislatureMember $proposer, string $title, string $statement): array
    {
        $this->powers->assertMayUse('war_declaration', (string) $legislature->jurisdiction_id, 'F-LEG-045');

        return $this->propose($legislature, $proposer, self::KIND_WAR, ['title' => $title, 'statement' => $statement]);
    }

    /** @return array{proposal_id: string, vote_id: string} */
    public function proposeAge(Legislature $legislature, LegislatureMember $proposer, int $years): array
    {
        $this->powers->assertMayUse('age_of_majority', (string) $legislature->jurisdiction_id, 'F-LEG-047');
        AgeOfMajority::assertInBounds($years);

        return $this->propose($legislature, $proposer, self::KIND_AGE, ['value' => $years]);
    }

    /**
     * The effect of an adopted vote. Returns the [result_type, result_id] pair the adoption
     * dispatch records on the proposal.
     *
     * @return array{0: string, 1: string}
     */
    public function adopt(ChamberVoteProposal $proposal, ChamberVote $vote): array
    {
        $legislature = $proposal->legislature()->firstOrFail();
        $payload = (array) $proposal->payload;
        $jurisdictionId = (string) $legislature->jurisdiction_id;

        if ($proposal->proposal_kind === self::KIND_WAR) {
            // The tree may have changed while the vote was open: the check runs again.
            $this->powers->assertMayUse('war_declaration', $jurisdictionId, 'F-LEG-045');
            $title = (string) ($payload['title'] ?? __('Declaration of war'));
            $statement = (string) ($payload['statement'] ?? '');
            $law = app(EnactmentService::class)->enactDirect($legislature, 'ordinary', $title, $statement, $vote);
            $id = (string) Str::uuid();
            DB::table('war_declarations')->insert([
                'id' => $id,
                'jurisdiction_id' => $jurisdictionId,
                'legislature_id' => (string) $legislature->id,
                'proposal_id' => (string) $proposal->id,
                'vote_id' => (string) $vote->id,
                'law_id' => (string) $law->id,
                'title' => mb_substr($title, 0, 200),
                'statement' => $statement,
                'declared_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return ['war_declarations', $id];
        }

        if ($proposal->proposal_kind === self::KIND_AGE) {
            $this->powers->assertMayUse('age_of_majority', $jurisdictionId, 'F-LEG-047');
            $years = AgeOfMajority::assertInBounds($payload['value'] ?? null);
            $law = app(EnactmentService::class)->enactDirect(
                $legislature,
                'ordinary',
                __('Age of consent and majority: :years', ['years' => $years]),
                trans_choice('{1} The age of consent and majority in this jurisdiction and every place inside it is :years year, for all purposes except voting and standing for office. No age limits voting or standing for office (Art. V §5).|[2,*] The age of consent and majority in this jurisdiction and every place inside it is :years years, for all purposes except voting and standing for office. No age limits voting or standing for office (Art. V §5).', (int) $years, ['years' => $years]),
                $vote,
            );
            $ages = app(AgeOfMajority::class);
            $old = $ages->write($jurisdictionId, $years, (string) $law->id);
            SettingChange::create([
                'jurisdiction_id' => $jurisdictionId,
                'legislature_id' => (string) $legislature->id,
                'setting_key' => AgeOfMajority::KEY,
                'old_value' => $old,
                'new_value' => $years,
                'law_id' => (string) $law->id,
                'applied_at' => now(),
                'created_at' => now(),
            ]);
            app(AuditService::class)->append(
                module: 'settings',
                event: 'setting.applied',
                payload: ['setting_key' => AgeOfMajority::KEY, 'old_value' => $old, 'new_value' => $years, 'law_id' => (string) $law->id],
                ref: 'F-LEG-047',
                jurisdictionId: $jurisdictionId,
            );
            // The household minor marks follow the new age once the vote has committed.
            DB::afterCommit(fn () => app(MinorMarks::class)->refreshAll());

            return ['laws', (string) $law->id];
        }

        throw new ConstitutionalViolation(
            __('Unknown proposal kind [:kind].', ['kind' => (string) $proposal->proposal_kind]),
            'WF-SYS-04'
        );
    }

    /** @return array{proposal_id: string, vote_id: string} */
    private function propose(Legislature $legislature, LegislatureMember $proposer, string $kind, array $payload): array
    {
        $proposal = ChamberVoteProposal::create([
            'legislature_id' => (string) $legislature->id,
            'proposal_kind' => $kind,
            'payload' => $payload,
            'proposed_by_member_id' => (string) $proposer->id,
            'status' => ChamberVoteProposal::STATUS_OPEN,
        ]);

        $vote = $this->votes->open(
            bodyType: ChamberVote::BODY_LEGISLATURE,
            bodyId: (string) $legislature->id,
            voteType: self::VOTE_TYPES[$kind],
            votable: $proposal,
            stage: ChamberVote::STAGE_FLOOR,
            opener: $proposer,
        );

        $proposal->forceFill(['vote_id' => (string) $vote->id])->save();

        return ['proposal_id' => (string) $proposal->id, 'vote_id' => (string) $vote->id];
    }
}
