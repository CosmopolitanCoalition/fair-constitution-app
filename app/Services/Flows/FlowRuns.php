<?php

namespace App\Services\Flows;

use App\Services\Flows\Practice\PracticeCompletions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane GF1: the runs of guided flows, one row per holder, flow, run mode and subject (flow_runs).
 * The server keeps the position and decides Next and Back with the same path rules as the page
 * (FlowPath), so a reload, another device or a power cut resumes on the same step.
 *
 * The answers of choice and input steps are checked against the step; an own screen keeps what it
 * sends (bounded). Act steps keep no answer of their own: FlowActs writes the act's outcome.
 *
 * Lane GF7: a flow may name a host (FlowHost). The host sets the variant of a new run, may hand an
 * earlier run over to the holder before a run is made, makes the answers of its server steps real
 * (an own step with `server: true`, and the flow's `extra_answers`), and hears of every kept answer.
 * A run the box holds before any account is bound to one device (BoxClaim; the controller admits).
 */
class FlowRuns
{
    public const TABLE = 'flow_runs';

    public const MODES = ['real', 'practice'];

    /** The largest answer kept for one step, in bytes of JSON (the first start's bound). */
    public const MAX_ANSWER_BYTES = 8192;

    public const SUBJECT = '/^[A-Za-z0-9:_-]{0,120}$/';

    private static ?bool $ready = null;

    public static function available(): bool
    {
        try {
            // Only a yes is kept, and only on a box. A test run makes and drops tables in one process, so it reads each time.
            if (app()->runningUnitTests()) {
                return Schema::hasTable(self::TABLE);
            }

            return (self::$ready ?? false) ?: (self::$ready = Schema::hasTable(self::TABLE));
        } catch (\Throwable) {
            return false;
        }
    }

    /** Forgets the cached table check. Tests call it after they make the table. */
    public static function forget(): void
    {
        self::$ready = null;
    }

    /** The facts a run's conditions may read. */
    public static function facts(object $row, FlowHolder $holder): array
    {
        return ['mode' => (string) $row->mode, 'variant' => isset($row->variant) && $row->variant !== '' ? (string) $row->variant : null, 'signed_in' => $holder->isPerson(),
            // Lane GF3-A: true when the run is about one thing (subject "<kind>:<uuid>"), or is a practice
            // run (its scenario makes the thing). An act reads the thing's keys (FlowActs::subject).
            'subject' => ['named' => $row->mode === 'practice' || preg_match(FlowActs::SUBJECT, (string) ($row->subject_ref ?? '')) === 1]];
    }

    /** The holder's run of the flow, made when it does not exist yet. */
    public function row(array $def, FlowHolder $holder, string $mode = 'real', string $subject = ''): object
    {
        if (! in_array($mode, self::MODES, true)) {
            throw new FlowRefusal(__('Unknown run mode.'), 422);
        }
        if (! preg_match(self::SUBJECT, $subject)) {
            throw new FlowRefusal(__('Unknown subject.'), 422);
        }
        $find = fn () => DB::table(self::TABLE)->where('holder', $holder->key)->where('flow_id', $def['id'])
            ->where('mode', $mode)->where('subject_ref', $subject)->first();
        if (($row = $find()) !== null) {
            return $row;
        }
        // The host may hand an earlier run over to this holder (the box run to the first person).
        $host = FlowHosts::of($def);
        $host->opening($def, $holder, $mode, $subject);
        if (($row = $find()) !== null) {
            return $row;
        }
        DB::table(self::TABLE)->insertOrIgnore([
            'id' => (string) Str::uuid(), 'flow_id' => $def['id'], 'flow_version' => (int) ($def['version'] ?? 1),
            'holder' => $holder->key, 'user_id' => $holder->userId(), 'mode' => $mode, 'subject_ref' => $subject,
            'at' => null, 'answers' => json_encode(new \stdClass), 'acts' => json_encode(new \stdClass), 'pass' => 1,
            'variant' => $host->variant($def, $holder),
            'finished_at' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $find();
    }

    /** A run by its id, only when the holder holds it. */
    public function own(string $id, FlowHolder $holder): ?object
    {
        if (! Str::isUuid($id)) {
            return null;
        }

        return DB::table(self::TABLE)->where('id', $id)->where('holder', $holder->key)->first();
    }

    public function fresh(object $row): object
    {
        return DB::table(self::TABLE)->where('id', $row->id)->first();
    }

    /**
     * The run as the page reads it.
     *
     * @return array{id: string, flow: string, version: int, mode: string, subject: string, variant: ?string, signed_in: bool, at: ?string, answers: object, acts: object, pass: int, finished: bool, path: list<string>}
     */
    public function state(array $def, object $row, FlowHolder $holder): array
    {
        $answers = self::decode($row->answers);
        $facts = self::facts($row, $holder);

        return [
            'id' => (string) $row->id,
            'flow' => (string) $row->flow_id,
            'version' => (int) $row->flow_version,
            'mode' => (string) $row->mode,
            'subject' => (string) $row->subject_ref,
            // Lane GF7: the page draws the path with the same facts as the server.
            'variant' => $facts['variant'],
            'signed_in' => $holder->isPerson(),
            'at' => FlowPath::resumeAt($def, $row->at, $answers, $facts),
            'answers' => (object) $answers,
            'acts' => (object) self::currentActs($row),
            'pass' => (int) $row->pass,
            'finished' => $row->finished_at !== null,
            'path' => FlowPath::path($def, $answers, $facts),
        ];
    }

    /**
     * Keeps the answer of a choice, input or own step that is on the run's path now, or of one of
     * the flow's `extra_answers` (an answer kept outside the steps: the sound buttons of the first
     * start). The host of the flow makes the answer of a server step real first and says what to keep.
     */
    public function answer(array $def, object $row, FlowHolder $holder, string $stepId, mixed $answer): object
    {
        $extra = in_array($stepId, (array) ($def['extra_answers'] ?? []), true) && FlowPath::step($def, $stepId) === null;
        $step = $extra ? ['id' => $stepId, 'kind' => 'own', 'server' => true] : $this->shownStep($def, $row, $holder, $stepId);
        $host = FlowHosts::of($def);
        // Work row W-1028: a practice run makes nothing real. The answer of a server step is kept in
        // the practice run only: the host writes no setting and closes no setup step.
        $real = (string) $row->mode !== 'practice';
        if (($step['kind'] ?? null) === 'check' && is_array($answer) && ($answer['watch'] ?? null) === true) {
            // Work row W-1030: in "watch" the node answers the check step of a tour run itself. The
            // right answers stay on the node: the kept answer holds the score and no values.
            if (! Tour\FlowTour::is($row)) {
                throw new FlowRefusal(__('Answer every question.'), 422);
            }
            $clean = self::watched($step);
        } elseif ($real && ($step['kind'] ?? null) === 'own' && ! empty($step['server']) && $host->serves($def, $stepId)) {
            $clean = $host->stepAnswer($def, $row, $holder, $stepId, $this->clean($step, $answer)) ?? [];
            $clean = $this->clean($step, $clean);
        } else {
            $clean = $this->clean($step, $answer);
        }
        // The host may have moved the run on (a step that hands it over): the answers are read again.
        $answers = self::decode($this->fresh($row)->answers);
        $answers[$stepId] = $clean;
        $this->write($row->id, ['answers' => self::encode($answers), 'flow_version' => (int) ($def['version'] ?? 1)]);
        $kept = $this->fresh($row);
        if ($real) {
            $host->kept($def, $kept, $holder, $stepId, $clean);
        }

        return $kept;
    }

    /**
     * Goes on from the step on screen. The last step finishes the run. $skip: "Skip for now" on an
     * optional step. A skip does not wait for the step's `valid` rule; it never passes an act.
     */
    public function next(array $def, object $row, FlowHolder $holder, string $from, bool $skip = false): object
    {
        $step = $this->shownStep($def, $row, $holder, $from);
        $answers = self::decode($row->answers);
        $facts = self::facts($row, $holder);
        $kind = $step['kind'] ?? 'own';
        if ($kind === 'act' && ! isset(self::currentActs($row)[$from])) {
            throw new FlowRefusal(__('This step files its act first.'), 422);
        }
        if (in_array($kind, ['choice', 'input', 'check'], true) && empty($step['optional']) && ! array_key_exists($from, $answers)) {
            throw new FlowRefusal(__('Choose or fill in first.'), 422);
        }
        if (! ($skip && ! empty($step['optional'])) && ! FlowPath::canGoOn($def, $from, $answers, $facts)) {
            throw new FlowRefusal(__('Choose or fill in first.'), 422);
        }
        $next = FlowPath::next($def, $from, $answers, $facts);
        if ($next === null) {
            $this->write($row->id, ['at' => $from, 'finished_at' => now()]);
            if ($row->finished_at === null) {
                app(PracticeCompletions::class)->record($def, $this->fresh($row), $holder);
                self::journeysAfter($def, $row, $holder);
            }
        } else {
            $this->write($row->id, ['at' => $next]);
        }

        return $this->fresh($row);
    }

    /** One step back, along the branch the answers took. */
    public function back(array $def, object $row, FlowHolder $holder, string $from): object
    {
        $this->shownStep($def, $row, $holder, $from);
        $prev = FlowPath::prev($def, $from, self::decode($row->answers), self::facts($row, $holder));
        if ($prev !== null) {
            $this->write($row->id, ['at' => $prev, 'finished_at' => null]);
        }

        return $this->fresh($row);
    }

    /** Keeps the position: a step that shows on the run's path. */
    public function moveTo(array $def, object $row, FlowHolder $holder, string $at): object
    {
        $this->shownStep($def, $row, $holder, $at);
        if ($row->at !== $at) {
            $this->write($row->id, ['at' => $at]);
        }

        return $this->fresh($row);
    }

    /**
     * Starts the run again from the first step. The answers stay, so each step shows the earlier
     * choice. The pass goes up: the acts of the earlier pass stay as history and the act steps of
     * the new pass may file again.
     */
    public function restart(object $row, ?array $def = null, ?FlowHolder $holder = null): object
    {
        $values = ['at' => null, 'finished_at' => null, 'pass' => (int) $row->pass + 1];
        // Lane GF7: a finished run that starts again follows the variant its holder has now. A run
        // that is started again in the middle keeps the list it is on.
        if ($def !== null && $holder !== null && $row->finished_at !== null) {
            $values['variant'] = FlowHosts::of($def)->variant($def, $holder);
        }
        $this->write($row->id, $values);

        return $this->fresh($row);
    }

    /**
     * Work row W-0850: a real run of a person that finishes brings the journeys of its flow up to
     * the person's filed record (JourneyService::syncForFlow). A practice run marks no journey step.
     */
    private static function journeysAfter(array $def, object $row, FlowHolder $holder): void
    {
        if ((string) $row->mode !== 'real' || ! $holder->isPerson()) {
            return;
        }
        app(\App\Services\JourneyService::class)->syncForFlow($holder->user, (string) ($def['id'] ?? ''));
    }

    /** Ends the run. A practice run of a person records its completion (PracticeCompletions). */
    public function finish(object $row, ?array $def = null, ?FlowHolder $holder = null): object
    {
        if ($row->finished_at === null) {
            $this->write($row->id, ['finished_at' => now()]);
            if ($def !== null && $holder !== null) {
                app(PracticeCompletions::class)->record($def, $this->fresh($row), $holder);
                self::journeysAfter($def, $row, $holder);
            }
        }

        return $this->fresh($row);
    }

    /** The step, when it is a step of the flow and on the run's path now. */
    public function shownStep(array $def, object $row, FlowHolder $holder, string $stepId): array
    {
        $step = FlowPath::step($def, $stepId);
        if ($step === null) {
            throw new FlowRefusal(__('Unknown step.'), 404);
        }
        if (! FlowPath::isShown($step, self::decode($row->answers), self::facts($row, $holder))) {
            throw new FlowRefusal(__('This step is not on your path now.'), 409);
        }

        return $step;
    }

    /** The acts of the current pass, by step id. */
    public static function currentActs(object $row): array
    {
        $pass = (int) $row->pass;

        return array_filter(self::decode($row->acts), fn ($a) => is_array($a) && (int) ($a['pass'] ?? 0) === $pass && ($a['status'] ?? null) !== 'filing');
    }

    /** The answer of a step as it would be kept, checked against the step, and not kept (the practice proof walks in memory). */
    public function checked(array $step, mixed $answer): array
    {
        return $this->clean($step, $answer);
    }

    /** The answer of a step, checked against the step. */
    private function clean(array $step, mixed $answer): array
    {
        if (! is_array($answer)) {
            throw new FlowRefusal(__('An answer is an object.'), 422);
        }
        $json = json_encode($answer, JSON_UNESCAPED_UNICODE);
        if ($json === false || strlen($json) > self::MAX_ANSWER_BYTES) {
            throw new FlowRefusal(__('The answer is too large.'), 422);
        }

        return match ($step['kind'] ?? null) {
            'choice' => $this->cleanChoice($step, $answer),
            'input' => $this->cleanInput($step, $answer),
            'own' => $answer,
            'check' => self::grade($step, $answer),
            default => throw new FlowRefusal(__('This step keeps no answer.'), 422),
        };
    }

    /**
     * The answer of a check step, graded on the server: { values: {question: option}, right, of,
     * passed, again: [the questions answered wrong] }. The right options never go to the page (FlowRegistry::forPage drops them).
     */
    public static function grade(array $step, array $answer): array
    {
        $values = $answer['values'] ?? null;
        if (! is_array($values) || ($values !== [] && array_is_list($values))) {
            throw new FlowRefusal(__('Answer every question.'), 422);
        }
        $right = 0;
        $kept = [];
        $again = [];
        $questions = (array) ($step['questions'] ?? []);
        foreach ($questions as $q) {
            $v = $values[$q['id']] ?? null;
            $options = array_map(fn ($o) => $o['value'], (array) ($q['options'] ?? []));
            if (! is_string($v) || ! in_array($v, $options, true)) {
                throw new FlowRefusal(__('Answer every question.'), 422);
            }
            $kept[$q['id']] = $v;
            if ($v === ($q['answer'] ?? null)) {
                $right++;
            } else {
                // Ruling 2026-12-19: a wrong answer is asked again until it is right. The page
                // learns which questions to ask again, never the right option.
                $again[] = (string) $q['id'];
            }
        }
        $of = count($questions);
        $mark = (float) ($step['pass'] ?? 1);

        return ['values' => $kept, 'right' => $right, 'of' => $of, 'passed' => $of > 0 && $right >= (int) ceil($mark * $of - 1e-9), 'again' => $again];
    }

    /**
     * Work row W-1030: the kept answer of a check step the node answered itself (the "watch" mode of
     * the grand tour). Passed, with the full score and no values: the page learns no right option.
     */
    public static function watched(array $step): array
    {
        $of = count((array) ($step['questions'] ?? []));

        return ['values' => new \stdClass, 'right' => $of, 'of' => $of, 'passed' => $of > 0, 'again' => [], 'watched' => true];
    }

    private function cleanChoice(array $step, array $answer): array
    {
        $values = array_map(fn ($o) => $o['value'], $step['options']);
        if (! empty($step['many'])) {
            $picked = $answer['values'] ?? null;
            if (! is_array($picked) || ! array_is_list($picked) || array_diff($picked, $values) !== [] || count(array_unique($picked)) !== count($picked)) {
                throw new FlowRefusal(__('Choose from the options.'), 422);
            }

            return ['values' => array_values($picked)];
        }
        $v = $answer['value'] ?? null;
        if (! is_string($v) || ! in_array($v, $values, true)) {
            throw new FlowRefusal(__('Choose one of the options.'), 422);
        }

        return ['value' => $v];
    }

    private function cleanInput(array $step, array $answer): array
    {
        $out = [];
        foreach ($step['fields'] as $f) {
            $v = $answer[$f['name']] ?? null;
            if (is_string($v)) {
                $v = trim($v);
            }
            if ($v === null || $v === '') {
                if (! empty($f['required'])) {
                    throw new FlowRefusal(__('Fill in every field that is needed.'), 422);
                }

                continue;
            }
            $v = match ($f['type']) {
                'number' => is_numeric($v) ? $v + 0 : throw new FlowRefusal(__('A number is needed.'), 422),
                'date' => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : throw new FlowRefusal(__('A date is needed.'), 422),
                // A time of day is kept as HH:MM (24 hours), the value of a native time field.
                'time' => (is_string($v) ? FlowClock::parse($v) : null) ?? throw new FlowRefusal(__('A time is needed.'), 422),
                default => is_string($v) ? $v : throw new FlowRefusal(__('Text is needed.'), 422),
            };
            if (is_string($v) && isset($f['max']) && mb_strlen($v) > (int) $f['max']) {
                throw new FlowRefusal(__('The text is too long.'), 422);
            }
            $out[$f['name']] = $v;
        }

        return $out;
    }

    public function write(string $id, array $values): void
    {
        DB::table(self::TABLE)->where('id', $id)->update($values + ['updated_at' => now()]);
    }

    /** @return array<string, mixed> */
    public static function decode(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        $v = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($v) ? $v : [];
    }

    public static function encode(array $v): string
    {
        return json_encode($v === [] ? new \stdClass : $v, JSON_UNESCAPED_UNICODE);
    }
}
