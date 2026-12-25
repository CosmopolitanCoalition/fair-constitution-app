<?php

namespace App\Services\Proceedings;

use App\Models\Board;
use App\Models\BoardSeat;
use App\Models\ChamberVote;
use App\Models\ChamberVoteTally;
use App\Models\CommitteeMeeting;
use App\Models\Motion;
use App\Models\Organization;
use App\Models\OrgMembership;
use App\Models\User;
use App\Models\VoteCast;
use App\Services\ChamberVoteService;
use App\Services\Household\HouseholdKit;
use App\Services\Organizations\OrgSettingsService;
use App\Services\SettingsResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Lane org-proceedings (W-0699). The own proceedings of an organization or a household, at any time
 * and with no constitutional clock: motions and the vote of each member, recorded meetings with
 * minutes, and internal disputes heard by members the body names.
 *
 * This class is an adapter. It does not count votes itself:
 *   - The thresholds come from ChamberVoteService::laneThresholds, which calls the protected
 *     quorum and supermajority methods. Unanimity asks for every member who may vote.
 *   - The result of a motion comes from ChamberVoteService::laneResult and ::voteOutcome, the same
 *     pure methods the chamber engine uses. The reason a motion failed uses ::laneFailureReason.
 *   - The words of a status reuse the constants of Motion, ChamberVote, VoteCast and CommitteeMeeting.
 * Government bodies keep their own engines. Nothing here changes them.
 *
 * Who takes part:
 *   - Organization: the members who may vote are its active members and its agent. Its officers
 *     are the agent and the seated members of its board. Seated board members also read the record.
 *   - Board (work row W-0892): the board of an organization holds its own meeting. The members who may
 *     vote are the people who hold its seats now, and the chair is its officer. It uses the decision
 *     rule and the public choice of its organization. A dispute is filed with the organization.
 *   - Household: the members who may vote are its adults (HouseholdKit::adults). Every active member
 *     reads and proposes. Who changes its rules is decided by HouseholdKit::refusal.
 *
 * Every write method is called from a form handler, inside the engine's transaction. A method
 * throws RuntimeException with a plain sentence when the act is refused.
 */
class BodyProceedings
{
    public const ORGANIZATION = 'organization';

    public const HOUSEHOLD = 'household';

    /** The board of an organization, by the id of the board. */
    public const BOARD = 'board';

    public const TYPES = [self::ORGANIZATION, self::HOUSEHOLD, self::BOARD];

    /** The decision rules a body may choose. The first is the default. */
    public const RULES = ['majority', 'supermajority', 'unanimity'];

    /** The record shows at most this many motions, meetings and cases. */
    private const RECORD_LIMIT = 50;

    public function __construct(private readonly OrgSettingsService $orgSettings) {}

    // -------------------------------------------------------------------------
    // The body and its people
    // -------------------------------------------------------------------------

    /**
     * The body, or null when it does not exist.
     *
     * @return array{type: string, id: string, name: string, jurisdiction_id: ?string, dissolved: bool, org: ?Organization}|null
     */
    public function body(string $type, string $id): ?array
    {
        if (! Str::isUuid($id)) {
            return null;
        }
        if ($type === self::ORGANIZATION) {
            $org = Organization::query()->find($id);
            if ($org === null) {
                return null;
            }

            return ['type' => $type, 'id' => (string) $org->id, 'name' => (string) $org->name,
                'jurisdiction_id' => $org->jurisdiction_id !== null ? (string) $org->jurisdiction_id : null,
                'dissolved' => (string) $org->status === Organization::STATUS_DISSOLVED, 'org' => $org];
        }
        if ($type === self::BOARD) {
            $board = Board::query()->find($id);
            $org = $board !== null && $board->boardable_type === Board::BOARDABLE_ORGANIZATIONS ? Organization::query()->find($board->boardable_id) : null;
            // Only the current board of the organization holds proceedings.
            if ($org === null || (string) $org->board_id !== (string) $board->id) {
                return null;
            }

            return ['type' => $type, 'id' => (string) $board->id, 'name' => (string) $org->name,
                'jurisdiction_id' => $org->jurisdiction_id !== null ? (string) $org->jurisdiction_id : null,
                'dissolved' => (string) $org->status === Organization::STATUS_DISSOLVED || $board->status === Board::STATUS_DISSOLVED, 'org' => $org];
        }
        if ($type === self::HOUSEHOLD && Schema::hasTable('households')) {
            $row = DB::table('households')->where('id', $id)->whereNull('deleted_at')->first(['id', 'name']);
            if ($row === null) {
                return null;
            }

            return ['type' => $type, 'id' => (string) $row->id, 'name' => (string) $row->name,
                'jurisdiction_id' => null, 'dissolved' => false, 'org' => null];
        }

        return null;
    }

    /** The body, or a refusal when it does not exist or was dissolved. */
    public function standingBody(string $type, string $id): array
    {
        $body = $this->body($type, $id);
        if ($body === null) {
            throw new RuntimeException($type === self::BOARD ? __('This board was not found.') : __('This organization or household was not found.'));
        }
        if ($body['dissolved']) {
            throw new RuntimeException(__('This organization was dissolved. It holds no more proceedings.'));
        }

        return $body;
    }

    /** @return list<string> the user ids who may vote on a motion of the body */
    public function voters(array $body): array
    {
        if ($body['type'] === self::HOUSEHOLD) {
            return app(HouseholdKit::class)->adults($body['id']);
        }
        if ($body['type'] === self::BOARD) {
            return array_values(array_unique($this->boardHolders($body)));
        }
        $org = $body['org'];
        $ids = OrgMembership::query()->where('organization_id', $body['id'])->where('status', OrgMembership::STATUS_ACTIVE)
            ->pluck('user_id')->map(fn ($v) => (string) $v)->all();
        if ($org !== null && $org->agent_user_id !== null) {
            $ids[] = (string) $org->agent_user_id;
        }

        return array_values(array_unique($ids));
    }

    /** @return list<string> the user ids who read the body's record and propose motions */
    public function members(array $body): array
    {
        if ($body['type'] === self::HOUSEHOLD) {
            return DB::table('household_members')->where('household_id', $body['id'])->where('status', 'active')
                ->pluck('user_id')->map(fn ($v) => (string) $v)->all();
        }

        return array_values(array_unique(array_merge($this->voters($body), $this->boardHolders($body))));
    }

    public function isMember(?string $userId, array $body): bool
    {
        return $userId !== null && in_array($userId, $this->members($body), true);
    }

    /** An officer names hearers of a dispute and closes a meeting someone else opened. */
    public function isOfficer(?string $userId, array $body): bool
    {
        if ($userId === null) {
            return false;
        }
        if ($body['type'] === self::HOUSEHOLD) {
            return app(HouseholdKit::class)->refusal($userId, $body['id'], 'set_preset', 'no') === null;
        }
        if ($body['type'] === self::BOARD) {
            return $this->isChair($userId, $body['id']);
        }
        $org = $body['org'];

        return ($org !== null && (string) $org->agent_user_id === $userId) || in_array($userId, $this->boardHolders($body), true);
    }

    // -------------------------------------------------------------------------
    // The body's own rules
    // -------------------------------------------------------------------------

    /** The decision rule of the body's motions. */
    public function rule(array $body): string
    {
        $rule = $body['type'] !== self::HOUSEHOLD
            ? $this->orgSettings->get($body['org'], 'motion_rule', self::RULES[0])
            : ($this->householdRules($body['id'])->motion_rule ?? self::RULES[0]);

        return in_array($rule, self::RULES, true) ? (string) $rule : self::RULES[0];
    }

    /**
     * True when the body chose public proceedings. A common good corporation is a public enterprise,
     * so its proceedings are public whatever it chooses.
     */
    public function isPublic(array $body): bool
    {
        if ($body['type'] !== self::HOUSEHOLD) {
            return self::organizationIsPublic($body['org']);
        }

        return (bool) ($this->householdRules($body['id'])->is_public ?? false);
    }

    /**
     * W-0697: true when an organization's board and group meetings are public. Private is the
     * default. A common good corporation is always public. The read is fresh on every call, so a
     * change back to private closes the room at the next read.
     */
    public static function organizationIsPublic(?Organization $org): bool
    {
        if ($org === null) {
            return false;
        }
        if ((bool) $org->is_cgc) {
            return true;
        }

        return (bool) app(OrgSettingsService::class)->get($org, 'meetings_public', false);
    }

    /** A household head (under its own preset) sets the motion rule and the public choice. */
    public function setHouseholdRules(User $by, string $householdId, string $rule, bool $public): array
    {
        $body = $this->standingBody(self::HOUSEHOLD, $householdId);
        if (! in_array($rule, self::RULES, true)) {
            throw new RuntimeException(__('Choose majority, supermajority or unanimity.'));
        }
        $refusal = app(HouseholdKit::class)->refusal((string) $by->id, $body['id'], 'set_preset', __('Only the head of the household changes how it decides.'));
        if ($refusal !== null) {
            throw new RuntimeException($refusal);
        }
        $row = $this->householdRules($body['id']);
        $values = ['motion_rule' => $rule, 'is_public' => $public, 'changed_by' => (string) $by->id, 'updated_at' => now()];
        if ($row === null) {
            DB::table('body_proceeding_rules')->insert($values + ['id' => (string) Str::uuid(), 'body_type' => self::HOUSEHOLD,
                'body_id' => $body['id'], 'created_at' => now()]);
        } else {
            DB::table('body_proceeding_rules')->where('id', $row->id)->update($values);
        }

        return ['body_type' => self::HOUSEHOLD, 'body_id' => $body['id'], 'motion_rule' => $rule, 'is_public' => $public];
    }

    /**
     * The quorum and the yes votes a motion needs. Majority and supermajority come from the
     * chamber engine's threshold method over all members who may vote. Unanimity needs every one.
     *
     * @return array{serving: int, quorum_required: int, required_yes: int}
     */
    public function thresholds(string $rule, int $serving, ?string $jurisdictionId): array
    {
        if ($rule === 'supermajority') {
            $fraction = $this->fraction($jurisdictionId);

            return $fraction === null
                ? ChamberVoteService::laneThresholds($serving, ChamberVote::BASIS_SUPERMAJORITY)
                : ChamberVoteService::laneThresholds($serving, ChamberVote::BASIS_SUPERMAJORITY, $fraction[0], $fraction[1]);
        }
        $thresholds = ChamberVoteService::laneThresholds($serving, ChamberVote::BASIS_MAJORITY);
        if ($rule === 'unanimity') {
            $thresholds['required_yes'] = $serving;
        }

        return $thresholds;
    }

    // -------------------------------------------------------------------------
    // Motions
    // -------------------------------------------------------------------------

    public function propose(User $by, string $type, string $id, string $text, ?string $meetingId = null): array
    {
        $body = $this->standingBody($type, $id);
        if (! $this->isMember((string) $by->id, $body)) {
            throw new RuntimeException(__('Only a member of this body proposes a motion.'));
        }
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > 4000) {
            throw new RuntimeException(__('Write the motion in 1 to 4000 characters.'));
        }
        if ($meetingId !== null && $meetingId !== '') {
            $meeting = DB::table('body_meetings')->where('id', $meetingId)->where('body_type', $type)->where('body_id', $body['id'])->first();
            if ($meeting === null || $meeting->status !== CommitteeMeeting::STATUS_OPEN) {
                throw new RuntimeException(__('That meeting is not open.'));
            }
        } else {
            $meetingId = null;
        }
        $voters = $this->voters($body);
        if ($voters === []) {
            throw new RuntimeException(__('This body has no member who may vote yet.'));
        }
        $rule = $this->rule($body);
        $t = $this->thresholds($rule, count($voters), $body['jurisdiction_id']);
        $motionId = (string) Str::uuid();
        DB::table('body_motions')->insert(['id' => $motionId, 'body_type' => $type, 'body_id' => $body['id'], 'meeting_id' => $meetingId,
            'text' => $text, 'proposed_by' => (string) $by->id, 'rule' => $rule, 'voters' => json_encode($voters), 'serving' => $t['serving'],
            'quorum_required' => $t['quorum_required'], 'required_yes' => $t['required_yes'], 'status' => ChamberVote::STATUS_OPEN,
            'opened_at' => now(), 'closes_at' => $this->closingTime($body['jurisdiction_id'] ?? null, now()),
            'created_at' => now(), 'updated_at' => now()]);

        return ['motion_id' => $motionId, 'body_type' => $type, 'body_id' => $body['id'], 'meeting_id' => $meetingId, 'rule' => $rule,
            'serving' => $t['serving'], 'quorum_required' => $t['quorum_required'], 'required_yes' => $t['required_yes'],
            'text_sha256' => hash('sha256', $text)];
    }

    /**
     * Ruling vote-closing-committee-board (operator, 2026-12-19, night): every vote of every body
     * has a closing time. A motion of an organization or a household closes the hours of the
     * body vote setting after it opens (the place of the body, or the default with no place).
     */
    private function closingTime(?string $jurisdictionId, \DateTimeInterface $openedAt): \Illuminate\Support\Carbon
    {
        return \Illuminate\Support\Carbon::parse($openedAt)
            ->addHours(app(ChamberVoteService::class)->closingHoursFor(ChamberVote::BODY_BOARD, $jurisdictionId));
    }

    /**
     * The clock closes the motions that are due (CloseDueChamberVotesJob, CLK-23), oldest first.
     * A member who did not vote counts as a no, the one rule of decide(). An open motion from
     * before the rule gets its closing time first, from its opening time. Bounded by $limit;
     * each motion closes by itself, so a stop costs one motion.
     *
     * @return array{closed: int, failed: int}
     */
    public function closeDueMotions(int $limit): array
    {
        $limit = max(1, $limit);
        foreach (DB::table('body_motions')->where('status', ChamberVote::STATUS_OPEN)->whereNull('closes_at')
            ->orderBy('id')->limit($limit)->get(['id', 'body_type', 'body_id', 'opened_at']) as $row) {
            $body = $this->body((string) $row->body_type, (string) $row->body_id);
            DB::table('body_motions')->where('id', $row->id)->whereNull('closes_at')
                ->update(['closes_at' => $this->closingTime($body['jurisdiction_id'] ?? null, \Illuminate\Support\Carbon::parse($row->opened_at))]);
        }

        $closed = $failed = 0;
        foreach (DB::table('body_motions')->where('status', ChamberVote::STATUS_OPEN)->whereNotNull('closes_at')
            ->where('closes_at', '<', now())->orderBy('closes_at')->orderBy('id')->limit($limit)->pluck('id') as $id) {
            try {
                $this->decide((string) $id);
                $closed++;
            } catch (\Throwable $e) {
                $failed++;
                \Illuminate\Support\Facades\Log::error('BodyProceedings: a due motion did not close', ['motion_id' => (string) $id, 'error' => $e->getMessage()]);
            }
        }

        return ['closed' => $closed, 'failed' => $failed];
    }

    public function vote(User $by, string $motionId, string $value): array
    {
        $motion = $this->openMotion($motionId);
        if (($motion->closes_at ?? null) !== null && now()->greaterThan(\Illuminate\Support\Carbon::parse($motion->closes_at))) {
            throw new RuntimeException(__('The closing time of this motion has passed. It closes with the votes already cast.'));
        }
        $voters = (array) json_decode((string) $motion->voters, true);
        if (! in_array((string) $by->id, $voters, true)) {
            throw new RuntimeException(__('Only a member who may vote on this motion votes on it.'));
        }
        if (! in_array($value, [VoteCast::VALUE_YES, VoteCast::VALUE_NO, VoteCast::VALUE_ABSTAIN], true)) {
            throw new RuntimeException(__('Vote yes, no or abstain.'));
        }
        if (DB::table('body_motion_votes')->where('motion_id', $motion->id)->where('user_id', (string) $by->id)->exists()) {
            throw new RuntimeException(__('You already voted on this motion. A vote is not changed.'));
        }
        DB::table('body_motion_votes')->insert(['id' => (string) Str::uuid(), 'motion_id' => $motion->id, 'user_id' => (string) $by->id,
            'value' => $value, 'cast_at' => now()]);
        DB::table('body_motions')->where('id', $motion->id)->increment($value);
        $out = ['motion_id' => (string) $motion->id, 'body_type' => (string) $motion->body_type, 'body_id' => (string) $motion->body_id, 'value' => $value];
        // The motion closes by itself when every member who may vote has voted.
        if (DB::table('body_motion_votes')->where('motion_id', $motion->id)->count() >= (int) $motion->serving) {
            $out['outcome'] = $this->decide((string) $motion->id)['outcome'];
        }

        return $out;
    }

    /** The proposer or an officer closes a motion at any time. A member who did not vote counts as a no. */
    public function close(User $by, string $motionId): array
    {
        $motion = $this->openMotion($motionId);
        $body = $this->standingBody((string) $motion->body_type, (string) $motion->body_id);
        if ((string) $motion->proposed_by !== (string) $by->id && ! $this->isOfficer((string) $by->id, $body)) {
            throw new RuntimeException(__('Only the member who proposed the motion or an officer closes it.'));
        }

        return $this->decide((string) $motion->id);
    }

    /** Counts a motion with the chamber engine's pure methods and records the result. */
    private function decide(string $motionId): array
    {
        $motion = DB::table('body_motions')->where('id', $motionId)->first();
        $present = DB::table('body_motion_votes')->where('motion_id', $motionId)->count();
        $result = ChamberVoteService::laneResult((int) $motion->serving, (int) $motion->quorum_required, (int) $motion->required_yes,
            $present, (int) $motion->yes, (int) $motion->no);
        // A body has no tie-break vote, so a tie is a failed motion.
        $adopted = ChamberVoteService::voteOutcome([ChamberVoteTally::LANE_ALL => $result]) === ChamberVote::OUTCOME_ADOPTED;
        $why = null;
        if (! $adopted) {
            $reason = ChamberVoteService::laneFailureReason($result + ['serving' => (int) $motion->serving, 'present' => $present,
                'yes' => (int) $motion->yes, 'required_yes' => (int) $motion->required_yes]);
            $why = match ($reason['code']) {
                'no_members' => __('Nobody could vote on it.'),
                'no_quorum' => __('Too few members voted. :present of :serving voted. :quorum_required must vote.', ['present' => $present, 'serving' => (int) $motion->serving, 'quorum_required' => (int) $motion->quorum_required]),
                default => trans_choice('{1} It got :yes yes vote. It needed :required_yes.|[2,*] It got :yes yes votes. It needed :required_yes.', (int) $motion->yes, ['yes' => (int) $motion->yes, 'required_yes' => (int) $motion->required_yes]),
            };
        }
        $status = $adopted ? Motion::STATUS_ADOPTED : Motion::STATUS_FAILED;
        DB::table('body_motions')->where('id', $motionId)->update(['status' => $status, 'why' => $why, 'decided_at' => now(), 'updated_at' => now()]);

        return ['motion_id' => $motionId, 'body_type' => (string) $motion->body_type, 'body_id' => (string) $motion->body_id, 'outcome' => $status,
            'yes' => (int) $motion->yes, 'no' => (int) $motion->no, 'abstain' => (int) $motion->abstain, 'present' => $present,
            'serving' => (int) $motion->serving, 'required_yes' => (int) $motion->required_yes];
    }

    private function openMotion(string $motionId): object
    {
        $motion = Str::isUuid($motionId) ? DB::table('body_motions')->where('id', $motionId)->first() : null;
        if ($motion === null || $motion->status !== ChamberVote::STATUS_OPEN) {
            throw new RuntimeException(__('That motion is not open.'));
        }

        return $motion;
    }

    // -------------------------------------------------------------------------
    // Meetings
    // -------------------------------------------------------------------------

    /** @param list<string> $agenda */
    public function openMeeting(User $by, string $type, string $id, string $title, array $agenda): array
    {
        $body = $this->standingBody($type, $id);
        if (! $this->isMember((string) $by->id, $body)) {
            throw new RuntimeException(__('Only a member of this body opens a meeting.'));
        }
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > 160) {
            throw new RuntimeException(__('Give the meeting a title of 1 to 160 characters.'));
        }
        $agenda = array_values(array_filter(array_map(fn ($line) => mb_substr(trim((string) $line), 0, 300), $agenda), fn ($line) => $line !== ''));
        if (count($agenda) > 30) {
            throw new RuntimeException(__('An agenda holds at most 30 lines.'));
        }
        if (DB::table('body_meetings')->where('body_type', $type)->where('body_id', $body['id'])->where('status', CommitteeMeeting::STATUS_OPEN)->exists()) {
            throw new RuntimeException(__('A meeting of this body is already open. Close it first.'));
        }
        $meetingId = (string) Str::uuid();
        DB::table('body_meetings')->insert(['id' => $meetingId, 'body_type' => $type, 'body_id' => $body['id'], 'title' => $title,
            'agenda' => json_encode($agenda), 'opened_by' => (string) $by->id, 'opened_at' => now(), 'status' => CommitteeMeeting::STATUS_OPEN,
            'created_at' => now(), 'updated_at' => now()]);

        return ['meeting_id' => $meetingId, 'body_type' => $type, 'body_id' => $body['id'], 'agenda_lines' => count($agenda)];
    }

    /** The member who opened the meeting or an officer closes it. Open motions of the meeting are counted first. */
    public function closeMeeting(User $by, string $meetingId): array
    {
        $meeting = Str::isUuid($meetingId) ? DB::table('body_meetings')->where('id', $meetingId)->first() : null;
        if ($meeting === null || $meeting->status !== CommitteeMeeting::STATUS_OPEN) {
            throw new RuntimeException(__('That meeting is not open.'));
        }
        $body = $this->standingBody((string) $meeting->body_type, (string) $meeting->body_id);
        if ((string) $meeting->opened_by !== (string) $by->id && ! $this->isOfficer((string) $by->id, $body)) {
            throw new RuntimeException(__('Only the member who opened the meeting or an officer closes it.'));
        }
        foreach (DB::table('body_motions')->where('meeting_id', $meeting->id)->where('status', ChamberVote::STATUS_OPEN)->pluck('id') as $open) {
            $this->decide((string) $open);
        }
        $closedAt = now();
        $minutes = $this->minutes($meeting, (string) $by->id, $closedAt);
        DB::table('body_meetings')->where('id', $meeting->id)->update(['status' => CommitteeMeeting::STATUS_ADJOURNED, 'closed_by' => (string) $by->id,
            'closed_at' => $closedAt, 'minutes' => $minutes, 'updated_at' => now()]);

        return ['meeting_id' => (string) $meeting->id, 'body_type' => (string) $meeting->body_type, 'body_id' => (string) $meeting->body_id,
            'motions' => DB::table('body_motions')->where('meeting_id', $meeting->id)->count(), 'minutes_sha256' => hash('sha256', $minutes)];
    }

    /** The minutes are written from the record: the agenda and each motion with its count and result. */
    private function minutes(object $meeting, string $closedBy, $closedAt): string
    {
        $motions = DB::table('body_motions')->where('meeting_id', $meeting->id)->orderBy('opened_at')->get();
        $names = $this->names(array_merge([(string) $meeting->opened_by, $closedBy], $motions->pluck('proposed_by')->all()));
        $lines = [__('Meeting: :title', ['title' => $meeting->title])];
        $lines[] = __('Opened :when by :names.', ['when' => $this->when($meeting->opened_at), 'names' => ($names[(string) $meeting->opened_by] ?? __('a member'))]);
        $lines[] = __('Closed :to_date_time_string UTC by :names.', ['to_date_time_string' => $closedAt->toDateTimeString(), 'names' => $names[$closedBy] ?? __('a member')]);
        $agenda = (array) json_decode((string) $meeting->agenda, true);
        $lines[] = '';
        $lines[] = $agenda === [] ? __('Agenda: none was written.') : __('Agenda:');
        foreach ($agenda as $i => $item) {
            $lines[] = ($i + 1).'. '.$item;
        }
        $lines[] = '';
        $lines[] = $motions->isEmpty() ? __('Motions: none.') : __('Motions:');
        foreach ($motions as $m) {
            $lines[] = __('- ":text", proposed by :name. Result: :result. Yes :yes, no :no, abstain :abstain. Rule: :rule, :required yes of :serving members needed.', [
                'text' => $m->text, 'name' => $names[(string) $m->proposed_by] ?? __('a member'), 'result' => \App\Support\CodeWords::of((string) $m->status), 'yes' => (int) $m->yes, 'no' => (int) $m->no, 'abstain' => (int) $m->abstain,
                'rule' => \App\Support\CodeWords::of((string) $m->rule), 'required' => (int) $m->required_yes, 'serving' => (int) $m->serving]);
        }

        return implode("\n", $lines);
    }

    // -------------------------------------------------------------------------
    // Internal disputes
    // -------------------------------------------------------------------------

    public function fileCase(User $by, string $type, string $id, string $title, string $statement, ?string $againstUserId): array
    {
        $body = $this->standingBody($type, $id);
        if (! $this->isMember((string) $by->id, $body)) {
            throw new RuntimeException(__('Only a member of this body files an internal dispute.'));
        }
        if ($type === self::BOARD) {
            throw new RuntimeException(__('A dispute is filed with the organization, not with its board.'));
        }
        $title = trim($title);
        $statement = trim($statement);
        if ($title === '' || mb_strlen($title) > 160 || $statement === '' || mb_strlen($statement) > 8000) {
            throw new RuntimeException(__('Give the dispute a title of 1 to 160 characters and a statement of 1 to 8000 characters.'));
        }
        if ($againstUserId !== null && $againstUserId !== '') {
            if ($againstUserId === (string) $by->id || ! $this->isMember($againstUserId, $body)) {
                throw new RuntimeException(__('A dispute names another member of this body, or nobody.'));
            }
        } else {
            $againstUserId = null;
        }
        $caseId = (string) Str::uuid();
        DB::table('body_cases')->insert(['id' => $caseId, 'body_type' => $type, 'body_id' => $body['id'], 'title' => $title, 'statement' => $statement,
            'filed_by' => (string) $by->id, 'against_user_id' => $againstUserId, 'status' => 'filed', 'created_at' => now(), 'updated_at' => now()]);

        return ['case_id' => $caseId, 'body_type' => $type, 'body_id' => $body['id']];
    }

    /** @param list<string> $hearers */
    public function nameHearers(User $by, string $caseId, array $hearers): array
    {
        $case = $this->bodyCase($caseId);
        if ($case->status === 'decided') {
            throw new RuntimeException(__('This dispute is already decided.'));
        }
        $body = $this->standingBody((string) $case->body_type, (string) $case->body_id);
        if (! $this->isOfficer((string) $by->id, $body)) {
            throw new RuntimeException(__('Only an officer of this body names who hears a dispute.'));
        }
        $hearers = array_values(array_unique(array_map('strval', $hearers)));
        if ($hearers === [] || count($hearers) > 9) {
            throw new RuntimeException(__('Name 1 to 9 members to hear the dispute.'));
        }
        $members = $this->members($body);
        foreach ($hearers as $hearer) {
            if (! in_array($hearer, $members, true)) {
                throw new RuntimeException(__('Every hearer must be a member of this body.'));
            }
            if ($hearer === (string) $case->filed_by || $hearer === (string) $case->against_user_id) {
                throw new RuntimeException(__('A side of the dispute does not hear it.'));
            }
        }
        DB::table('body_cases')->where('id', $case->id)->update(['hearers' => json_encode($hearers), 'hearers_named_by' => (string) $by->id,
            'status' => 'hearing', 'updated_at' => now()]);

        return ['case_id' => (string) $case->id, 'body_type' => (string) $case->body_type, 'body_id' => (string) $case->body_id, 'hearers' => count($hearers)];
    }

    /** A named hearer records the outcome. It binds the body only. It is not a court ruling. */
    public function decideCase(User $by, string $caseId, string $outcome): array
    {
        $case = $this->bodyCase($caseId);
        if ($case->status !== 'hearing') {
            throw new RuntimeException(__('This dispute has no hearers yet, or it is already decided.'));
        }
        $this->standingBody((string) $case->body_type, (string) $case->body_id);
        if (! in_array((string) $by->id, (array) json_decode((string) $case->hearers, true), true)) {
            throw new RuntimeException(__('Only a member named to hear this dispute records its outcome.'));
        }
        $outcome = trim($outcome);
        if ($outcome === '' || mb_strlen($outcome) > 8000) {
            throw new RuntimeException(__('Write the outcome in 1 to 8000 characters.'));
        }
        DB::table('body_cases')->where('id', $case->id)->update(['outcome' => $outcome, 'decided_by' => (string) $by->id, 'decided_at' => now(),
            'status' => 'decided', 'updated_at' => now()]);

        return ['case_id' => (string) $case->id, 'body_type' => (string) $case->body_type, 'body_id' => (string) $case->body_id, 'status' => 'decided'];
    }

    private function bodyCase(string $caseId): object
    {
        $case = Str::isUuid($caseId) ? DB::table('body_cases')->where('id', $caseId)->first() : null;
        if ($case === null) {
            throw new RuntimeException(__('That dispute was not found.'));
        }

        return $case;
    }

    // -------------------------------------------------------------------------
    // The page
    // -------------------------------------------------------------------------

    /**
     * What the proceedings page shows to one viewer. A member sees the whole record. A visitor or a
     * signed-in person who is not a member sees motions and meetings only when the body chose public.
     * Internal disputes are shown to members only.
     */
    public function view(array $body, ?User $viewer): array
    {
        $viewerId = $viewer !== null ? (string) $viewer->id : null;
        $member = $this->isMember($viewerId, $body);
        $public = $this->isPublic($body);
        $voters = $this->voters($body);
        $rule = $this->rule($body);
        $out = [
            'body' => ['type' => $body['type'], 'id' => $body['id'], 'name' => $body['name'], 'dissolved' => $body['dissolved']],
            'rule' => $rule,
            'rules' => self::RULES,
            'thresholds' => $this->thresholds($rule, count($voters), $body['jurisdiction_id']),
            'public' => $public,
            'public_fixed' => $body['type'] !== self::HOUSEHOLD && (bool) ($body['org']->is_cgc ?? false),
            'can' => [
                'read' => $member || $public,
                'propose' => $member && ! $body['dissolved'],
                'vote' => in_array((string) $viewerId, $voters, true),
                'officer' => $this->isOfficer($viewerId, $body),
                'member' => $member,
            ],
            'motions' => [], 'meetings' => [], 'cases' => [],
        ];
        if (! $out['can']['read']) {
            return $out;
        }
        $motions = DB::table('body_motions')->where('body_type', $body['type'])->where('body_id', $body['id'])
            ->orderByDesc('opened_at')->limit(self::RECORD_LIMIT)->get();
        $votes = $motions->isEmpty() ? collect() : DB::table('body_motion_votes')->whereIn('motion_id', $motions->pluck('id')->all())->orderBy('cast_at')->get();
        $meetings = DB::table('body_meetings')->where('body_type', $body['type'])->where('body_id', $body['id'])
            ->orderByDesc('opened_at')->limit(self::RECORD_LIMIT)->get();
        $cases = $member ? DB::table('body_cases')->where('body_type', $body['type'])->where('body_id', $body['id'])
            ->orderByDesc('created_at')->limit(self::RECORD_LIMIT)->get() : collect();
        $ids = array_merge($motions->pluck('proposed_by')->all(), $votes->pluck('user_id')->all(), $meetings->pluck('opened_by')->all(),
            $cases->pluck('filed_by')->all(), $cases->pluck('against_user_id')->all(), $member ? $this->members($body) : []);
        foreach ($cases as $case) {
            $ids = array_merge($ids, (array) json_decode((string) $case->hearers, true));
        }
        $names = $this->names($ids);
        $byMotion = $votes->groupBy('motion_id');
        foreach ($motions as $m) {
            $mine = $viewerId !== null ? $byMotion->get($m->id, collect())->firstWhere('user_id', $viewerId) : null;
            $out['motions'][] = ['id' => (string) $m->id, 'text' => (string) $m->text, 'meeting_id' => $m->meeting_id !== null ? (string) $m->meeting_id : null,
                'by' => $names[(string) $m->proposed_by] ?? '', 'rule' => (string) $m->rule, 'status' => (string) $m->status, 'why' => $m->why,
                'serving' => (int) $m->serving, 'required_yes' => (int) $m->required_yes, 'quorum_required' => (int) $m->quorum_required,
                'yes' => (int) $m->yes, 'no' => (int) $m->no, 'abstain' => (int) $m->abstain, 'opened_at' => $this->when($m->opened_at),
                'closes_at' => isset($m->closes_at) && $m->status === ChamberVote::STATUS_OPEN ? $this->when($m->closes_at) : null,
                'decided_at' => $m->decided_at !== null ? $this->when($m->decided_at) : null,
                'votes' => $byMotion->get($m->id, collect())->map(fn ($v) => ['name' => $names[(string) $v->user_id] ?? '', 'value' => (string) $v->value])->values()->all(),
                'may_vote' => $m->status === ChamberVote::STATUS_OPEN && $mine === null && in_array((string) $viewerId, (array) json_decode((string) $m->voters, true), true),
                'may_close' => $m->status === ChamberVote::STATUS_OPEN && ((string) $m->proposed_by === $viewerId || $out['can']['officer'])];
        }
        foreach ($meetings as $mt) {
            $out['meetings'][] = ['id' => (string) $mt->id, 'title' => (string) $mt->title, 'agenda' => (array) json_decode((string) $mt->agenda, true),
                'status' => (string) $mt->status, 'opened_by' => $names[(string) $mt->opened_by] ?? '', 'opened_at' => $this->when($mt->opened_at),
                'closed_at' => $mt->closed_at !== null ? $this->when($mt->closed_at) : null, 'minutes' => $mt->minutes,
                'may_close' => $mt->status === CommitteeMeeting::STATUS_OPEN && ((string) $mt->opened_by === $viewerId || $out['can']['officer'])];
        }
        foreach ($cases as $c) {
            $hearers = (array) json_decode((string) $c->hearers, true);
            $out['cases'][] = ['id' => (string) $c->id, 'title' => (string) $c->title, 'statement' => (string) $c->statement,
                'by' => $names[(string) $c->filed_by] ?? '', 'against' => $c->against_user_id !== null ? ($names[(string) $c->against_user_id] ?? '') : null,
                'hearers' => array_map(fn ($h) => $names[(string) $h] ?? '', $hearers), 'status' => (string) $c->status, 'outcome' => $c->outcome,
                'may_name_hearers' => $c->status !== 'decided' && $out['can']['officer'],
                'may_decide' => $c->status === 'hearing' && in_array((string) $viewerId, $hearers, true)];
        }
        if ($member) {
            $out['people'] = array_map(fn ($id) => ['id' => $id, 'name' => $names[$id] ?? ''], $this->members($body));
        }

        return $out;
    }

    // -------------------------------------------------------------------------

    /** True when the person holds the chair's seat of the board now. The seat the board names is the chair. */
    private function isChair(string $userId, string $boardId): bool
    {
        $seat = Board::query()->whereKey($boardId)->value('chair_seat_id');

        return $seat !== null && BoardSeat::query()->whereKey($seat)->where('board_id', $boardId)->where('status', BoardSeat::STATUS_SEATED)
            ->where('holder_user_id', $userId)->exists();
    }

    /** @return list<string> the users holding a seated seat on the organization's current board */
    private function boardHolders(array $body): array
    {
        $org = $body['org'];
        if ($org === null || $org->board_id === null || ! Schema::hasTable('board_seats')) {
            return [];
        }

        return BoardSeat::query()->where('board_id', (string) $org->board_id)->where('status', BoardSeat::STATUS_SEATED)
            ->whereNotNull('holder_user_id')->pluck('holder_user_id')->map(fn ($v) => (string) $v)->all();
    }

    private function householdRules(string $householdId): ?object
    {
        if (! Schema::hasTable('body_proceeding_rules')) {
            return null;
        }

        return DB::table('body_proceeding_rules')->where('body_type', self::HOUSEHOLD)->where('body_id', $householdId)->first();
    }

    /** The supermajority fraction of the body's place, or null to use the engine's own default. */
    private function fraction(?string $jurisdictionId): ?array
    {
        if ($jurisdictionId === null || ! Schema::hasTable('constitutional_settings') || ! Schema::hasTable('jurisdictions')) {
            return null;
        }
        $settings = app(SettingsResolver::class);
        $numerator = $settings->resolve($jurisdictionId, 'supermajority_numerator');
        $denominator = $settings->resolve($jurisdictionId, 'supermajority_denominator');

        return $numerator !== null && $denominator !== null && (int) $denominator > 0 ? [(int) $numerator, (int) $denominator] : null;
    }

    /** @return array<string, string> display names by user id, for a short list of ids */
    private function names(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $ids))));
        if ($ids === []) {
            return [];
        }

        return DB::table('users')->whereIn('id', $ids)->get(['id', 'name', 'display_name'])
            ->mapWithKeys(fn ($u) => [(string) $u->id => (string) ($u->display_name ?: $u->name)])->all();
    }

    private function when($value): string
    {
        return \Illuminate\Support\Carbon::parse($value)->toDateTimeString().' UTC';
    }
}
