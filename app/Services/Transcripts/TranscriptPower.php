<?php

namespace App\Services\Transcripts;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\Board;
use App\Models\BoardSeat;
use App\Models\ChamberVote;
use App\Models\Committee;
use App\Models\CommitteeSeat;
use App\Models\CourtCase;
use App\Models\LegislatureMember;
use App\Models\Motion;
use App\Models\Panel;
use App\Models\PanelJudge;
use App\Models\TranscriptPowerQuestion;
use App\Models\User;
use App\Services\ChamberVoteService;
use App\Services\Rooms\BoardRoomAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Work row W-1019 (operator ruling 2026-12-19, night, rubric public-transcript-off): "The
 * presiding person cannot turn off the transcript of a public body, unless the body gave that
 * power, and then the reason is entered in the record. Private and organization rooms set their
 * own rule."
 *
 * The one owner of the question "did this public body give its presiding person the power to stop
 * the transcript". Every read and write of transcript_off_powers is here.
 *
 *   The body of a room   a legislature (the chamber), a committee (the committee of the meeting),
 *                        a court (the court of the case), a public board (the board).
 *   A decision           one row: given or taken back, with the act of the body that decided it.
 *                        The last decision of a body is in force. No row means no power.
 *   Who decides          the body itself, by an act it adopted. A legislature decides by a motion
 *                        of kind transcript_power or transcript_power_end (F-LEG-007): the row is
 *                        written when the motion is saved as adopted (Motion::booted).
 *                        A committee and a public board decide by a vote of the body, and a court
 *                        by an order of the presiding judge of a seated panel (work row W-1076,
 *                        form F-CHR-007). The act is a row of transcript_power_questions.
 *
 * MeetingTranscripts::turnOff asks given() and holds the two refusals (no power, no reason).
 */
class TranscriptPower
{
    public const LEGISLATURE = 'legislature';

    public const COMMITTEE = 'committee';

    public const COURT = 'court';

    public const BOARD = 'board';

    /**
     * The body of a public room, or null when the room is not the room of a public body.
     *
     * @return array{0: string, 1: string}|null the kind and the id of the body
     */
    public function body(array $ref): ?array
    {
        if ($ref['private'] ?? true) {
            return null;
        }
        $id = (string) $ref['id'];

        return match ($ref['kind']) {
            'legislature' => [self::LEGISLATURE, $id],
            'board' => [self::BOARD, $id],
            'committee' => $this->named(self::COMMITTEE, 'committee_meetings', 'committee_id', $id),
            'court' => $this->named(self::COURT, 'cases', 'judiciary_id', $id),
            default => null,
        };
    }

    /** @return array{0: string, 1: string}|null */
    private function named(string $kind, string $table, string $column, string $id): ?array
    {
        $body = rescue(fn () => DB::table($table)->where('id', $id)->value($column), null, false);

        return $body === null ? null : [$kind, (string) $body];
    }

    /** True when the body of this room gave its presiding person the power, and did not take it back. */
    public function given(array $ref): bool
    {
        $body = $this->body($ref);
        if ($body === null) {
            return false;
        }

        return (bool) rescue(fn () => DB::table('transcript_off_powers')->where('body_kind', $body[0])->where('body_id', $body[1])
            ->orderByDesc('seq')->value('given'), false, false);
    }

    /** Writes one decision of a body. The act that decided it is named. */
    public function decide(string $bodyKind, string $bodyId, bool $given, string $sourceType, string $sourceId): void
    {
        DB::table('transcript_off_powers')->insert([
            'id' => (string) Str::uuid(), 'body_kind' => $bodyKind, 'body_id' => $bodyId, 'given' => $given,
            'source_type' => $sourceType, 'source_id' => $sourceId, 'decided_at' => now(), 'created_at' => now(),
        ]);
    }

    /** An adopted motion of a legislature gives the power to its presiding person, or takes it back. */
    public function decideByMotion(Motion $motion): void
    {
        $legislature = DB::table('legislature_sessions')->where('id', $motion->session_id)->value('legislature_id');
        if ($legislature === null) {
            return;
        }
        $this->decide(self::LEGISLATURE, (string) $legislature, $motion->kind === Motion::KIND_TRANSCRIPT_POWER, 'motions', (string) $motion->id);
    }

    // ── A committee, a court and a public board (work row W-1076, form F-CHR-007) ────────────

    private const CITATION = 'Art. II §2 · the record of a public body';

    /**
     * A seated member of a committee, or of a public board, opens the vote of the body on the
     * power: give it, or take it back. The vote is an ordinary majority of all serving members
     * of the body. A committee member casts with F-LEG-005, a board member with F-CHR-007.
     *
     * @return array{question_id: string, vote_id: string, body_kind: string, body_id: string, give: bool}
     */
    public function openVote(?User $actor, string $bodyKind, string $bodyId, bool $give): array
    {
        if ($actor === null) {
            throw new ConstitutionalViolation(__('A member of the body opens this vote. The system does not.'), self::CITATION);
        }
        if ($bodyKind === self::COMMITTEE) {
            $committee = Committee::query()->find($bodyId);
            $member = $committee === null ? null : LegislatureMember::query()->where('legislature_id', $committee->legislature_id)
                ->where('user_id', (string) $actor->getKey())->whereIn('status', LegislatureMember::CURRENT_STATUSES)->first();
            if ($member === null || ! CommitteeSeat::query()->where('committee_id', $bodyId)->where('member_id', $member->id)->live()->exists()) {
                throw new ConstitutionalViolation(__('Only a seated member of this committee opens a vote of the committee.'), self::CITATION);
            }
        } elseif ($bodyKind === self::BOARD) {
            $board = Board::query()->find($bodyId);
            if ($board === null || ! app(BoardRoomAccess::class)->isPublic($board)) {
                throw new ConstitutionalViolation(__('This is for a public board. A private board sets its own rule for its transcript.'), self::CITATION);
            }
            if (! BoardSeat::query()->where('board_id', $bodyId)->seated()->where('holder_user_id', (string) $actor->getKey())->exists()) {
                throw new ConstitutionalViolation(__('Only a seated member of this board opens a vote of the board.'), self::CITATION);
            }
            $member = null;
        } else {
            throw new ConstitutionalViolation(__('Name a committee or a public board.'), self::CITATION);
        }
        $this->assertChange($bodyKind, $bodyId, $give);
        if (TranscriptPowerQuestion::query()->where('body_kind', $bodyKind)->where('body_id', $bodyId)->where('status', TranscriptPowerQuestion::STATUS_OPEN)->lockForUpdate()->exists()) {
            throw new ConstitutionalViolation(__('This body already has an open vote on its transcript power. Cast your vote there.'), self::CITATION);
        }

        $question = TranscriptPowerQuestion::create(['body_kind' => $bodyKind, 'body_id' => $bodyId, 'give' => $give,
            'opened_by_user_id' => (string) $actor->getKey(), 'status' => TranscriptPowerQuestion::STATUS_OPEN]);
        $vote = app(ChamberVoteService::class)->open(
            bodyType: $bodyKind === self::COMMITTEE ? ChamberVote::BODY_COMMITTEE : ChamberVote::BODY_BOARD,
            bodyId: $bodyId,
            voteType: 'procedural_motion',
            votable: $question,
            stage: $bodyKind === self::COMMITTEE ? ChamberVote::STAGE_COMMITTEE : null,
            opener: $member,
        );
        $question->forceFill(['vote_id' => (string) $vote->id])->save();

        return ['question_id' => (string) $question->id, 'vote_id' => (string) $vote->id, 'body_kind' => $bodyKind, 'body_id' => $bodyId, 'give' => $give];
    }

    /**
     * A seated member of the board casts yes, no or abstain on the open question of the board.
     *
     * @return array{question_id: string, vote_id: string, value: string, vote_status: string, vote_outcome: ?string}
     */
    public function castBoard(?User $actor, string $questionId, string $value, ?string $seatId = null): array
    {
        $question = TranscriptPowerQuestion::query()->find($questionId);
        if ($actor === null || $question === null || $question->body_kind !== self::BOARD || $question->vote_id === null) {
            throw new ConstitutionalViolation(__('Name the open vote of a board on its transcript power.'), self::CITATION);
        }
        $seat = BoardSeat::query()->where('board_id', $question->body_id)->seated()->where('holder_user_id', (string) $actor->getKey())
            ->when($seatId !== null, fn ($q) => $q->whereKey($seatId))->orderBy('seat_no')->first();
        if ($seat === null) {
            throw new ConstitutionalViolation(__('Only a seated member of this board casts on its votes.'), self::CITATION);
        }
        $vote = ChamberVote::query()->findOrFail($question->vote_id);
        app(ChamberVoteService::class)->castBoardSeat($vote, $seat, $value, null, null, 'F-CHR-007');
        $vote->refresh();

        return ['question_id' => (string) $question->id, 'vote_id' => (string) $vote->id, 'value' => $value,
            'vote_status' => (string) $vote->status, 'vote_outcome' => $vote->outcome];
    }

    /**
     * The presiding judge of a seated panel of a case orders for the court of the case: the
     * power is given, or taken back. The order is the act.
     *
     * @return array{question_id: string, body_kind: string, body_id: string, give: bool, case_id: string}
     */
    public function orderByJudge(?User $actor, string $caseId, bool $give): array
    {
        $case = CourtCase::query()->find($caseId);
        $presides = $actor !== null && $case !== null && PanelJudge::query()
            ->whereHas('panel', fn ($q) => $q->where('case_id', $caseId)->where('status', Panel::STATUS_SEATED))
            ->where('user_id', (string) $actor->getKey())->where('is_presiding', true)
            ->where('status', PanelJudge::STATUS_SEATED)->where('screening_result', PanelJudge::SCREENING_CLEARED)->exists();
        if (! $presides || $case->judiciary_id === null) {
            throw new ConstitutionalViolation(__('Only the presiding judge of a seated panel of the case orders this for the court.'), self::CITATION);
        }
        $court = (string) $case->judiciary_id;
        $this->assertChange(self::COURT, $court, $give);
        $question = TranscriptPowerQuestion::create(['body_kind' => self::COURT, 'body_id' => $court, 'give' => $give, 'case_id' => $caseId,
            'opened_by_user_id' => (string) $actor->getKey(), 'status' => TranscriptPowerQuestion::STATUS_ADOPTED, 'decided_at' => now()]);
        $this->decide(self::COURT, $court, $give, 'transcript_power_questions', (string) $question->id);

        return ['question_id' => (string) $question->id, 'body_kind' => self::COURT, 'body_id' => $court, 'give' => $give, 'case_id' => $caseId];
    }

    /** The vote of a committee or of a board closed (ChamberVoteService, in the transaction of the close). */
    public function resolveVote(ChamberVote $vote, string $outcome): void
    {
        $question = TranscriptPowerQuestion::query()->whereKey($vote->votable_id)->lockForUpdate()->first();
        if ($question === null || $question->status !== TranscriptPowerQuestion::STATUS_OPEN) {
            return; // idempotent
        }
        $adopted = $outcome === ChamberVote::OUTCOME_ADOPTED;
        $question->forceFill(['status' => $adopted ? TranscriptPowerQuestion::STATUS_ADOPTED : TranscriptPowerQuestion::STATUS_FAILED, 'decided_at' => now()])->save();
        if ($adopted) {
            $this->decide((string) $question->body_kind, (string) $question->body_id, (bool) $question->give, 'transcript_power_questions', (string) $question->id);
        }
    }

    /** A body gives a power it has not given, and takes back only a power it gave. */
    private function assertChange(string $bodyKind, string $bodyId, bool $give): void
    {
        $has = (bool) DB::table('transcript_off_powers')->where('body_kind', $bodyKind)->where('body_id', $bodyId)->orderByDesc('seq')->value('given');
        if ($has === $give) {
            throw new ConstitutionalViolation($give
                ? __('This body already gave its presiding person the power to stop the transcript.')
                : __('This body gave no power to stop the transcript, so there is nothing to take back.'), self::CITATION);
        }
    }
}
