<?php

namespace App\Services\Flows\Civic;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\FormRegistry;
use App\Models\ResidencyClaim;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Flows\Practice\Worlds\CitizenWorlds;
use App\Services\ResidencyService;
use App\Support\ReaderLanguage;
use Illuminate\Support\Facades\DB;

/**
 * Lane GF5-B: the services of the flow `become-resident` (resources/flows/become-resident.json).
 *
 *   resident.rule     (read) the confirmation rule of this box (ResidencyService::rule: confirmed at
 *                     once, or a number of check-in days) and, in a real run, where the person
 *                     stands now (ResidencyService::checkIn). Anyone signed in may declare a home.
 *   resident.places   (read) the places a practice run may declare: the sample town. A real run
 *                     answers none; its screen searches the places of the box by name.
 *   resident.declare  (act) the one path of the residency page (ResidencyController::declare): with
 *                     consent to check-ins, ResidencyService::declareHome (F-IND-003, then F-IND-006
 *                     at once when the rule is instant). Without consent it files F-IND-003 with
 *                     consent false, and the engine refuses it with its own reason. No rule is added
 *                     here and none is skipped.
 *   resident.home     (read) the newest open claim of the person: confirmed (with every place it
 *                     made the person a resident of), or waiting for check-in days. In practice it
 *                     reads the claim on the sample town only.
 *
 * Lines are keys of the catalogue c_flow_citizen (ChamberVoteGuide::line); the screen is CitFacts.
 * Nothing here reads or keeps an address or a location: a place is named by its id and its name.
 */
final class ResidencyGuide
{
    public const WHO = ['R-01'];

    public function __construct(
        private readonly ResidencyService $residency,
        private readonly ConstitutionalEngine $engine,
    ) {}

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        return match ($id) {
            'resident.rule' => $this->rule($holder),
            'resident.places' => $this->places(),
            'resident.declare' => $this->declare($holder, $payload),
            'resident.home' => $this->home($holder),
        };
    }

    private function rule(FlowHolder $holder): array
    {
        $practice = Rehearsal::open();
        $line = [ChamberVoteGuide::class, 'line'];
        $rule = $this->residency->rule(null, $holder->user);
        $lines = [$rule['instant'] ? $line('res_rule_instant') : $line('res_rule_days', ['n' => (int) $rule['days']])];
        if ($practice) {
            $lines[] = $line('res_rule_practice');
        } else {
            $now = $this->residency->checkIn($holder->user);
            $place = (string) ($now['place']['name'] ?? '');
            $lines[] = match ($now['state']) {
                'confirmed' => $line('res_state_confirmed', ['place' => $place]),
                'ready' => $line('res_state_ready', ['place' => $place]),
                'waiting' => $line('res_state_waiting', ['place' => $place, 'days' => (int) $now['days'], 'window' => (int) $now['window']]),
                default => $line('res_state_none'),
            };
        }

        return ['status' => 'read', 'words' => '', 'lines' => $lines, 'may_act' => true, 'instant' => (bool) $rule['instant'],
            'who' => self::WHO] + ($practice ? ['practice' => true] : []);
    }

    private function places(): array
    {
        if (! Rehearsal::open()) {
            return ['status' => 'read', 'places' => [], 'search' => true];
        }
        $rows = DB::table('jurisdictions as j')->leftJoin('jurisdictions as p', 'p.id', '=', 'j.parent_id')
            ->whereIn('j.id', CitizenWorlds::practiceTowns())->orderBy('j.name')->get(['j.id', 'j.name', 'p.name as parent']);

        return ['status' => 'read', 'search' => false, 'practice' => true,
            'places' => $rows->map(fn ($r) => ['id' => (string) $r->id, 'name' => (string) $r->name, 'parent' => $r->parent !== null ? (string) $r->parent : null])->values()->all()];
    }

    /** @param  array{place?: mixed, consent?: mixed}  $payload */
    private function declare(FlowHolder $holder, array $payload): array
    {
        $base = ['form' => 'F-IND-003', 'name' => FormRegistry::meta('F-IND-003')['name'], 'who' => self::WHO];
        $place = is_array($payload['place'] ?? null) ? $payload['place'] : [];
        $jid = is_string($place['jurisdiction_id'] ?? null) ? (string) $place['jurisdiction_id'] : '';
        if (Rehearsal::open() && ! in_array($jid, CitizenWorlds::practiceTowns(), true)) {
            return $base + ['status' => 'refused', 'reason' => __('In practice the home is in the sample town. Go back and choose it.'), 'citation' => null];
        }
        try {
            if (($payload['consent'] ?? null) !== 'yes') {
                // The declaration without consent, as the person sent it: the engine refuses it and says why.
                $this->engine->file('F-IND-003', $holder->user, ['jurisdiction_id' => $jid, 'ping_consent' => false]);
                $confirmed = false;
            } else {
                $confirmed = $this->residency->declareHome($holder->user, $jid);
            }
        } catch (ConstitutionalViolation $e) {
            return $base + ['status' => 'refused', 'reason' => $e->getMessage(), 'citation' => $e->citationForAPerson()];
        }

        return $base + ['status' => 'accepted', 'confirmed' => $confirmed];
    }

    private function home(FlowHolder $holder): array
    {
        $practice = Rehearsal::open();
        $line = [ChamberVoteGuide::class, 'line'];
        $q = ResidencyClaim::query()->where('user_id', (string) $holder->userId())->open()->orderByDesc('declared_at')->orderByDesc('created_at');
        if ($practice) {
            $q->whereIn('jurisdiction_id', CitizenWorlds::practiceTowns());
        }
        $claim = $q->first();
        $tag = $practice ? ['practice' => true] : [];
        if ($claim === null) {
            return ['status' => 'read', 'words' => '', 'lines' => [$line('res_home_none')], 'state' => 'none'] + $tag;
        }
        $place = (string) (DB::table('jurisdictions')->where('id', $claim->jurisdiction_id)->value('name') ?? '');
        $lines = [];
        if ($claim->status === ResidencyClaim::STATUS_ACTIVE) {
            $state = 'confirmed';
            $lines[] = $line('res_home_confirmed', ['place' => $place]);
            $names = DB::table('residency_confirmations as rc')->join('jurisdictions as j', 'j.id', '=', 'rc.jurisdiction_id')
                ->where('rc.user_id', (string) $holder->userId())->where('rc.claim_id', (string) $claim->id)->where('rc.is_active', true)
                ->orderBy('rc.depth')->limit(12)->pluck('j.name')->map(fn ($n) => (string) $n)->all();
            if ($names !== []) {
                $lines[] = $line('res_home_chain', ['places' => ReaderLanguage::list($names)]);
            }
            $lines[] = $line('res_home_rights');
        } else {
            $state = 'waiting';
            $window = $this->residency->thresholdDays($claim);
            $days = (int) $claim->qualifying_days;
            if ($claim->isMonitoring() && DB::connection()->getDriverName() === 'pgsql') {
                $days = (int) rescue(fn () => $this->residency->qualifyingDays($claim), $days, false);
            }
            $lines[] = $line('res_home_waiting', ['place' => $place, 'days' => $days, 'window' => $window]);
            // Work row W-0869: under the check-in rule the screen says how many days remain.
            $left = max(0, $window - $days);
            $lines[] = $left > 0 ? $line('res_home_days_left', ['n' => $left]) : $line('res_home_days_met');
            $lines[] = $line('res_home_checkin');
        }
        $lines[] = $line('res_home_where');
        if ($practice) {
            $lines[] = $line('res_home_practice');
        }

        return ['status' => 'read', 'words' => '', 'lines' => $lines, 'state' => $state] + $tag;
    }
}
