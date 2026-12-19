<?php

namespace App\Services\Flows\Home;

use App\Services\Flows\FlowHolder;
use App\Services\Routines\Routines;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Lane GF5-C: the services of the make-routine flow (resources/flows/make-routine.json).
 *
 *   routines.save  makes the person's own routine through Routines::store, the same call the
 *                  routines page makes (RoutinesController::saved): the name, the steps the person
 *                  picked, and how it starts (spoken words, the button, or a time of day).
 *   routines.run   runs the routine of that name once through Routines::run, as the Run button of
 *                  the routines page does ('button').
 *   routines.last  (read) what the newest run of that routine said, step by step.
 *
 * The steps a person picks here are the plain kinds of the first routines page (Routines::KINDS):
 * say a line, read the day's events, read the tasks due today. Branches and tool steps are made in
 * the workflow editor.
 */
final class RoutineGuide
{
    /** The step choices of the flow and the routine step kind each one makes, in the order they run. */
    public const STEPS = ['say' => 'say', 'events' => 'events', 'tasks' => 'tasks_due'];

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        return match ($id) {
            'routines.save' => $this->save($holder, $payload),
            'routines.run' => $this->runOnce($holder, $payload),
            'routines.last' => $this->last($holder, $payload),
        };
    }

    private function save(FlowHolder $holder, array $p): array
    {
        $picked = array_values(array_filter((array) ($p['steps'] ?? []), 'is_string'));
        $steps = [];
        foreach (self::STEPS as $choice => $kind) {
            if (! in_array($choice, $picked, true)) {
                continue;
            }
            $steps[] = $kind === 'say' ? ['kind' => 'say', 'text' => trim((string) ($p['line'] ?? ''))] : ['kind' => $kind];
        }
        if ($steps === []) {
            return ['status' => 'refused', 'reason' => 'Pick at least one thing for the routine to do.'];
        }
        if (in_array('say', $picked, true) && trim((string) ($p['line'] ?? '')) === '') {
            return ['status' => 'refused', 'reason' => 'Type the line the routine says.'];
        }
        $start = (string) ($p['start'] ?? 'button');
        $runAt = null;
        if ($start === 'time') {
            $runAt = self::clock((string) ($p['time'] ?? ''));
            if ($runAt === null) {
                return ['status' => 'refused', 'reason' => 'Type the time like 07:30 or 7:30 am.'];
            }
        }
        $phrase = $start === 'voice' ? trim((string) ($p['phrase'] ?? '')) : '';
        if ($start === 'voice' && $phrase === '') {
            return ['status' => 'refused', 'reason' => 'Type the words that start the routine.'];
        }
        $saved = app(Routines::class)->store((string) $holder->userId(), null, [
            'name' => (string) ($p['name'] ?? ''), 'phrase' => $phrase !== '' ? $phrase : null, 'steps' => $steps,
            'run_at' => $runAt, 'days' => [], 'enabled' => true,
        ]);
        if (is_string($saved)) {
            return ['status' => 'refused', 'reason' => $saved];
        }

        return ['status' => 'accepted', 'words' => 'Saved the routine '.trim((string) $p['name']).'.'];
    }

    private function runOnce(FlowHolder $holder, array $p): array
    {
        $uid = (string) $holder->userId();
        $routine = app(Routines::class)->byName($uid, (string) ($p['name'] ?? ''));
        if ($routine === null) {
            return ['status' => 'refused', 'reason' => 'That routine is not saved, or it is switched off.'];
        }
        $said = app(Routines::class)->run($uid, (string) $routine->id, 'button');
        if ($said === null) {
            return ['status' => 'refused', 'reason' => 'That routine is gone.'];
        }

        return ['status' => 'accepted', 'words' => $said];
    }

    /** What the newest run of the routine of that name said. */
    private function last(FlowHolder $holder, array $p): array
    {
        $uid = (string) $holder->userId();
        $name = (string) ($p['answers']['name']['name'] ?? '');
        $routine = $name !== '' ? app(Routines::class)->byName($uid, $name) : null;
        $said = $routine !== null
            ? DB::table('routine_runs')->where('routine_id', $routine->id)->where('user_id', $uid)->orderByDesc('created_at')->value('said')
            : null;

        return ['status' => 'read', 'words' => is_string($said) && $said !== '' ? $said : 'The routine has not run yet.'];
    }

    /** A time of day as the routines page stores it (HH:MM, 24 hours), or null. "7:30 am", "19:05", "7 pm". */
    public static function clock(string $typed): ?string
    {
        $t = strtolower(trim(preg_replace('/\s+/', ' ', $typed) ?? ''));
        if (! preg_match('/^(\d{1,2})(?:[:.](\d{2}))?\s*(am|pm|a\.m\.|p\.m\.)?$/', $t, $m)) {
            return null;
        }
        $h = (int) $m[1];
        $min = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : 0;
        $half = str_starts_with($m[3] ?? '', 'p') ? 'pm' : (str_starts_with($m[3] ?? '', 'a') ? 'am' : '');
        if ($min > 59 || ($half === '' && $h > 23) || ($half !== '' && ($h < 1 || $h > 12))) {
            return null;
        }
        if ($half === 'pm' && $h < 12) {
            $h += 12;
        } elseif ($half === 'am' && $h === 12) {
            $h = 0;
        }

        return Carbon::createFromTime($h, $min)->format('H:i');
    }
}
