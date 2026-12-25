<?php

namespace App\Services\Flows\Civic;

use App\Models\ChamberVote;
use App\Models\CommitteeMeeting;
use App\Models\Organization;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Organizations\OrgRestructureService;
use App\Services\Proceedings\BodyProceedings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Work row W-0898: the services of the flow `organization-meeting`
 * (resources/flows/organization-meeting.json). A member of an organization does the organization's
 * own business: a motion at a meeting (F-ORG-013, F-ORG-012), an internal dispute (F-ORG-014) or a
 * change of its structure (F-ORG-009). Every act is the form the proceedings page files, and the
 * form decides who may. BodyProceedings and OrgRestructureService own the rules and the counts.
 *
 * Reads:
 *   om.orgs    the organization of the run (its subject), else the organizations the person belongs
 *              to: a member, the agent, or a person on the board. Each says if a meeting is open and
 *              keeps two values for the steps after it: `meeting` (open or none) and `change` (open
 *              or none, a change of structure that waits for consent).
 *   om.people  the other members of the chosen organization, for a dispute that names a person.
 *   om.now     live. The meeting that is open, its motions, the person's own next step.
 *   om.minutes the minutes of the newest closed meeting.
 *   om.case    the newest dispute the person filed there, and where it stands.
 *   om.change  the newest change of structure, who agreed and what the rule needs.
 *
 * Acts (each names the organization in `organization_id`):
 *   om.open, om.close          F-ORG-013
 *   om.propose, om.vote        F-ORG-012, always in the open meeting
 *   om.dispute                 F-ORG-014 {action: file}
 *   om.restructure             F-ORG-009: asks for the structure, or agrees to the change that already waits
 *   om.consent                 F-ORG-009 {action: consent}, a move of a sample owner
 *   om.hear, om.decide         moves of the sample people of a practice run: an officer names a hearer,
 *                              and the hearer records the outcome (F-ORG-014). Practice only.
 */
final class OrganizationMeetingGuide
{
    public const KEYS = [
        'om_none', 'gate_practice', 'om_org', 'om_org_open', 'om_org_quiet', 'om_org_change', 'om_people_none', 'om_person',
        'om_meeting_none', 'om_meeting_open', 'om_agenda', 'om_no_motion', 'om_motion', 'om_votes', 'om_vote_cast', 'om_motion_done',
        'om_result_adopted', 'om_result_failed', 'om_next_meeting', 'om_next_motion', 'om_next_vote', 'om_next_wait',
        'om_m_none', 'om_m_title', 'om_m_text', 'om_case_none', 'om_case_title', 'om_case_filed', 'om_case_hearing', 'om_case_decided', 'om_case_court',
        'om_change_none', 'om_change_line', 'om_change_count', 'om_change_unanimity', 'om_change_unit_majority', 'om_change_holder_majority',
        'om_change_waits', 'om_change_adopted', 'om_no_stake',
        'om_s_stock', 'om_s_partnership', 'om_s_equal_partnership', 'om_s_member_owned', 'om_s_worker_owned', 'om_s_nonprofit', 'om_s_employee_owned',
    ];

    public function __construct(private readonly BodyProceedings $proceedings) {}

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        return match ($id) {
            'om.orgs' => $this->orgs($holder, $payload),
            'om.people' => $this->people($holder, $payload),
            'om.now' => $this->now($holder, $payload),
            'om.minutes' => $this->minutes($holder, $payload),
            'om.case' => $this->dispute($holder, $payload),
            'om.change' => $this->change($holder, $payload),
            'om.open' => $this->open($holder, $payload),
            'om.close' => $this->inMeeting($holder, $payload, 'F-ORG-013', ['action' => 'close']),
            'om.propose' => $this->inMeeting($holder, $payload, 'F-ORG-012', ['action' => 'propose', 'text' => (string) ($payload['text'] ?? '')]),
            'om.vote' => $this->vote($holder, $payload),
            'om.dispute' => $this->file('F-ORG-014', $holder, $payload, ['action' => 'file', 'title' => (string) ($payload['title'] ?? ''),
                'statement' => (string) ($payload['statement'] ?? ''), 'against_user_id' => $this->named($holder, $payload)]),
            'om.restructure' => $this->restructure($holder, $payload),
            'om.consent' => $this->consent($holder, $payload),
            'om.hear' => $this->hear($holder, $payload),
            'om.decide' => $this->decide($holder, $payload),
        };
    }

    // ------------------------------------------------------------------ reads

    private function orgs(FlowHolder $holder, array $payload): array
    {
        $uid = $holder->isPerson() ? (string) $holder->userId() : null;
        $subject = (array) ($payload['subject'] ?? []);
        $id = $subject['id'] ?? null;
        if ($uid === null || (isset($subject['kind']) && $subject['kind'] !== 'organization')) {
            return $this->none();
        }
        $ids = is_string($id) && Str::isUuid($id) ? [strtolower($id)] : $this->mine($uid);
        $items = [];
        foreach (Organization::query()->whereIn('id', $ids)->where('status', Organization::STATUS_ACTIVE)->where('type', '!=', Organization::TYPE_HOUSEHOLD)
            // In practice only the sample organizations are read.
            ->when(Rehearsal::open(), fn ($q) => $q->where('slug', 'like', 'practice-%'))
            ->orderBy('name')->orderBy('id')->limit(20)->get() as $org) {
            $body = $this->proceedings->body(BodyProceedings::ORGANIZATION, (string) $org->id);
            if ($body === null || ! $this->proceedings->isMember($uid, $body)) {
                continue;
            }
            $meeting = $this->meeting((string) $org->id);
            $change = $this->openChange((string) $org->id);
            $items[] = ['id' => (string) $org->id, 'name' => (string) $org->name, 'line' => self::line('om_org', ['name' => (string) $org->name]),
                'lines' => array_values(array_filter([
                    $meeting === null ? self::line('om_org_quiet') : self::line('om_org_open', ['title' => (string) $meeting->title]),
                    $change === null ? null : self::line('om_org_change'),
                ])),
                'keep' => ['meeting' => $meeting === null ? 'none' : 'open', 'change' => $change === null ? 'none' : 'open']];
        }

        return $items === [] ? $this->none() : ['status' => 'read', 'words' => '', 'who' => ['R-24'], 'found' => true, 'may_act' => true, 'open' => true,
            'items' => $items, 'lines' => []];
    }

    /** @return list<string> the organizations the person belongs to: a member, the agent, or a person on the board */
    private function mine(string $uid): array
    {
        $ids = DB::table('org_memberships')->where('user_id', $uid)->where('status', 'active')->whereNull('deleted_at')->limit(50)->pluck('organization_id')
            ->merge(DB::table('organizations')->where('agent_user_id', $uid)->whereNull('deleted_at')->limit(50)->pluck('id'))
            ->merge(DB::table('board_seats as s')->join('boards as b', 'b.id', '=', 's.board_id')->where('s.holder_user_id', $uid)->where('s.status', 'seated')
                ->whereNull('s.deleted_at')->where('b.boardable_type', 'organizations')->limit(50)->pluck('b.boardable_id'));

        return $ids->map(fn ($v) => (string) $v)->unique()->values()->all();
    }

    private function none(): array
    {
        return ['status' => 'read', 'words' => '', 'who' => ['R-24'], 'found' => false, 'may_act' => false, 'open' => false, 'offer_practice' => true,
            'why' => 'none', 'items' => [], 'lines' => [self::line('om_none'), self::line('gate_practice')]];
    }

    private function people(FlowHolder $holder, array $payload): array
    {
        $body = $this->read($holder, $payload);
        $ids = $body === null ? [] : array_values(array_diff($this->proceedings->members($body), [(string) $holder->userId()]));
        $people = $ids === [] ? collect() : DB::table('users')->whereIn('id', array_slice($ids, 0, 500))->orderBy('name')->orderBy('id')->limit(100)->get(['id', 'name', 'display_name']);

        return ['status' => 'read', 'found' => $people->isNotEmpty(), 'lines' => $people->isEmpty() ? [self::line('om_people_none')] : [],
            'items' => $people->map(function ($u) {
                $name = (string) ($u->display_name ?: $u->name);

                return ['id' => (string) $u->id, 'name' => $name, 'line' => self::line('om_person', ['name' => $name]), 'lines' => []];
            })->all()];
    }

    private function now(FlowHolder $holder, array $payload): array
    {
        $body = $this->read($holder, $payload);
        if ($body === null) {
            return ['status' => 'read', 'found' => false, 'lines' => [self::line('om_none')]];
        }
        $meeting = $this->meeting($body['id']);
        if ($meeting === null) {
            return ['status' => 'read', 'found' => true, 'meeting' => 'none', 'next' => 'om_next_meeting',
                'lines' => [...$this->lastResult($body['id']), self::line('om_meeting_none'), self::line('om_next_meeting')]];
        }
        $lines = [self::line('om_meeting_open', ['title' => (string) $meeting->title])];
        $agenda = (array) json_decode((string) $meeting->agenda, true);
        if ($agenda !== []) {
            $lines[] = self::line('om_agenda', ['items' => implode('; ', $agenda)]);
        }
        $motions = $this->motions($meeting);
        $waits = false;
        foreach ($motions->where('status', ChamberVote::STATUS_OPEN) as $m) {
            $lines[] = self::line('om_motion', ['text' => (string) $m->text]);
            $lines[] = self::line('om_votes', ['yes' => (int) $m->yes, 'no' => (int) $m->no, 'abstain' => (int) $m->abstain,
                'needed' => (int) $m->required_yes, 'count' => (int) $m->required_yes, 'serving' => (int) $m->serving]);
            if ($this->mayVote($m, (string) $holder->userId())) {
                $waits = true;
            } else {
                $lines[] = self::line('om_vote_cast');
            }
        }
        $open = count($lines) > 1 && $motions->where('status', ChamberVote::STATUS_OPEN)->isNotEmpty();
        if (! $open) {
            array_push($lines, ...($motions->isEmpty() ? [self::line('om_no_motion')] : [$this->done($motions->last())]));
        }
        $next = $waits ? 'om_next_vote' : ($open ? 'om_next_wait' : 'om_next_motion');

        return ['status' => 'read', 'found' => true, 'meeting' => 'open', 'motion_open' => $open, 'next' => $next, 'lines' => [...$lines, self::line($next)]];
    }

    /** The result of the newest motion of the organization that is decided, when there is one. */
    private function lastResult(string $org): array
    {
        $m = DB::table('body_motions')->where('body_type', BodyProceedings::ORGANIZATION)->where('body_id', $org)->whereNotNull('decided_at')
            ->orderByDesc('decided_at')->orderByDesc('id')->first();

        return $m === null ? [] : [$this->done($m)];
    }

    private function done(object $m): array
    {
        return self::line('om_motion_done', ['text' => (string) $m->text, 'yes' => (int) $m->yes, 'no' => (int) $m->no],
            ['result' => $m->status === 'adopted' ? 'om_result_adopted' : 'om_result_failed']);
    }

    private function minutes(FlowHolder $holder, array $payload): array
    {
        $body = $this->read($holder, $payload);
        $last = $body === null ? null : DB::table('body_meetings')->where('body_type', BodyProceedings::ORGANIZATION)->where('body_id', $body['id'])
            ->whereNotNull('minutes')->orderByDesc('closed_at')->orderByDesc('id')->first(['title', 'minutes']);
        if ($last === null) {
            return ['status' => 'read', 'found' => false, 'lines' => [self::line('om_m_none')]];
        }

        return ['status' => 'read', 'found' => true, 'minutes' => (string) $last->minutes, 'lines' => [self::line('om_m_title', ['title' => (string) $last->title]),
            self::line('om_m_text', ['text' => mb_substr((string) $last->minutes, 0, 6000)])]];
    }

    private function dispute(FlowHolder $holder, array $payload): array
    {
        $body = $this->read($holder, $payload);
        $case = $body === null ? null : DB::table('body_cases')->where('body_type', BodyProceedings::ORGANIZATION)->where('body_id', $body['id'])
            ->where('filed_by', (string) $holder->userId())->orderByDesc('created_at')->orderByDesc('id')->first();
        if ($case === null) {
            return ['status' => 'read', 'found' => false, 'lines' => [self::line('om_case_none'), self::line('om_case_court')]];
        }
        $where = match ((string) $case->status) {
            'decided' => self::line('om_case_decided', ['outcome' => (string) $case->outcome]),
            'hearing' => self::line('om_case_hearing', ['n' => count((array) json_decode((string) $case->hearers, true))]),
            default => self::line('om_case_filed'),
        };

        return ['status' => 'read', 'found' => true, 'case' => (string) $case->status,
            'lines' => [self::line('om_case_title', ['title' => (string) $case->title]), $where, self::line('om_case_court')]];
    }

    private function change(FlowHolder $holder, array $payload): array
    {
        $body = $this->read($holder, $payload);
        $row = $body === null ? null : DB::table('org_restructures')->where('organization_id', $body['id'])->whereNull('deleted_at')
            ->orderByDesc('created_at')->orderByDesc('id')->first();
        $stake = $body !== null && DB::table('org_ownership_stakes')->where('organization_id', $body['id'])->where('holder_type', 'users')
            ->where('holder_id', (string) $holder->userId())->whereNull('ended_at')->exists();
        $lines = $stake ? [] : [self::line('om_no_stake')];
        if ($row === null) {
            return ['status' => 'read', 'found' => false, 'lines' => [self::line('om_change_none'), ...$lines]];
        }
        $tally = app(OrgRestructureService::class)->tally((string) $row->id);

        return ['status' => 'read', 'found' => true, 'change' => (string) $row->status, 'lines' => [
            self::line('om_change_line', [], ['from' => 'om_s_'.$row->from_structure, 'to' => 'om_s_'.$row->to_structure]),
            self::line('om_change_count', ['have' => (int) $tally['consented'], 'of' => (int) $tally['holders']]),
            self::line('om_change_'.$tally['rule']),
            self::line($row->status === 'adopted' ? 'om_change_adopted' : 'om_change_waits'), ...$lines]];
    }

    // ------------------------------------------------------------------- acts

    private function open(FlowHolder $holder, array $payload): array
    {
        $title = trim((string) ($payload['title'] ?? ''));
        $agenda = array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) ($payload['agenda'] ?? '')) ?: []), fn ($l) => $l !== ''));

        return $this->file('F-ORG-013', $holder, $payload, ['action' => 'open', 'title' => $title !== '' ? $title : __('Members meeting'), 'agenda' => $agenda]);
    }

    /** An act that belongs to the open meeting. With none open, nothing is filed and the person is told. */
    private function inMeeting(FlowHolder $holder, array $payload, string $form, array $values): array
    {
        $org = $this->orgId($payload);
        $meeting = $org === null ? null : $this->meeting($org);

        return $org !== null && $meeting === null ? $this->refused($form, __('No meeting of this organization is open now. Open one first.'))
            : $this->file($form, $holder, $payload, $values + ['meeting_id' => $meeting?->id]);
    }

    private function vote(FlowHolder $holder, array $payload): array
    {
        $org = $this->orgId($payload);
        $meeting = $org === null ? null : $this->meeting($org);
        $open = $meeting === null ? collect() : $this->motions($meeting)->where('status', ChamberVote::STATUS_OPEN);
        // The person's own motion first, then the oldest one that waits for them.
        $uid = (string) $holder->userId();
        $waits = $open->filter(fn ($m) => $this->mayVote($m, $uid));
        $motion = $waits->first(fn ($m) => (string) $m->proposed_by === $uid) ?? $waits->first() ?? $open->first();

        return $org !== null && $motion === null ? $this->refused('F-ORG-012', __('No motion waits for your vote now.'))
            : $this->file('F-ORG-012', $holder, $payload, ['action' => 'vote', 'motion_id' => $motion?->id, 'value' => (string) ($payload['value'] ?? '')]);
    }

    /** The member a dispute is about. A sample person has a new id on each request, so practice finds them by name (AgreementGuide). */
    private function named(FlowHolder $holder, array $payload): ?string
    {
        $id = is_string($payload['against_user_id'] ?? null) && Str::isUuid($payload['against_user_id']) ? $payload['against_user_id'] : null;
        if ($id === null || ! Rehearsal::open()) {
            return $id;
        }
        $org = $this->orgId($payload);
        $body = $org === null ? null : $this->proceedings->body(BodyProceedings::ORGANIZATION, $org);
        $members = $body === null ? [] : $this->proceedings->members($body);
        $sample = in_array($id, $members, true) ? $id : DB::table('users')->whereIn('id', $members)->where('name', (string) ($payload['against_name'] ?? ''))->value('id');

        return $sample !== null ? (string) $sample : $id;
    }

    /** One change waits at a time. With one waiting, the owner agrees to it; with none, the owner asks for the structure. */
    private function restructure(FlowHolder $holder, array $payload): array
    {
        $org = $this->orgId($payload);
        if ($org !== null && $this->openChange($org) !== null) {
            // The person saw no change that waited and chose a structure: they do not agree to another one unseen.
            return ($payload['to_structure'] ?? null) === null ? $this->consent($holder, $payload)
                : $this->refused('F-ORG-009', __('A change of structure now waits for the owners. Start this guide again to see it.'));
        }

        return $this->file('F-ORG-009', $holder, $payload, ['action' => 'propose', 'to_structure' => str_replace('-', '_', (string) ($payload['to_structure'] ?? ''))]);
    }

    private function consent(FlowHolder $holder, array $payload): array
    {
        $org = $this->orgId($payload);

        return $this->file('F-ORG-009', $holder, $payload, ['action' => 'consent', 'restructure_id' => $org === null ? null : $this->openChange($org)]);
    }

    /** The sample agent names one sample member to hear the newest dispute. Practice only. */
    private function hear(FlowHolder $holder, array $payload): array
    {
        $case = $this->sampleCase($payload, 'filed');
        $hearer = $payload['hearer_id'] ?? null;

        return $case === null ? $this->refused('F-ORG-014', __('A guide names a hearer only on a sample organization in practice.'))
            : $this->file('F-ORG-014', $holder, $payload, ['action' => 'name_hearers', 'case_id' => $case, 'hearers' => is_string($hearer) ? [$hearer] : []]);
    }

    /** The sample hearer records the outcome. Practice only. */
    private function decide(FlowHolder $holder, array $payload): array
    {
        $case = $this->sampleCase($payload, 'hearing');

        return $case === null ? $this->refused('F-ORG-014', __('A guide records an outcome only on a sample organization in practice.'))
            : $this->file('F-ORG-014', $holder, $payload, ['action' => 'decide', 'case_id' => $case, 'outcome' => (string) ($payload['outcome'] ?? '')]);
    }

    // ---------------------------------------------------------------- helpers

    private function sampleCase(array $payload, string $status): ?string
    {
        $org = Rehearsal::open() ? $this->orgId($payload) : null;
        if ($org === null || ! DB::table('organizations')->where('id', $org)->where('slug', 'like', 'practice-%')->exists()) {
            return null;
        }
        $id = DB::table('body_cases')->where('body_type', BodyProceedings::ORGANIZATION)->where('body_id', $org)->where('status', $status)
            ->orderByDesc('created_at')->orderByDesc('id')->value('id');

        return $id === null ? null : (string) $id;
    }

    /** Files a form for the organization as the person. The form decides who may. */
    private function file(string $form, FlowHolder $holder, array $payload, array $values): array
    {
        $org = $this->orgId($payload);
        $body = $org === null ? null : $this->proceedings->body(BodyProceedings::ORGANIZATION, $org);
        if ($body === null || $holder->user === null) {
            return $this->refused($form, __('This organization was not found.'));
        }

        return CivicFiling::file($form, $holder->user, $values + ['organization_id' => $org, 'body_type' => BodyProceedings::ORGANIZATION, 'body_id' => $org,
            'jurisdiction_id' => $body['jurisdiction_id']]);
    }

    /** The chosen organization as the person may read it: null when they are no member of it. */
    private function read(FlowHolder $holder, array $payload): ?array
    {
        $org = $payload['answers']['org']['id'] ?? null;
        $body = is_string($org) && $holder->isPerson() ? $this->proceedings->body(BodyProceedings::ORGANIZATION, $org) : null;

        return $body !== null && $this->proceedings->isMember((string) $holder->userId(), $body) ? $body : null;
    }

    private function orgId(array $payload): ?string
    {
        $id = $payload['organization_id'] ?? null;

        return is_string($id) && Str::isUuid($id) ? strtolower($id) : null;
    }

    private function meeting(string $org): ?object
    {
        return DB::table('body_meetings')->where('body_type', BodyProceedings::ORGANIZATION)->where('body_id', $org)
            ->where('status', CommitteeMeeting::STATUS_OPEN)->orderByDesc('opened_at')->first();
    }

    private function motions(object $meeting): \Illuminate\Support\Collection
    {
        return DB::table('body_motions')->where('meeting_id', $meeting->id)->orderBy('opened_at')->orderBy('text')->orderBy('id')->limit(100)->get();
    }

    private function mayVote(object $motion, string $uid): bool
    {
        return in_array($uid, (array) json_decode((string) $motion->voters, true), true)
            && ! DB::table('body_motion_votes')->where('motion_id', $motion->id)->where('user_id', $uid)->exists();
    }

    private function openChange(string $org): ?string
    {
        $id = DB::table('org_restructures')->where('organization_id', $org)->where('status', 'proposed')->whereNull('deleted_at')->value('id');

        return $id === null ? null : (string) $id;
    }

    private function refused(string $form, string $reason): array
    {
        return ['form' => $form, 'status' => 'refused', 'reason' => $reason, 'citation' => null, 'who' => ['R-24']];
    }

    private static function line(string $key, array $args = [], array $keys = []): array
    {
        return ChamberVoteGuide::line($key, $args, $keys);
    }
}
