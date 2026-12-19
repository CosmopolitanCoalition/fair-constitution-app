<?php

namespace App\Services\Flows;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Engine\TrainingRequired;
use App\Domain\Forms\FormRegistry;
use App\Services\Assistant\SpokenTasks;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Flows\Practice\RehearsalScan;
use App\Services\Flows\Practice\Scenarios;
use Illuminate\Support\Facades\DB;

/**
 * Lane GF1: the act steps of a guided flow.
 *
 * A form act files a REAL form through ConstitutionalEngine::file with every gate intact (role,
 * training, closed layer, handover, validator). The engine's answer comes back in plain words:
 * accepted, or refused with the reason, the citation and the roles that may file it. A refused
 * filing writes the same rejected chain row the page would (the engine does that itself).
 *
 * A service act calls one method on the allow-list below, never an arbitrary class.
 *
 * Once and only once: the act of a step is claimed under a row lock before it runs. An accepted act
 * of the current pass answers its kept record to a reload or a second press and never files again.
 * A refused act may be tried again (the person changed an answer). A claim older than
 * CLAIM_SECONDS is stale (the process died) and may be taken again: the escape hatch.
 *
 * Practice mode (lane GF2): a run in practice mode performs the SAME act through the SAME gates
 * inside a Rehearsal (Practice/Rehearsal.php: one transaction that always rolls back, every
 * out-of-transaction effect held) and keeps the same answer, marked practice, in the practice run
 * only. Each practice request first builds the flow's scenario (Practice/Scenarios.php) and replays
 * the run's earlier accepted practice acts, so the made-up world carries from screen to screen
 * without ever being saved. A form whose code has an effect a rehearsal cannot hold
 * (Practice/RehearsalScan.php) is never rehearsed: the step answers that practice is not available.
 */
class FlowActs
{
    /**
     * The service allow-list: id => writes (an act) or reads (an info step), and the payload keys
     * it takes.
     *
     * @var array<string, array{writes: bool, fields: list<string>}>
     */
    public const SERVICES = [
        'tasks.add' => ['writes' => true, 'fields' => ['title', 'day']],
        'tasks.read' => ['writes' => false, 'fields' => []],
        // Lane GF3-A (Civic/ChamberVoteGuide, Civic/CourtHearingGuide). The reads take the run's subject.
        'chamber.floor' => ['writes' => false, 'fields' => []],
        'chamber.quorum' => ['writes' => false, 'fields' => []],
        'chamber.threshold' => ['writes' => false, 'fields' => []],
        'chamber.result' => ['writes' => false, 'fields' => []],
        'court.docket' => ['writes' => false, 'fields' => []],
        'court.verdict' => ['writes' => true, 'fields' => ['case_id', 'outcome', 'panel_vote_for', 'panel_vote_against', 'summary']],
    ];

    /** A run's subject: "<kind>:<uuid>", the one thing the run is about (a vote, a case). */
    public const SUBJECT = '/^([a-z][a-z0-9_-]{0,39}):([0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12})$/';

    public const CLAIM_SECONDS = 120;

    public function __construct(private readonly FlowRuns $runs) {}

    /**
     * Performs the act of a step once. Answers the act's record and whether it was kept from before.
     *
     * @return array{record: array, again: bool}
     */
    public function perform(array $def, object $row, FlowHolder $holder, string $stepId): array
    {
        $step = $this->runs->shownStep($def, $row, $holder, $stepId);
        if (($step['kind'] ?? null) !== 'act' || ! is_array($step['act'] ?? null)) {
            throw new FlowRefusal('This step has no act.', 422);
        }
        if ($row->mode === 'practice') {
            $record = $this->rehearse($def, $row, $holder, $step);
            $record['pass'] = (int) $row->pass;
            $record['at'] = now()->toIso8601String();
            $this->keep($row, $stepId, $record);

            return ['record' => $record, 'again' => false];
        }

        $claim = $this->claim($row, $stepId);
        if ($claim !== null) {
            return $claim;
        }
        try {
            $facts = self::withSubject(FlowRuns::facts($row, $holder), self::subject($def, $row, null));
            $payload = $this->payload($step['act'], $this->onPath($def, FlowRuns::decode($this->runs->fresh($row)->answers), $facts), $facts);
            $record = isset($step['act']['form'])
                ? $this->file((string) $step['act']['form'], $holder, $payload)
                : $this->service((string) $step['act']['service'], $holder, $payload);
        } catch (\Throwable $e) {
            $this->release($row, $stepId);
            throw $e;
        }
        $record['pass'] = (int) $row->pass;
        $record['at'] = now()->toIso8601String();
        $this->keep($row, $stepId, $record);

        return ['record' => $record, 'again' => false];
    }

    /** The words of an info step's read service. */
    public function read(array $def, object $row, FlowHolder $holder, string $stepId): array
    {
        $step = $this->runs->shownStep($def, $row, $holder, $stepId);
        $svc = $step['read']['service'] ?? null;
        if (($step['kind'] ?? null) !== 'info' || ! is_string($svc) || ! isset(self::SERVICES[$svc]) || self::SERVICES[$svc]['writes']) {
            throw new FlowRefusal('This step reads nothing.', 404);
        }
        $answers = fn () => $this->onPath($def, FlowRuns::decode($row->answers), FlowRuns::facts($row, $holder));
        if ($row->mode !== 'practice') {
            return $this->service($svc, $holder, ['subject' => self::subject($def, $row, null), 'answers' => $answers()]);
        }

        // Practice reads the practice world: the scenario and the run's earlier acts, then nothing stays.
        try {
            $out = app(Rehearsal::class)->run(function () use ($def, $row, $holder, $stepId, $svc, $answers) {
                $world = $this->stage($def, $row, $holder, $stepId);

                return $this->service($svc, $holder, ['subject' => self::subject($def, $row, $world), 'answers' => $answers()]);
            });
        } finally {
            $this->forgetRoles($holder);
        }

        return $out['value'] + ['practice' => true];
    }

    /**
     * The subject of a run, for an act payload (facts.subject.<key>) and for a read service.
     * A real run: the kind and id of its subject_ref ("vote:<uuid>"). A practice run: the keys the
     * scenario's `subject` map names, read from the practice world (so it exists only in a rehearsal).
     *
     * @return array<string, string>
     */
    public static function subject(array $def, object $row, ?array $world): array
    {
        if ($row->mode !== 'practice') {
            return preg_match(self::SUBJECT, (string) ($row->subject_ref ?? ''), $m) ? ['kind' => $m[1], 'id' => strtolower($m[2])] : [];
        }
        $scenario = is_string($def['practice'] ?? null) ? app(Scenarios::class)->get($def['practice']) : null;
        $out = [];
        foreach ((array) ($scenario['subject'] ?? []) as $k => $ref) {
            $v = $world === null ? null : self::dig((string) $ref, ['world' => $world['world']]);
            if (is_scalar($v)) {
                $out[(string) $k] = (string) $v;
            }
        }

        return $out;
    }

    /** The facts of a run with the keys of its subject (facts.subject.<key>) beside facts.subject.named. */
    private static function withSubject(array $facts, array $subject): array
    {
        $facts['subject'] = $subject + (array) ($facts['subject'] ?? []);

        return $facts;
    }

    /** A practice world may seat the person in a sample office. The cached roles of the person end with it. */
    private function forgetRoles(FlowHolder $holder): void
    {
        if ($holder->isPerson()) {
            \App\Services\Flows\Practice\Worlds\SampleOffices::forget($holder->user);
        }
    }

    /**
     * Rehearses the act of a step: the same gates and the same answer as the real act, then nothing
     * stays. The record says practice; held effects are counted (what the real act would also
     * have sent or queued).
     */
    public function rehearse(array $def, object $row, FlowHolder $holder, array $step): array
    {
        $act = $step['act'];
        $base = isset($act['form'])
            ? ['form' => FormRegistry::canonical((string) $act['form'])] + $this->formMeta((string) $act['form'])
            : ['service' => $act['service'] ?? null];
        $blocked = $this->practiceBlock($act, $def);
        if ($blocked !== []) {
            return $base + ['status' => 'practice_unavailable', 'practice' => true,
                'reason' => 'Practice is not available for this step. Nothing was filed.'];
        }
        try {
            $out = app(Rehearsal::class)->run(function () use ($def, $row, $holder, $step) {
                try {
                    $world = $this->stage($def, $row, $holder, $step['id']);
                    $record = $this->actOnce($def, $row, $holder, $step['act'], $world);
                    if (($record['status'] ?? null) === 'accepted') {
                        $record['others'] = $this->moves($def, $row, $holder, $step['id'], $world);
                    }

                    return $record;
                } catch (\Throwable $e) {
                    report($e);

                    return ['status' => 'error', 'reason' => 'This step could not run in practice. Nothing was filed.'];
                }
            });
        } finally {
            $this->forgetRoles($holder);
        }
        $record = $out['value'];
        unset($record['audit']);

        return $base + $record + ['practice' => true, 'held' => $out['held']];
    }

    /**
     * Why an act cannot be rehearsed: the uncontainable calls in its form's code, and in the code
     * of the forms the flow's scenario moves file. Empty: it can.
     *
     * @return list<string>
     */
    public function practiceBlock(array $act, ?array $def = null): array
    {
        if (! isset($act['form'])) {
            return [];
        }
        try {
            return app(RehearsalScan::class)->form((string) $act['form']);
        } catch (\InvalidArgumentException) {
            return ['not a form'];
        }
    }

    /**
     * Builds the practice world for a request at $stepId: the scenario, then the run's earlier
     * accepted acts of this pass in flow order (each with the scenario moves after it). Only inside
     * a rehearsal.
     */
    private function stage(array $def, object $row, FlowHolder $holder, string $stepId): array
    {
        $world = ['cast' => [], 'world' => []];
        $scenario = is_string($def['practice'] ?? null) ? app(Scenarios::class)->get($def['practice']) : null;
        if ($scenario !== null) {
            $world = app(Scenarios::class)->build($scenario, $holder);
        }
        $acts = FlowRuns::currentActs($row);
        $facts = FlowRuns::facts($row, $holder);
        $path = FlowPath::path($def, FlowRuns::decode($row->answers), $facts);
        foreach ($def['steps'] as $s) {
            if ($s['id'] === $stepId) {
                break;
            }
            if (($s['kind'] ?? null) !== 'act' || ! in_array($s['id'], $path, true) || ($acts[$s['id']]['status'] ?? null) !== 'accepted') {
                continue;
            }
            try {
                $this->actOnce($def, $row, $holder, $s['act'], $world);
                $this->moves($def, $row, $holder, $s['id'], $world);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $world;
    }

    /** Runs one act of the run's holder with the run's answers. */
    private function actOnce(array $def, object $row, FlowHolder $holder, array $act, array $world): array
    {
        $facts = self::withSubject(FlowRuns::facts($row, $holder), self::subject($def, $row, $world));
        $payload = $this->payload($act, $this->onPath($def, FlowRuns::decode($row->answers), $facts), $facts);

        return isset($act['form'])
            ? $this->file((string) $act['form'], $holder, $payload)
            : $this->service((string) $act['service'], $holder, $payload);
    }

    /**
     * The scripted moves of the simulated others after an act step: each cast member files the
     * move's act through the same engine and gates.
     *
     * @return list<array<string, mixed>>
     */
    private function moves(array $def, object $row, FlowHolder $holder, string $after, array $world): array
    {
        $scenario = is_string($def['practice'] ?? null) ? app(Scenarios::class)->get($def['practice']) : null;
        $out = [];
        $answers = $this->onPath($def, FlowRuns::decode($row->answers), FlowRuns::facts($row, $holder));
        $scope = ['answers' => $answers, 'world' => $world['world'],
            'cast' => array_map(fn ($c) => ['id' => (string) $c['user']->getKey()], $world['cast'])];
        foreach ((array) ($scenario['moves'] ?? []) as $mv) {
            if (($mv['after'] ?? null) !== $after || ! isset($world['cast'][$mv['by'] ?? ''])) {
                continue;
            }
            $cast = $world['cast'][$mv['by']];
            $payload = [];
            foreach ((array) ($mv['act']['payload'] ?? []) as $k => $ref) {
                $payload[$k] = self::dig((string) $ref, $scope);
            }
            $payload = array_merge($payload, (array) ($mv['act']['fixed'] ?? []));
            $by = FlowHolder::person($cast['user']);
            $r = isset($mv['act']['form'])
                ? $this->file((string) $mv['act']['form'], $by, $payload)
                : $this->service((string) $mv['act']['service'], $by, $payload);
            unset($r['audit']);
            $out[] = ['by' => $cast['name']] + $r;
        }

        return $out;
    }

    /**
     * The answers of the steps on the run's path now, and the extra answers. An answer of a step the
     * person left by going Back and taking the other branch never reaches an act.
     */
    public function onPath(array $def, array $answers, array $facts): array
    {
        $keep = array_merge(FlowPath::path($def, $answers, $facts), (array) ($def['extra_answers'] ?? []));

        return array_intersect_key($answers, array_flip($keep));
    }

    /** The payload: refs read from the answers and facts, then the fixed values. */
    public function payload(array $act, array $answers, array $facts): array
    {
        $out = [];
        foreach ((array) ($act['payload'] ?? []) as $k => $ref) {
            $out[$k] = Condition::read($ref, ['answers' => $answers, 'facts' => $facts]);
        }

        return array_merge($out, (array) ($act['fixed'] ?? []));
    }

    /**
     * Claims the act under a row lock. Answers the kept record when the act is already accepted
     * (or still running) in this pass; null when this request may run it.
     */
    private function claim(object $row, string $stepId): ?array
    {
        return DB::transaction(function () use ($row, $stepId) {
            $fresh = DB::table(FlowRuns::TABLE)->where('id', $row->id)->lockForUpdate()->first();
            $acts = FlowRuns::decode($fresh->acts);
            $cur = $acts[$stepId] ?? null;
            $pass = (int) $fresh->pass;
            if (is_array($cur) && (int) ($cur['pass'] ?? 0) === $pass) {
                if (($cur['status'] ?? null) === 'accepted') {
                    return ['record' => $cur, 'again' => true];
                }
                if (($cur['status'] ?? null) === 'filing' && now()->diffInSeconds(\Illuminate\Support\Carbon::parse($cur['at'] ?? '2000-01-01'), true) < self::CLAIM_SECONDS) {
                    return ['record' => ['status' => 'filing', 'pass' => $pass], 'again' => true];
                }
            }
            $acts[$stepId] = ['status' => 'filing', 'pass' => $pass, 'at' => now()->toIso8601String()];
            $this->runs->write($row->id, ['acts' => FlowRuns::encode($acts)]);

            return null;
        });
    }

    private function release(object $row, string $stepId): void
    {
        DB::transaction(function () use ($row, $stepId) {
            $fresh = DB::table(FlowRuns::TABLE)->where('id', $row->id)->lockForUpdate()->first();
            $acts = FlowRuns::decode($fresh->acts);
            if (($acts[$stepId]['status'] ?? null) === 'filing') {
                unset($acts[$stepId]);
                $this->runs->write($row->id, ['acts' => FlowRuns::encode($acts)]);
            }
        });
    }

    /** Keeps the record of the act and its outcome as the step's answer, so a later step may branch on it. */
    private function keep(object $row, string $stepId, array $record): void
    {
        DB::transaction(function () use ($row, $stepId, $record) {
            $fresh = DB::table(FlowRuns::TABLE)->where('id', $row->id)->lockForUpdate()->first();
            $acts = FlowRuns::decode($fresh->acts);
            $answers = FlowRuns::decode($fresh->answers);
            $acts[$stepId] = $record;
            $answers[$stepId] = ['status' => $record['status']];
            $this->runs->write($row->id, ['acts' => FlowRuns::encode($acts), 'answers' => FlowRuns::encode($answers)]);
        });
    }

    /** Files a real form through the engine. Every gate of the engine stands. */
    private function file(string $formId, FlowHolder $holder, array $payload): array
    {
        $canonical = FormRegistry::canonical($formId);
        $base = ['form' => $canonical] + $this->formMeta($canonical);
        if (! $holder->isPerson()) {
            return $base + ['status' => 'refused', 'reason' => 'Sign in first. A form is filed by a person.', 'citation' => null];
        }
        try {
            $result = app(ConstitutionalEngine::class)->file($canonical, $holder->user, $payload);
        } catch (TrainingRequired $e) {
            return $base + [
                'status' => 'refused', 'reason' => $e->getMessage(), 'citation' => $e->citationForAPerson(),
                'training' => $e->trainingRequired(),
            ];
        } catch (ConstitutionalViolation $e) {
            return $base + ['status' => 'refused', 'reason' => $e->getMessage(), 'citation' => $e->citationForAPerson()];
        }
        $entry = $result->entry;

        return $base + ['status' => 'accepted', 'audit' => $entry->getKey() !== null ? (string) $entry->getKey() : null];
    }

    /** The value at a dotted ref in a scenario scope (answers, world, cast), or null. */
    private static function dig(string $ref, array $scope): mixed
    {
        $v = $scope;
        foreach (explode('.', $ref) as $part) {
            if (! is_array($v) || ! array_key_exists($part, $v)) {
                return null;
            }
            $v = $v[$part];
        }

        return $v;
    }

    /** @return array{name: string, who: list<string>} */
    private function formMeta(string $formId): array
    {
        $meta = FormRegistry::meta($formId);

        return ['name' => $meta['name'], 'who' => array_values($meta['roles'])];
    }

    /** Runs one allow-listed service for the holder. */
    private function service(string $id, FlowHolder $holder, array $payload): array
    {
        if (! isset(self::SERVICES[$id])) {
            throw new FlowRefusal('This service is not on the allow-list.', 422);
        }
        if (! $holder->isPerson()) {
            return ['service' => $id, 'status' => 'refused', 'reason' => 'Sign in first.'];
        }
        $uid = (string) $holder->user->getKey();
        $tz = (string) ($holder->user->timezone ?? 'UTC') ?: 'UTC';

        return match ($id) {
            'tasks.add' => $this->tasksAdd($uid, $tz, $payload),
            'tasks.read' => ['service' => $id, 'status' => 'read', 'words' => app(SpokenTasks::class)->due($uid, 'all', $tz)],
            'chamber.floor', 'chamber.quorum', 'chamber.threshold', 'chamber.result' => app(Civic\ChamberVoteGuide::class)->read($id, $holder->user, $payload),
            'court.docket' => app(Civic\CourtHearingGuide::class)->read($holder->user, $payload),
            'court.verdict' => app(Civic\CourtHearingGuide::class)->verdict($holder->user, $payload),
        };
    }

    private function tasksAdd(string $uid, string $tz, array $payload): array
    {
        $title = trim((string) ($payload['title'] ?? ''));
        if ($title === '') {
            return ['service' => 'tasks.add', 'status' => 'refused', 'reason' => 'Tell me what the task is.'];
        }

        // The task service reads a day said at the end of the words as the due day.
        $day = in_array($payload['day'] ?? null, ['today', 'tomorrow'], true) ? ' '.$payload['day'] : '';

        return ['service' => 'tasks.add', 'status' => 'accepted', 'words' => app(SpokenTasks::class)->add($uid, $title.$day, $tz)];
    }
}
