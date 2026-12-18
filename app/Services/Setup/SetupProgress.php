<?php

namespace App\Services\Setup;

use App\Models\JourneyProgress;
use App\Models\User;
use App\Services\AchievementService;
use App\Support\SetupSteps;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Setup flow wave V1 (W-0774, W-0775, design steps R9, R10, S1.4 and S9.12): the progress of the
 * setup flow. The store is the table setup_progress; the journeys hold only the two medals.
 *
 * A row is one half of one step: scope 'box' (subject 'box', one row per box) or scope 'person'
 * (subject the user id, one row per person). A split step (scope 'both' in the step list) has one
 * row per half. The halves a person answers are SetupSteps::scopes($id, $ctx).
 *
 * THE PROBE WINS over the stored row. The probe of the handler comes first, then StepProbes:
 *   probe 'done' or 'running'  the state is the probe;
 *   probe 'not_started'        a stored skipped or parked stays (the person chose it); a stored
 *                              done or running is stale and the state is not_started;
 *   no probe                   the stored state, or not_started.
 */
class SetupProgress
{
    /** The states a row stores. */
    public const STORED = ['done', 'skipped', 'parked', 'running'];

    /** Every state a step can show. */
    public const STATES = ['done', 'skipped', 'parked', 'running', 'not_started'];

    public const TABLE = 'setup_progress';

    /** The journeys that hold the two medals: the box journey (owner) and the person journey. */
    public const BOX_JOURNEY = 'set-up-your-node';

    public const PERSON_JOURNEY = 'get-started';

    private ?StepProbes $probes = null;

    /**
     * The probe answers of one read (one card() or state() call), by step id and user. Each read
     * starts empty: a controller instance outlives one request (the route keeps it), so an answer
     * kept from an earlier request would hide a step that closed since.
     *
     * @var array<string, ?string>
     */
    private array $probed = [];

    /**
     * Records one half of a step: insert or update the row, run_count plus one. Never throws.
     * $scope is 'box' or 'person'. A person row needs $userId. $userId of a box row is who did it.
     */
    public function record(string $stepId, string $scope, ?string $userId, string $state = 'done', ?string $summary = null): void
    {
        rescue(fn () => $this->write($stepId, $scope, $userId, $state, $summary, true), null, false);
    }

    /**
     * Updates the state and summary of a run that goes on (a new page of the same walk) with no
     * new run counted: run_count stays. Never throws.
     */
    public function update(string $stepId, string $scope, ?string $userId, string $state, ?string $summary = null): void
    {
        rescue(fn () => $this->write($stepId, $scope, $userId, $state, $summary, false), null, false);
    }

    /**
     * Sets one half of a step to skipped or parked, or clears it (not_started), with no run counted.
     * Never throws. Returns false when nothing could be written.
     *
     * A half whose state is done (halfState: the probe, or with no probe the stored row) is refused:
     * a mark is a choice about an open step (SetupStepsController::mark answers 409 first). A stored
     * done row that the probe makes stale (probe not_started) is an open step on the card, so the
     * mark applies: skipped or parked updates the row and keeps its done_at and run_count;
     * not_started keeps the row, because the state already reads not_started.
     * $user is the person the probe reads; when null it is loaded from $userId.
     */
    public function mark(string $stepId, string $scope, ?string $userId, string $state, ?User $user = null): bool
    {
        return (bool) rescue(function () use ($stepId, $scope, $userId, $state, $user) {
            if ($user === null && $userId !== null && $userId !== '') {
                $user = rescue(fn () => User::query()->find($userId), null, false);
            }
            $stored = $this->storedState($stepId, $scope, $userId);
            if ($this->halfState($stepId, $scope, $userId, $user) === 'done') {
                return false;
            }
            if ($state === 'not_started' && $stored === 'done') {
                return $this->subject($scope, $userId) !== null;
            }
            if ($state === 'not_started') {
                $subject = $this->subject($scope, $userId);
                if ($subject === null || ! $this->ready()) {
                    return false;
                }
                DB::table(self::TABLE)->where('scope', $scope)->where('subject', $subject)->where('step_id', $stepId)->delete();

                return true;
            }

            return $this->write($stepId, $scope, $userId, $state, null, false);
        }, false, false);
    }

    /** The stored state of one half of a step, or null when no row is stored. Never throws. */
    public function storedState(string $stepId, string $scope, ?string $userId): ?string
    {
        return rescue(function () use ($stepId, $scope, $userId) {
            $subject = $this->subject($scope, $userId);
            if ($subject === null || ! $this->ready()) {
                return null;
            }
            $state = DB::table(self::TABLE)->where('scope', $scope)->where('subject', $subject)->where('step_id', $stepId)->value('state');

            return $state === null ? null : (string) $state;
        }, null, false);
    }

    /**
     * The state of one half of a step as the card shows it: the probe wins over the stored row
     * (resolve). Never throws. $user is the person the probe reads.
     */
    public function halfState(string $stepId, string $scope, ?string $userId, ?User $user = null): string
    {
        return (string) rescue(function () use ($stepId, $scope, $userId, $user) {
            $this->probed = [];

            return $this->resolve($this->probe($stepId, $user), $this->storedState($stepId, $scope, $userId));
        }, 'not_started', false);
    }

    /**
     * The state of one step for a person: done, skipped, parked, running or not_started.
     * $halves defaults to the halves of the row (a split step: both halves with a person, the box
     * half without one).
     */
    public function state(string $stepId, ?User $user, ?array $halves = null): string
    {
        $row = SetupSteps::find($stepId);
        if ($row === null) {
            return 'not_started';
        }
        $this->probed = [];
        $halves ??= $this->halvesOf($row, $user);
        $stored = $this->storedFor($user, [$stepId]);
        $states = [];
        foreach ($halves as $half) {
            $states[] = $this->resolve($this->probe($stepId, $user), $stored[$half][$stepId]['state'] ?? null);
        }

        return self::combine($states);
    }

    /**
     * The stored rows a person may see: the box rows and the person's own rows.
     *
     * @return list<array{scope: string, step_id: string, state: string, summary: ?string, run_count: int, done_at: ?string}>
     */
    public function rows(?User $user): array
    {
        $out = [];
        foreach ($this->storedFor($user) as $byStep) {
            foreach ($byStep as $row) {
                $out[] = $row;
            }
        }

        return $out;
    }

    /**
     * The Finish setting up card for a person: every step of the setup walk that shows in $ctx,
     * by stage, with its state. A later person sees own rows only: the step list filter for the
     * context hides the box steps, and a split step gives a later person its person half only.
     *
     * @return array{stages: list<array>, continue: ?string, box_done: bool, person_done: bool, progress: array{box: array, person: array}}
     */
    public function card(array $ctx, ?User $user): array
    {
        $this->probed = [];
        $ids = SetupSteps::visible($ctx, 'setup');
        $stored = $this->storedFor($user, $ids);
        $byStage = [];
        $continue = null;
        $boxStates = [];
        $personStates = [];
        foreach ($ids as $id) {
            $row = SetupSteps::find($id) ?? [];
            $halves = array_values(array_filter(SetupSteps::scopes($id, $ctx), fn ($h) => $h === 'box' || $user !== null));
            if ($halves === []) {
                continue;
            }
            $probe = $this->probe($id, $user);
            $states = [];
            $summary = null;
            foreach ($halves as $half) {
                $one = $this->resolve($probe, $stored[$half][$id]['state'] ?? null);
                $states[] = $one;
                $summary ??= $stored[$half][$id]['summary'] ?? null;
                if ($half === 'box') {
                    $boxStates[] = $one;
                } else {
                    $personStates[] = $one;
                }
            }
            $state = self::combine($states);
            $handler = SetupSteps::handler($id);
            $step = [
                'id' => $id,
                'state' => $state,
                'kind' => (string) ($row['kind'] ?? 'offered'),
                'asked' => array_values((array) ($row['asked'] ?? [])),
                'repeat' => (string) ($row['repeat'] ?? 'yes'),
                'summary' => $summary,
                'built' => $handler !== null && $handler->component() !== '',
                'href' => '/setup/stage/'.$id,
            ];
            $stage = (string) ($row['stage'] ?? '');
            $byStage[$stage][] = $step;
            if ($continue === null && ! in_array($state, ['done', 'skipped'], true)) {
                $continue = self::continueUrl($step);
            }
        }

        $stages = [];
        foreach (SetupSteps::stages() as $stage) {
            if (! isset($byStage[$stage])) {
                continue;
            }
            $steps = $byStage[$stage];
            $next = null;
            foreach ($steps as $step) {
                if (! in_array($step['state'], ['done', 'skipped'], true)) {
                    $next = self::continueUrl($step);
                    break;
                }
            }
            $stages[] = [
                'id' => $stage,
                'state' => self::stageState(array_column($steps, 'state'), array_column($steps, 'kind')),
                'continue' => $next,
                'href' => '/setup/stage/'.$stage,
                'steps' => $steps,
            ];
        }

        return [
            'stages' => $stages,
            'continue' => $continue,
            'box_done' => $boxStates !== [] && self::allClosed($boxStates),
            'person_done' => $personStates !== [] && self::allClosed($personStates),
            'progress' => ['box' => self::tally($boxStates), 'person' => self::tally($personStates)],
        ];
    }

    /**
     * The one count of setup progress (lane F2). The box half and the person half of the steps,
     * each as closed (done or skipped) over total. Every page that shows setup progress reads
     * these two counts: the Finish setting up card, the This box home and the box setup page.
     *
     * @param  list<string>  $states
     * @return array{closed: int, total: int, done: bool}
     */
    public static function tally(array $states): array
    {
        $closed = count(array_filter($states, fn ($s) => $s === 'done' || $s === 'skipped'));

        return ['closed' => $closed, 'total' => count($states), 'done' => $states !== [] && $closed === count($states)];
    }

    /**
     * The progress counts alone, for a page that shows them without the card. Never throws:
     * when the steps cannot be read the counts are null.
     *
     * @return array{box: array{closed: int, total: int, done: bool}, person: array{closed: int, total: int, done: bool}}|null
     */
    public function progress(array $ctx, ?User $user): ?array
    {
        return rescue(fn () => $this->card($ctx, $user)['progress'], null, false);
    }

    /**
     * Gives the medal of a journey when its rows are all done or skipped. The journey is never the
     * store: it is completed once, here, and only holds the medal. The caller decides that the rows
     * are closed (SetupStepsController::index reads card()). Never throws.
     *
     * The two setup journeys have status 'awarded', so JourneyService::markStep (the address any
     * person can call by hand) refuses them. This method writes the completed progress row and the
     * medal itself, through AchievementService, the one writer of the medal ledger.
     */
    public function award(User $user, string $journeyId): void
    {
        rescue(function () use ($user, $journeyId) {
            $journey = config('cga.journeys.'.$journeyId);
            if (! is_array($journey) || ($journey['status'] ?? null) !== 'awarded' || ! Schema::hasTable('journey_progress')) {
                return;
            }
            DB::transaction(function () use ($user, $journeyId, $journey) {
                $progress = JourneyProgress::query()
                    ->where('user_id', (string) $user->id)
                    ->where('journey_id', $journeyId)
                    ->lockForUpdate()
                    ->first();
                if ($progress?->completed_at !== null) {
                    return;
                }
                $progress ??= new JourneyProgress(['user_id' => (string) $user->id, 'journey_id' => $journeyId]);
                $progress->steps_done = array_keys(array_values((array) ($journey['steps'] ?? [])));
                $progress->completed_at = now();
                $progress->save();
                app(AchievementService::class)->awardSelf($user, $journeyId);
            });
        }, null, false);
    }

    /**
     * The state of a stage. $kinds holds the kind of each step, in the order of $states.
     *
     * The required and fixed steps decide the stage: the stage is done when each of them is done
     * or skipped. An offered or deeper step that is still open stays listed on the card with its
     * own state and keeps the card open, but it does not hold the stage open (design S1.4: after
     * the first run stage 1 is done and S1.5 is the first item on the card). A stage with no
     * required or fixed step reads all its steps. With no kinds, all steps decide.
     */
    public static function stageState(array $states, array $kinds = []): string
    {
        $deciding = [];
        foreach (array_values($states) as $i => $state) {
            if (in_array($kinds[$i] ?? 'required', ['required', 'fixed'], true)) {
                $deciding[] = $state;
            }
        }
        if ($deciding !== [] && self::allClosed($deciding)) {
            return 'done';
        }
        foreach (['running', 'parked'] as $state) {
            if (in_array($state, $states, true)) {
                return $state;
            }
        }
        if ($deciding === [] && $states !== [] && self::allClosed($states)) {
            return 'done';
        }

        return 'not_started';
    }

    /** The state of a step from the states of its halves. */
    public static function combine(array $states): string
    {
        if ($states === []) {
            return 'not_started';
        }
        if (array_diff($states, ['done']) === []) {
            return 'done';
        }
        if (self::allClosed($states)) {
            return 'skipped';
        }
        foreach (['running', 'parked'] as $state) {
            if (in_array($state, $states, true)) {
                return $state;
            }
        }

        return 'not_started';
    }

    /** The probe answer of a step: the handler first, then StepProbes. Never throws. */
    public function probe(string $stepId, ?User $user): ?string
    {
        $key = $stepId.'|'.($user?->id ?? '');
        if (array_key_exists($key, $this->probed)) {
            return $this->probed[$key];
        }
        $answer = rescue(fn () => SetupSteps::handler($stepId)?->probe($user), null, false);
        if (! in_array($answer, ['done', 'running', 'not_started'], true)) {
            $this->probes ??= new StepProbes;
            $answer = $this->probes->probe($stepId, $user);
        }

        return $this->probed[$key] = in_array($answer, ['done', 'running', 'not_started'], true) ? $answer : null;
    }

    /** The probe wins over the stored state, except that a choice to skip or park stays. */
    private function resolve(?string $probe, ?string $stored): string
    {
        if ($probe === 'done' || $probe === 'running') {
            return $probe;
        }
        if ($probe === 'not_started') {
            return in_array($stored, ['skipped', 'parked'], true) ? $stored : 'not_started';
        }

        return in_array($stored, self::STORED, true) ? $stored : 'not_started';
    }

    private static function allClosed(array $states): bool
    {
        return array_diff($states, ['done', 'skipped']) === [];
    }

    /** Continue opens the real page of a step that has one, else the card page of the step. */
    private static function continueUrl(array $step): string
    {
        return $step['built'] ? '/setup/walk/'.$step['id'] : $step['href'];
    }

    /** @return list<string> */
    private function halvesOf(array $row, ?User $user): array
    {
        return match ((string) ($row['scope'] ?? 'person')) {
            'none' => [],
            'box' => ['box'],
            'both' => $user === null ? ['box'] : ['box', 'person'],
            default => $user === null ? [] : ['person'],
        };
    }

    private function subject(string $scope, ?string $userId): ?string
    {
        return match ($scope) {
            'box' => 'box',
            'person' => $userId === null || $userId === '' ? null : $userId,
            default => null,
        };
    }

    private function ready(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    private function write(string $stepId, string $scope, ?string $userId, string $state, ?string $summary, bool $countRun): bool
    {
        $subject = $this->subject($scope, $userId);
        if ($subject === null || ! in_array($state, self::STORED, true) || SetupSteps::find($stepId) === null || ! $this->ready()) {
            return false;
        }
        $by = $userId ?? rescue(fn () => auth()->id(), null, false);
        $by = $by === null ? null : (string) $by;
        $summary = $summary === null ? null : Str::limit($summary, 250, '');
        $now = now();
        $key = ['scope' => $scope, 'subject' => $subject, 'step_id' => $stepId];
        $existing = DB::table(self::TABLE)->where($key)->first();
        $values = ['state' => $state, 'updated_at' => $now];
        if ($summary !== null) {
            $values['summary'] = $summary;
        }
        if ($state === 'done') {
            $values['done_at'] = $now;
            $values['done_by'] = $by;
        }
        if ($existing !== null) {
            if ($countRun) {
                $values['run_count'] = (int) $existing->run_count + 1;
            }
            DB::table(self::TABLE)->where('id', $existing->id)->update($values);

            return true;
        }
        DB::table(self::TABLE)->insert($key + $values + [
            'id' => (string) Str::uuid(),
            'run_count' => $countRun ? 1 : 0,
            'created_at' => $now,
        ]);

        return true;
    }

    /**
     * The stored rows a person may see, by half and step id: the box rows and the person's rows.
     *
     * @return array<string, array<string, array>>
     */
    private function storedFor(?User $user, ?array $ids = null): array
    {
        $out = ['box' => [], 'person' => []];
        if (! (bool) rescue(fn () => $this->ready(), false, false)) {
            return $out;
        }
        $rows = rescue(function () use ($user, $ids) {
            $query = DB::table(self::TABLE)->where(function ($q) use ($user) {
                $q->where(fn ($b) => $b->where('scope', 'box')->where('subject', 'box'));
                if ($user !== null) {
                    $q->orWhere(fn ($p) => $p->where('scope', 'person')->where('subject', (string) $user->id));
                }
            });
            if ($ids !== null) {
                $query->whereIn('step_id', $ids === [] ? [''] : $ids);
            }

            return $query->get(['scope', 'step_id', 'state', 'summary', 'run_count', 'done_at'])->all();
        }, [], false);
        foreach ($rows as $row) {
            $out[(string) $row->scope][(string) $row->step_id] = [
                'scope' => (string) $row->scope,
                'step_id' => (string) $row->step_id,
                'state' => (string) $row->state,
                'summary' => $row->summary === null ? null : (string) $row->summary,
                'run_count' => (int) $row->run_count,
                'done_at' => $row->done_at === null ? null : (string) $row->done_at,
            ];
        }

        return $out;
    }
}
