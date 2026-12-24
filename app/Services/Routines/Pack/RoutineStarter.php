<?php

namespace App\Services\Routines\Pack;

use App\Services\Credentials\ServiceUses;
use App\Services\Routines\RoutineFlow;
use App\Services\Routines\Routines;
use Illuminate\Support\Facades\DB;

/**
 * Lane routine-pack (W-0677). The tool "Routines" of the tool catalog (rpk_routines).
 *
 * With the action "list" it lists the person's own routines, and for each one how it starts:
 *   button  always: the button on the routines page and in the workflow editor
 *   time    when it has a time of day
 *   repeat  when it starts again every few minutes
 *   voice   when it has words that start it
 * With the action "start" it starts one of the person's routines by its name, as a press of the
 * button would. Each step of that routine that changes something still asks the person first.
 * A routine cannot start a routine with this tool, so a routine never starts itself in a loop.
 */
class RoutineStarter
{
    /**
     * How one routine row starts.
     *
     * @return list<string>
     */
    public static function starts(object $routine): array
    {
        $out = ['button'];
        if (! empty($routine->run_at)) {
            $out[] = 'time';
        }
        if (! empty($routine->repeat_minutes)) {
            $out[] = 'repeat';
        }
        if (! empty($routine->phrase)) {
            $out[] = 'voice';
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $args  action (list or start) and name
     * @return array{text: string, data: array<string, mixed>}
     */
    public function tool(string $userId, array $args): array
    {
        $action = (string) ($args['action'] ?? 'list');
        if ($action === 'start') {
            if (ServiceUses::current() === ServiceUses::ROUTINES) {
                return ['text' => __('A routine cannot start another routine.'), 'data' => []];
            }
            $routines = app(Routines::class);
            $r = $routines->byName($userId, (string) ($args['name'] ?? ''));
            if ($r === null) {
                return ['text' => __('You have no routine with that name that is switched on.'), 'data' => []];
            }
            $said = $routines->run($userId, (string) $r->id, 'button');

            return ['text' => $said ?? __('That routine is gone.'), 'data' => ['routine' => (string) $r->id]];
        }
        $rows = DB::table('routines')->where('user_id', $userId)->whereNull('deleted_at')
            ->when(RoutineFlow::ready(), fn ($q) => $q->where('owner_kind', 'person'))->orderBy('name')->limit(Routines::MAX_PER_PERSON)->get();
        $list = $rows->map(fn ($r) => ['id' => (string) $r->id, 'name' => (string) $r->name, 'enabled' => (bool) $r->enabled,
            'run_at' => $r->run_at, 'starts' => self::starts($r)])->values()->all();
        if ($list === []) {
            return ['text' => __('You have no routines. You can add one from a template on the Routines page.'), 'data' => ['routines' => []]];
        }
        $lines = array_map(fn ($r) => '- '.$r['name'].': '.self::words($r), $list);

        return ['text' => __("Your routines:\n:lines", ['lines' => implode("\n", $lines)]), 'data' => ['routines' => $list]];
    }

    /** How a routine starts, in plain words. */
    private static function words(array $r): string
    {
        // Each way to start puts the words so far into a new sentence, so a language orders them as it needs.
        $said = __('starts by button');
        if (in_array('time', $r['starts'], true)) {
            $said = __(':said, at :time', ['said' => $said, 'time' => $r['run_at']]);
        }
        if (in_array('repeat', $r['starts'], true)) {
            $said = __(':said, by repeat', ['said' => $said]);
        }
        if (in_array('voice', $r['starts'], true)) {
            $said = __(':said, by its words', ['said' => $said]);
        }

        return $said.'.'.($r['enabled'] ? '' : ' '.__('It is switched off.'));
    }
}
