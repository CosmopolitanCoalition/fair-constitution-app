<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Domain\Forms\Handlers\Concerns\ResolvesChairActor;
use App\Models\CommitteeMeeting;
use App\Models\User;
use App\Services\Legislature\CommitteeService;

/**
 * F-CHR-005 — Committee Meeting Open (chamber ops §C.5). The chair (or the
 * acting alternate when the chair is absent) gavels a SCHEDULED meeting open.
 * A committee meeting is CALLED ahead of time (F-CHR-001, scheduled) and then
 * OPENED here — the point at which the hearing room's floor becomes live and
 * an agenda item can be taken up (LiveRoomController::agendaItems).
 *
 * Operator ruling committee-vote-needs-meeting (2026-12-19): a committee vote is
 * cast only in an open meeting. With `committee_id` and no `meeting_id` the chair
 * opens a meeting now in one act, also only for a vote.
 *
 * Operator ruling committee-no-chair (2026-12-19, night): when the chair and the alternate are
 * absent or their seats are vacant, and a majority of the members is present, the next member
 * in the rank order of the committee opens the meeting and presides for that day. The record
 * names that member (`chair_for_the_day`, committee_meetings.chair_for_day_member_id). The power
 * ends when the meeting closes.
 */
class CommitteeMeetingOpen implements FormHandler
{
    use ResolvesChairActor;

    public function __construct(private readonly CommitteeService $committees)
    {
    }

    public function module(): string
    {
        return 'legislature';
    }

    public function event(): string
    {
        return 'committee.meeting_opened';
    }

    public function requiredRoles(): array
    {
        // R-11: a seated member opens as chair for the day when the chair and the alternate are
        // absent (ruling committee-no-chair). The handler checks the office or the three conditions.
        return ['R-12', 'R-13', 'R-11'];
    }

    public function systemOnly(): bool
    {
        return false;
    }

    public function handle(?User $actor, array $payload): array
    {
        // Ruling committee-vote-needs-meeting (2026-12-19): with no meeting named, the chair
        // opens a meeting now, for example only for a vote (CommitteeService::openMeetingNow).
        if (($payload['meeting_id'] ?? null) === null && ($payload['committee_id'] ?? null) !== null) {
            $committee = $this->committeeFrom($payload, 'F-CHR-005');
            $forDay    = $this->chairForTheDay($actor, $committee);
            $chair     = $forDay ?? $this->chairActor($actor, $committee, $payload, 'F-CHR-005');
            $meeting   = $this->committees->openMeetingNow($committee, $chair, $forDay !== null);

            return [
                'committee_id' => (string) $committee->id,
                'meeting_id'   => (string) $meeting->id,
                'opened_by'    => (string) $chair->id,
                'opened_at'    => (string) $meeting->opened_at,
                'status'       => $meeting->status,
                'opened_now'   => true,
            ] + ($forDay !== null ? ['chair_for_the_day' => (string) $chair->id] : []);
        }

        $meeting = CommitteeMeeting::query()->find($payload['meeting_id'] ?? null);

        if ($meeting === null) {
            throw new ConstitutionalViolation(__('F-CHR-005 requires a valid meeting_id.'), 'CGA Forms Catalog');
        }

        $committee = $meeting->committee()->firstOrFail();
        $forDay    = $this->chairForTheDay($actor, $committee);
        $chair     = $forDay ?? $this->chairActor($actor, $committee, ['committee_id' => $committee->id] + $payload, 'F-CHR-005');

        if ($forDay !== null) {
            $meeting->forceFill(['chair_for_day_member_id' => (string) $chair->id])->save();
        }

        $meeting = $this->committees->openMeeting($meeting);

        return [
            'committee_id' => (string) $committee->id,
            'meeting_id'   => (string) $meeting->id,
            'opened_by'    => (string) $chair->id,
            'opened_at'    => (string) $meeting->opened_at,
            'status'       => $meeting->status,
        ] + ($forDay !== null ? ['chair_for_the_day' => (string) $chair->id] : []);
    }

    /**
     * Ruling committee-no-chair (operator, 2026-12-19, night): "A quorum of the members can meet.
     * The next member in rank order is the chair for the day." A seated member of the committee
     * who is not its chair or alternate opens the meeting when the service finds the three
     * conditions met (CommitteeService::assertChairForTheDay); the service refuses with the
     * reason when one is not. Returns null for the chair, the alternate and everyone else, who
     * go through the ordinary check.
     */
    private function chairForTheDay(?User $actor, \App\Models\Committee $committee): ?\App\Models\LegislatureMember
    {
        if ($actor === null) {
            return null;
        }

        $member = \App\Models\LegislatureMember::query()
            ->where('legislature_id', $committee->legislature_id)
            ->where('user_id', (string) $actor->getKey())
            ->whereIn('status', \App\Models\LegislatureMember::CURRENT_STATUSES)
            ->first();

        if ($member === null
            || in_array((string) $member->id, [(string) $committee->chair_member_id, (string) $committee->alternate_member_id], true)
            || ! in_array((string) $member->id, $this->committees->seatedMemberIds($committee), true)) {
            return null;
        }

        $this->committees->assertChairForTheDay($committee, $member);

        return $member;
    }
}
