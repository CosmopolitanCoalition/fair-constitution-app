<?php

namespace App\Services\Executive;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\ChamberVote;
use App\Models\ChamberVoteProposal;
use App\Models\Executive;
use App\Models\ExecutiveOrder;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Services\AuditService;
use App\Services\ChamberVoteService;
use App\Services\PublicRecordService;

/**
 * F-LEG-051: the legislature strikes an executive order.
 *
 * Operator ruling 2026-12-19, rubric `legislature-answers-order`: "a legislature should have
 * that power too". Before the ruling only a court could end an issued order (CourtPathService).
 *
 * Who: a serving member of the legislature of the order's place moves it.
 *
 * The vote: the ruling names no threshold, so the vote opens under procedural_motion, the vote
 * type of an unstated threshold: an ordinary majority of ALL serving members, one lane for each
 * chamber, so both chambers of a two-chamber legislature must agree. It is the threshold of the
 * comparable power: the legislature repeals a law, the act an order rests on, by the ordinary
 * majority of a bill. A strike of an order under a law needs no more than the repeal of the law.
 *
 * The effect, on adoption only: the order stops being in force from that moment, with the record
 * a court strike writes (status struck, struck_at, a public record of kind act, the chain entry
 * order.struck). The record names the legislature, the vote and the member who moved it. The
 * text, the issue date and the first record of the order stay.
 *
 * The proposal and the vote are made the way ChamberActService::propose makes them. On adoption
 * ChamberActService::applyProposalAdoption calls adopt() here, in the same transaction as the
 * closing cast. A failed vote leaves a rejected proposal and changes nothing.
 */
class OrderStrikeActs
{
    public const FORM = 'F-LEG-051';

    public const KIND = 'executive_order_strike';

    /** The vote type, read from the registry in config/constitution/vote_types.php. */
    public const VOTE_TYPE = 'procedural_motion';

    public const STRUCK_BY_LEGISLATURE = 'legislature';

    /** An order the legislature may strike: it has effect, or a court has it under review. */
    public const STRIKABLE = [ExecutiveOrder::STATUS_ISSUED, ExecutiveOrder::STATUS_UNDER_REVIEW];

    public function __construct(
        private readonly ChamberVoteService $votes,
        private readonly PublicRecordService $records,
        private readonly AuditService $audit,
    ) {}

    /** The legislature that may strike the order: the legislature of the place of the order's executive. */
    public static function placeOf(ExecutiveOrder $order): ?string
    {
        $place = Executive::query()->whereKey($order->executive_id)->value('jurisdiction_id');

        return $place !== null ? (string) $place : null;
    }

    /** The open strike proposal of an order, or null. */
    public static function openProposal(ExecutiveOrder $order): ?ChamberVoteProposal
    {
        return ChamberVoteProposal::query()
            ->where('proposal_kind', self::KIND)
            ->where('status', ChamberVoteProposal::STATUS_OPEN)
            ->where('payload->order_id', (string) $order->id)
            ->first();
    }

    /** @return array{proposal_id: string, vote_id: string} */
    public function propose(Legislature $legislature, LegislatureMember $proposer, ExecutiveOrder $order, string $reason): array
    {
        if (! in_array($order->status, self::STRIKABLE, true)) {
            throw new ConstitutionalViolation(
                __('Only an order in force can be struck (status: :status).', ['status' => (string) $order->status]),
                'Art. II §2 · operator ruling 2026-12-19'
            );
        }

        if (self::placeOf($order) !== (string) $legislature->jurisdiction_id) {
            throw new ConstitutionalViolation(
                __('An executive order is struck by the legislature of its own place.'),
                'Art. II §2 · operator ruling 2026-12-19'
            );
        }

        if (self::openProposal($order) !== null) {
            throw new ConstitutionalViolation(
                __('A vote to strike this order is open already.'),
                'CGA Forms Catalog (F-LEG-051)'
            );
        }

        $proposal = ChamberVoteProposal::create([
            'legislature_id' => $legislature->id,
            'proposal_kind' => self::KIND,
            'payload' => ['order_id' => (string) $order->id, 'order_no' => (string) ($order->order_no ?? ''), 'reason' => $reason],
            'proposed_by_member_id' => $proposer->id,
            'status' => ChamberVoteProposal::STATUS_OPEN,
        ]);

        $vote = $this->votes->open(
            bodyType: ChamberVote::BODY_LEGISLATURE,
            bodyId: (string) $legislature->id,
            voteType: self::VOTE_TYPE,
            votable: $proposal,
            stage: ChamberVote::STAGE_FLOOR,
            opener: $proposer,
        );

        $proposal->forceFill(['vote_id' => (string) $vote->id])->save();

        return ['proposal_id' => (string) $proposal->id, 'vote_id' => (string) $vote->id];
    }

    /**
     * The effect of an adopted vote. Returns the [result_type, result_id] pair the adoption
     * dispatch records on the proposal.
     *
     * @return array{0: string, 1: string}
     */
    public function adopt(ChamberVoteProposal $proposal, ChamberVote $vote): array
    {
        $payload = (array) $proposal->payload;
        $order = ExecutiveOrder::query()->whereKey((string) ($payload['order_id'] ?? ''))->lockForUpdate()->first();

        if ($order === null) {
            throw new ConstitutionalViolation(__('The order of this vote is not on record.'), 'CGA Forms Catalog (F-LEG-051)');
        }

        // The order ended another way while the vote was open (revoked, or struck by a court).
        // The vote stands as adopted and changes nothing: an ended order is not ended twice.
        if (! in_array($order->status, self::STRIKABLE, true)) {
            return ['executive_orders', (string) $order->id];
        }

        $legislature = $proposal->legislature()->firstOrFail();
        $jurisdictionId = (string) $legislature->jurisdiction_id;
        $mover = LegislatureMember::query()->find($proposal->proposed_by_member_id);
        $moverName = $mover?->user_id !== null ? (string) (\App\Models\User::query()->whereKey($mover->user_id)->value('name') ?? '') : '';

        // The order ends from this moment. Its text, its issue date and its record stay.
        $order->forceFill([
            'status' => ExecutiveOrder::STATUS_STRUCK,
            'struck_at' => now(),
            'struck_by' => self::STRUCK_BY_LEGISLATURE,
            'struck_vote_id' => (string) $vote->id,
        ])->save();

        $reason = trim((string) ($payload['reason'] ?? ''));

        $record = $this->records->publish(
            kind: 'act',
            title: sprintf('%s struck by the legislature', (string) ($order->order_no ?? $order->title)),
            body: trim(sprintf(
                "Struck by a vote of the legislature (F-LEG-051): an ordinary majority of all serving members in each chamber.%s\n\n%s",
                $moverName !== '' ? ' Moved by '.$moverName.'.' : '',
                $reason
            )),
            attrs: [
                'actor_user_id' => $mover?->user_id !== null ? (string) $mover->user_id : null,
                'jurisdiction_id' => $jurisdictionId,
                'legislature_id' => (string) $legislature->id,
                'via_form' => self::FORM,
                'subject_type' => 'executive_orders',
                'subject_id' => (string) $order->id,
            ],
        );

        $this->audit->append(
            module: 'executive',
            event: 'order.struck',
            payload: [
                'order_id' => (string) $order->id,
                'struck_by' => self::STRUCK_BY_LEGISLATURE,
                'legislature_id' => (string) $legislature->id,
                'vote_id' => (string) $vote->id,
                'proposal_id' => (string) $proposal->id,
                'proposed_by_member_id' => (string) $proposal->proposed_by_member_id,
                'struck_at' => $order->struck_at?->toIso8601String(),
                'record_id' => (string) $record->id,
            ],
            ref: self::FORM,
            jurisdictionId: $jurisdictionId,
        );

        return ['executive_orders', (string) $order->id];
    }
}
