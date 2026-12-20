<?php

namespace App\Services\Transcripts;

use App\Models\Motion;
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
}
