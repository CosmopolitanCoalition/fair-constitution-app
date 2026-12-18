<?php

namespace App\Services\Flows;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Engine\TrainingRequired;
use App\Domain\Forms\FormRegistry;
use App\Services\Assistant\SpokenTasks;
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
 * Practice mode (GF2 seam): a run in practice mode never files. rehearse() answers that practice is
 * not built yet; GF2 replaces it with ConstitutionalEngine::rehearse inside a rolled-back transaction.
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
    ];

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
            $record = $this->rehearse($def, $step, (int) $row->pass);
            $this->keep($row, $stepId, $record);

            return ['record' => $record, 'again' => false];
        }

        $claim = $this->claim($row, $stepId);
        if ($claim !== null) {
            return $claim;
        }
        try {
            $facts = FlowRuns::facts($row, $holder);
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

        return $this->service($svc, $holder, []);
    }

    /**
     * GF2 seam. A practice run never files: it says so, and keeps that as the step's record so the
     * flow can go on to the next screen.
     */
    public function rehearse(array $def, array $step, int $pass): array
    {
        return [
            'status' => 'practice_unbuilt', 'pass' => $pass, 'at' => now()->toIso8601String(),
            'reason' => 'Practice is not built yet. Nothing was filed.',
        ] + (isset($step['act']['form']) ? ['form' => FormRegistry::canonical((string) $step['act']['form'])] : ['service' => $step['act']['service'] ?? null]);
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
        $meta = FormRegistry::meta($canonical);
        $base = ['form' => $canonical, 'name' => $meta['name'], 'who' => array_values($meta['roles'])];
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
