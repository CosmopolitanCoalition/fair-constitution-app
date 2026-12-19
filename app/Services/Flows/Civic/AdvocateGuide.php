<?php

namespace App\Services\Flows\Civic;

use App\Models\Advocate;
use App\Models\CaseFiling;
use App\Models\CourtCase;
use App\Services\Education\TrainingGateService;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Flows\Practice\Worlds\CitizenWorlds;
use Illuminate\Support\Facades\DB;

/**
 * Lane GF5-B: what the flow `advocate-first-case` (resources/flows/advocate-first-case.json) reads.
 * The flow's acts are the real forms F-ADV-002 (motion) and F-ADV-003 (evidence), filed by the
 * engine with every gate: the role R-21, the training gate, the advocate row at the case's court
 * (JudicialActor::advocate) and the attach window of the case (CaseFilingService).
 *
 *   advocate.gate  (read) the two things an advocate's first filing meets: an advocate registered
 *                  with a court (F-IND-015, open to any resident; on a run about one case, with
 *                  that case's court), and the training gate of the
 *                  advocate track (TrainingGateService, the same three questions the engine asks:
 *                  is a lesson published, did the person pass it). It says how to meet each one and
 *                  links the page that does it. It opens no gate.
 *   advocate.case  (read) the run's case: its court, whether it takes motions and evidence now,
 *                  whether the person is its advocate, the last docket entries with each ruling, and
 *                  what the court does next. With no case named, the person's own cases (those
 *                  they filed for a client, F-ADV-001) with a link that starts this guide on each.
 *
 * Lines are keys of the catalogue c_flow_citizen (ChamberVoteGuide::line); the screen is CitFacts.
 */
final class AdvocateGuide
{
    public const WHO = ['R-21'];

    /** The case stages that take a motion or evidence (CaseFilingService attach windows). */
    public const OPEN_STAGES = [CourtCase::STATUS_ACCEPTED, CourtCase::STATUS_PANELED, CourtCase::STATUS_JURY_EMPANELED, CourtCase::STATUS_HEARD];

    public const ENTRIES = 4;

    public function __construct(private readonly TrainingGateService $gate) {}

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        return match ($id) {
            'advocate.gate' => $this->gate($holder, $payload),
            'advocate.case' => $this->case($holder, $payload),
        };
    }

    /** The person's registered advocate rows; in practice the row at the sample court only. */
    private function advocates(FlowHolder $holder): \Illuminate\Support\Collection
    {
        $q = Advocate::query()->where('user_id', (string) $holder->userId())->where('status', Advocate::STATUS_REGISTERED)->whereNull('deleted_at');
        if (Rehearsal::open()) {
            $q->whereIn('judiciary_id', DB::table('cases')->whereIn('id', CitizenWorlds::practiceCases())->pluck('judiciary_id')->all());
        }

        return $q->orderByDesc('registered_at')->get(['id', 'judiciary_id']);
    }

    /** @param  array{subject?: array<string, mixed>}  $payload */
    private function gate(FlowHolder $holder, array $payload): array
    {
        $practice = Rehearsal::open();
        $line = [ChamberVoteGuide::class, 'line'];
        $mine = $this->advocates($holder);
        // A run about one case: the person may file on it only as an advocate of the case's court
        // (JudicialActor::advocate), so only that court's row counts here.
        $id = $payload['subject']['id'] ?? null;
        $court = is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) ? DB::table('cases')->where('id', $id)->value('judiciary_id') : null;
        if ($court !== null) {
            $mine = $mine->where('judiciary_id', (string) $court)->values();
        }
        $lines = [];
        $links = [];
        if ($mine->isNotEmpty()) {
            $name = (string) (DB::table('judiciaries')->where('id', $mine->first()->judiciary_id)->value('court_name') ?? '');
            $lines[] = $line('adv_gate_registered', ['court' => $name]);
        } else {
            $lines[] = $line('adv_gate_not_registered');
            $lines[] = $line('adv_gate_register_how');
            $links[] = ['key' => 'adv_link_register', 'href' => '/judiciary/advocate'];
        }
        $track = $this->gate->trackFor('F-ADV-002');
        $live = $track !== null && $this->gate->hasLiveTraining($track);
        $done = $live && $holder->user !== null && $this->gate->hasCompleted($holder->user, $track);
        $lines[] = $line(! $live ? 'adv_gate_lesson_none' : ($done ? 'adv_gate_lesson_done' : 'adv_gate_lesson_needed'));
        if ($live && ($practice || ! $done)) {
            $links[] = ['key' => 'adv_link_lesson', 'href' => (string) (config('cga.education.lesson_href_by_track')[$track] ?? '/learn')];
        }
        if ($practice) {
            $lines[] = $line('adv_gate_practice');
        } elseif ($mine->isEmpty()) {
            $lines[] = $line('gate_practice');
        }

        return ['status' => 'read', 'words' => '', 'lines' => $lines, 'links' => $links, 'who' => self::WHO,
            'registered' => $mine->isNotEmpty(), 'may_act' => $mine->isNotEmpty(), 'offer_practice' => ! $practice && $mine->isEmpty(),
            'why' => $mine->isNotEmpty() ? null : 'not_registered'] + ($practice ? ['practice' => true] : []);
    }

    /** @param  array{subject?: array<string, mixed>}  $payload */
    private function case(FlowHolder $holder, array $payload): array
    {
        $practice = Rehearsal::open();
        $tag = $practice ? ['practice' => true] : [];
        $line = [ChamberVoteGuide::class, 'line'];
        $id = $payload['subject']['id'] ?? null;
        $case = is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) ? CourtCase::query()->find($id) : null;
        if ($case !== null && $practice && ! in_array((string) $case->id, CitizenWorlds::practiceCases(), true)) {
            $case = null;
        }
        $mine = $this->advocates($holder);
        if ($case === null) {
            return $this->myCases($mine, $practice) + $tag;
        }

        $lines = [$line('adv_case_title', ['title' => (string) $case->title, 'docket' => (string) $case->docket_no])];
        $court = DB::table('judiciaries')->where('id', $case->judiciary_id)->value('court_name');
        if ($court !== null) {
            $lines[] = $line('adv_case_court', ['court' => (string) $court]);
        }
        $open = in_array($case->status, self::OPEN_STAGES, true);
        $lines[] = $line($open ? 'adv_case_open' : 'adv_case_closed');
        $atCourt = $mine->firstWhere('judiciary_id', $case->judiciary_id);
        // Ruling 2026-12-19: an advocate files on a case only when joined to it.
        $joined = $atCourt !== null && app(\App\Services\Judiciary\AdvocateJoinders::class)->isJoined($case, $atCourt);
        $lines[] = $line(match (true) {
            $joined => 'adv_case_yours',
            $atCourt !== null => 'adv_case_court_only',
            default => 'adv_case_not_registered',
        });

        $count = CaseFiling::query()->where('case_id', (string) $case->id)->count();
        $lines[] = $line('adv_docket_count', ['n' => $count]);
        $last = CaseFiling::query()->where('case_id', (string) $case->id)->orderByDesc('seq')->limit(self::ENTRIES)->get()->reverse();
        foreach ($last as $f) {
            $lines[] = in_array($f->ruling, ['granted', 'denied', 'admitted', 'excluded'], true)
                ? $line('adv_docket_ruling', ['title' => (string) ($f->title ?? $f->filing_kind)], ['ruling' => 'adv_ruling_'.$f->ruling])
                : $line('adv_docket_entry', ['title' => (string) ($f->title ?? $f->filing_kind)]);
        }
        $next = [CourtCase::STATUS_ACCEPTED => 'adv_next_paneled', CourtCase::STATUS_PANELED => 'adv_next_paneled',
            CourtCase::STATUS_JURY_EMPANELED => 'adv_next_paneled', CourtCase::STATUS_HEARD => 'adv_next_heard',
            CourtCase::STATUS_DELIBERATION => 'adv_next_deliberation', CourtCase::STATUS_DECIDED => 'adv_next_decided'][$case->status] ?? null;
        if ($next !== null) {
            $lines[] = $line($next);
        }

        return ['status' => 'read', 'words' => '', 'lines' => $lines, 'links' => [], 'found' => true, 'case_status' => (string) $case->status,
            'may_act' => $joined && $open, 'who' => self::WHO] + $tag;
    }

    /** The person's own cases (filed for a client), each with a link that starts this guide on it. */
    private function myCases(\Illuminate\Support\Collection $mine, bool $practice): array
    {
        $line = [ChamberVoteGuide::class, 'line'];
        $cases = $mine->isEmpty() ? collect() : CourtCase::query()->whereIn('advocate_id', $mine->pluck('id')->all())
            ->whereIn('status', self::OPEN_STAGES)->whereNull('deleted_at')->orderBy('title')->limit(10)->get(['id', 'title']);
        $base = ['status' => 'read', 'words' => '', 'found' => false, 'may_act' => false, 'who' => self::WHO];
        if ($cases->isEmpty()) {
            return $base + ['lines' => [$line('adv_case_none'), $line('adv_case_take')],
                'links' => $practice ? [] : [['key' => 'adv_link_console', 'href' => '/judiciary/advocate']]];
        }

        return $base + ['lines' => [$line('adv_case_choose', ['n' => $cases->count()])],
            'links' => $cases->map(fn ($c) => ['key' => 'adv_link_case', 'args' => ['title' => (string) $c->title],
                'href' => '/flows/advocate-first-case?subject=case:'.$c->id])->values()->all()];
    }
}
