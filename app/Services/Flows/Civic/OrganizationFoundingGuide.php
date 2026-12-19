<?php

namespace App\Services\Flows\Civic;

use App\Models\Organization;
use App\Services\Flows\FlowHolder;
use App\Services\Organizations\CoDeterminationService;
use App\Services\SettingsResolver;
use Illuminate\Support\Facades\DB;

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
 */
final class OrganizationFoundingGuide
{
    /** Every catalogue key a line may carry. The lane's tests hold each to the English catalogue. */
    public const KEYS = [
        'org_place', 'org_no_place', 'gate_practice', 'org_made_none', 'org_made', 'org_board_none', 'org_board_seats',
        'org_codet_first', 'org_codet_parity', 'org_codet_example', 'org_codet_now',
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
            'owners' => $sample]);
        $lines[] = self::line('org_codet_now', ['workers' => (int) ($org->worker_count ?? 0),
            'seats' => CoDeterminationService::workerSeats((int) ($org->worker_count ?? 0), $sample, $min, $par)]);

        return ['status' => 'read', 'first_worker_seat_at' => $min, 'parity_at' => $par, 'lines' => $lines];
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

    private static function line(string $key, array $args = []): array
    {
        return ChamberVoteGuide::line($key, $args);
    }
}
