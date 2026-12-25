<?php

namespace App\Services\Flows\Civic;

use App\Models\Organization;
use App\Domain\Organizations\StaffTask;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Organizations\CoDeterminationService;
use App\Services\SettingsResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane GF6-B: the services of the flow `start-organization` (resources/flows/start-organization.json).
 * Any resident founds an organization (F-IND-012) and gives it its first board (F-ORG-003).
 *
 *   org.place   (read) the place the organization is registered in: the person's home place (the
 *               residency nearest to the person). A person with no residency may not found one.
 *   org.found   files F-IND-012 with the name, the kind, the ownership form and the purpose.
 *   org.made    (read) the newest organization the person is the agent of: its name and place.
 *   org.board   files F-ORG-003 {action: provision_board} on that organization with the number of
 *               owner seats. The seats are vacant until the owners elect their members.
 *   org.codet   (read) co-determination: the worker side of the board by the rule of the place.
 *               The two thresholds are read from the settings in force for the organization's place
 *               (worker_rep_min_employees, worker_rep_parity_employees), never written here.
 *
 * Work row W-0894: the founder names one helper (a delegate) for one kind of task.
 *   org.people    (read) the people whose name starts with the words of step `helper-find`: never
 *                 the person, never a removed account, at most 20. In practice only sample people.
 *   org.delegate  files F-ORG-011 {action: grant_task} on the newest organization of the person:
 *                 the chosen person may do the chosen kind of task (a StaffTask bucket) for it.
 *   org.staff     (read) the helpers of that organization now, each with the task they may do.
 */
final class OrganizationFoundingGuide
{
    /** Every catalogue key a line may carry. The lane's tests hold each to the English catalogue. */
    public const KEYS = [
        'org_place', 'org_no_place', 'gate_practice', 'org_made_none', 'org_made', 'org_board_none', 'org_board_seats',
        'org_codet_first', 'org_codet_parity', 'org_codet_example', 'org_codet_now',
        'org_find_empty', 'org_find_none', 'org_person', 'org_staff_none', 'org_staff_one', 'org_staff_rule',
        'org_task_profile', 'org_task_membership', 'org_task_contracts', 'org_task_documents', 'org_task_hiring', 'org_task_shares',
        'org_task_credentials', 'org_task_publishing', 'org_task_endorsements', 'org_task_assistants',
    ];

    public const WHO = ['R-03'];

    /** The kinds of the flow's choice (kebab-case) and the type the engine reads. */
    public const TYPES = ['business' => 'business', 'nonprofit' => 'nonprofit', 'political-party' => 'political_party', 'informal' => 'informal'];

    /** The ownership forms of a business (kebab-case) and the structure the engine reads. */
    public const STRUCTURES = ['worker-owned' => 'worker_owned', 'member-owned' => 'member_owned', 'partnership' => 'partnership',
        'equal-partnership' => 'equal_partnership', 'stock' => 'stock'];

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        return match ($id) {
            'org.place' => $this->place($holder, $payload),
            'org.found' => $this->found($holder, $payload),
            'org.made' => $this->made($holder),
            'org.board' => $this->board($holder, $payload),
            'org.codet' => $this->codet($holder, $payload),
            'org.people' => $this->people($holder, (string) ($payload['answers']['helper-find']['name'] ?? '')),
            'org.delegate' => $this->delegate($holder, $payload),
            'org.staff' => $this->staff($holder),
        };
    }

    /** @return array{id: string, name: string}|null the person's home place (practice: the sample town of the subject) */
    private function home(FlowHolder $holder, array $payload): ?array
    {
        if (! $holder->isPerson()) {
            return null;
        }
        $q = DB::table('residency_confirmations as r')->join('jurisdictions as j', 'j.id', '=', 'r.jurisdiction_id')
            ->where('r.user_id', (string) $holder->userId())->where('r.is_active', true);
        $subject = (array) ($payload['subject'] ?? []);
        if (is_string($subject['id'] ?? null) && ! isset($subject['kind'])) {
            $q->where('r.jurisdiction_id', $subject['id']);
        }
        $r = $q->orderByDesc('r.depth')->orderBy('j.name')->first(['j.id', 'j.name']);

        return $r !== null ? ['id' => (string) $r->id, 'name' => (string) $r->name] : null;
    }

    private function place(FlowHolder $holder, array $payload): array
    {
        $home = $this->home($holder, $payload);
        if ($home === null) {
            return ['status' => 'read', 'words' => '', 'who' => self::WHO, 'found' => true, 'may_act' => false, 'offer_practice' => true,
                'why' => 'not_resident', 'lines' => [self::line('org_no_place'), self::line('gate_practice')]];
        }

        return ['status' => 'read', 'words' => '', 'who' => self::WHO, 'found' => true, 'may_act' => true, 'jurisdiction_id' => $home['id'],
            'lines' => [self::line('org_place', ['place' => $home['name']])]];
    }

    private function found(FlowHolder $holder, array $payload): array
    {
        $type = self::TYPES[(string) ($payload['type'] ?? '')] ?? (string) ($payload['type'] ?? '');
        $structure = $type === 'business' ? (self::STRUCTURES[(string) ($payload['structure'] ?? '')] ?? null)
            : ($type === 'nonprofit' ? Organization::STRUCTURE_NONPROFIT : null);
        $purpose = trim((string) ($payload['purpose'] ?? ''));

        return CivicFiling::file('F-IND-012', $holder->user, [
            'name' => trim((string) ($payload['name'] ?? '')), 'type' => $type, 'structure' => $structure,
            'jurisdiction_id' => $this->home($holder, $payload)['id'] ?? null, 'purpose' => $purpose !== '' ? $purpose : null,
        ]);
    }

    private function newest(FlowHolder $holder): ?object
    {
        return $holder->isPerson() ? DB::table('organizations')->where('agent_user_id', (string) $holder->userId())->whereNull('deleted_at')
            ->where('status', Organization::STATUS_ACTIVE)->orderByDesc('registered_at')->orderByDesc('created_at')->orderByDesc('id')->first() : null;
    }

    private function made(FlowHolder $holder): array
    {
        $org = $this->newest($holder);
        if ($org === null) {
            return ['status' => 'read', 'lines' => [self::line('org_made_none')]];
        }
        $place = DB::table('jurisdictions')->where('id', $org->jurisdiction_id)->value('name');

        return ['status' => 'read', 'organization_id' => (string) $org->id,
            'lines' => [self::line('org_made', ['name' => (string) $org->name, 'place' => (string) ($place ?? '?')])]];
    }

    private function board(FlowHolder $holder, array $payload): array
    {
        $org = $this->newest($holder);

        return CivicFiling::file('F-ORG-003', $holder->user, ['organization_id' => $org !== null ? (string) $org->id : null,
            'action' => 'provision_board', 'owner_seats' => max(0, (int) ($payload['owner_seats'] ?? 0))]);
    }

    private function codet(FlowHolder $holder, array $payload): array
    {
        $org = $this->newest($holder);
        [$min, $par] = $this->thresholds($org !== null ? (string) $org->jurisdiction_id : ($this->home($holder, $payload)['id'] ?? null));
        $lines = [];
        $owners = 0;
        if ($org !== null && $org->board_id !== null) {
            $owners = (int) DB::table('boards')->where('id', $org->board_id)->value('owner_seats');
            $vacant = DB::table('board_seats')->where('board_id', $org->board_id)->where('status', 'vacant')->whereNull('deleted_at')->count();
            $lines[] = self::line('org_board_seats', ['n' => $owners, 'vacant' => $vacant]);
        } else {
            $lines[] = self::line('org_board_none');
        }
        $lines[] = self::line('org_codet_first', ['min' => $min]);
        $lines[] = self::line('org_codet_parity', ['par' => $par]);
        $sample = max(1, $owners);
        $lines[] = self::line('org_codet_example', ['workers' => $min, 'seats' => CoDeterminationService::workerSeats($min, $sample, $min, $par),
            'owners' => $sample, 'count' => $sample]);
        $lines[] = self::line('org_codet_now', ['workers' => (int) ($org->worker_count ?? 0), 'count' => (int) ($org->worker_count ?? 0),
            'seats' => CoDeterminationService::workerSeats((int) ($org->worker_count ?? 0), $sample, $min, $par)]);

        return ['status' => 'read', 'first_worker_seat_at' => $min, 'parity_at' => $par, 'lines' => $lines];
    }

    /** The people whose name starts with the letters given: one of them becomes the helper. */
    private function people(FlowHolder $holder, string $find): array
    {
        $uid = $holder->isPerson() ? (string) $holder->userId() : null;
        $prefix = mb_strtolower(trim($find));
        if ($uid === null || $prefix === '') {
            return ['status' => 'read', 'found' => false, 'may_act' => $uid !== null, 'open' => $uid !== null, 'items' => [], 'lines' => [self::line('org_find_empty')]];
        }
        $literal = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $prefix);
        $q = DB::table('users')->whereNull('deleted_at')->where('id', '<>', $uid)->whereRaw("lower(name) LIKE ? ESCAPE '!'", [$literal.'%']);
        if (Rehearsal::open()) {
            // Practice names a sample person only.
            $q->where('email', 'like', 'practice-%@practice.invalid');
        }
        $rows = $q->orderByRaw('lower(name)')->orderBy('id')->limit(20)->get(['id', 'name']);
        if ($rows->isEmpty()) {
            return ['status' => 'read', 'found' => false, 'may_act' => true, 'open' => true, 'items' => [], 'lines' => [self::line('org_find_none', ['name' => trim($find)])]];
        }

        return ['status' => 'read', 'found' => true, 'may_act' => true, 'open' => true, 'lines' => [],
            'items' => $rows->map(fn ($r) => ['id' => (string) $r->id, 'name' => (string) $r->name,
                'line' => self::line('org_person', ['name' => (string) $r->name])])->values()->all()];
    }

    /**
     * The person the founder chose. Practice makes its sample people again on every request, each
     * time with a new id, so the id of an earlier read names nobody now: in practice the sample
     * person of the same name stands in (as Civic\AgreementGuide::party does).
     */
    private function grantee(array $payload): ?string
    {
        $id = is_string($payload['grantee'] ?? null) && Str::isUuid($payload['grantee']) ? $payload['grantee'] : null;
        if (! Rehearsal::open() || ($id !== null && DB::table('users')->where('id', $id)->exists())) {
            return $id;
        }
        $sample = DB::table('users')->where('email', 'like', 'practice-%@practice.invalid')->where('name', (string) ($payload['grantee_name'] ?? ''))
            ->orderByDesc('created_at')->value('id');

        return $sample !== null ? (string) $sample : $id;
    }

    private function delegate(FlowHolder $holder, array $payload): array
    {
        $org = $this->newest($holder);

        return CivicFiling::file('F-ORG-011', $holder->user, ['organization_id' => $org !== null ? (string) $org->id : null,
            'action' => 'grant_task', 'grantee_user_id' => $this->grantee($payload), 'bucket' => (string) ($payload['bucket'] ?? '')]);
    }

    private function staff(FlowHolder $holder): array
    {
        $org = $this->newest($holder);
        $rows = $org === null ? collect() : DB::table('org_staff_grants as g')->join('users as u', 'u.id', '=', 'g.grantee_user_id')
            ->where('g.organization_id', (string) $org->id)->where('g.status', 'active')->whereNull('g.deleted_at')
            ->orderBy('g.granted_at')->orderBy('g.id')->limit(20)->get(['u.name', 'g.task']);
        $lines = [];
        foreach ($rows as $r) {
            if (StaffTask::isBucket((string) $r->task)) {
                $lines[] = self::line('org_staff_one', ['name' => (string) $r->name, 'org' => (string) $org->name], ['task' => 'org_task_'.$r->task]);
            }
        }
        if ($lines === []) {
            $lines[] = self::line('org_staff_none');
        }
        $lines[] = self::line('org_staff_rule');

        return ['status' => 'read', 'helpers' => $rows->count(), 'lines' => $lines];
    }

    /** @return array{0: int, 1: int} the first worker seat and parity thresholds in force for the place */
    private function thresholds(?string $place): array
    {
        if ($place === null) {
            return [100, 2000]; // no place: the constitutional defaults, as SettingsResolver answers a place with no setting
        }
        $s = app(SettingsResolver::class);

        return [$s->resolveInt($place, 'worker_rep_min_employees', 100), $s->resolveInt($place, 'worker_rep_parity_employees', 2000)];
    }

    private static function line(string $key, array $args = [], array $keys = []): array
    {
        return ChamberVoteGuide::line($key, $args, $keys);
    }
}
