<?php

namespace App\Services\Routines\Pack;

use App\Services\Assistant\ToolCatalog;
use App\Services\Routines\RoutineFlow;
use App\Services\Routines\RoutineOwners;
use App\Services\Routines\Routines;
use App\Services\Routines\RoutineTools;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane routine-pack (W-0677). The built-in routine templates of the node, and the placeholders a
 * person fills before a routine is used.
 *
 * Each template is one file of the stored routine shape (RoutineFlow, format "cga-routine",
 * version 2) under resources/routine_pack/. A template holds no personal value. Where a routine
 * needs one (which room, which time) the file holds a placeholder (see Placeholders). Each step of
 * a template is a step kind of the engine, and each tool step names a tool of the tool catalog.
 * No step of a template is approved in advance: a step that changes something asks the person
 * each time, until the person changes that in the editor.
 *
 * A person adds a template in two steps on the routines page: pick it, then fill its placeholders
 * and its name. The routine is saved through Routines::store, with the same checks as a routine
 * built by hand.
 */
class RoutinePack
{
    /**
     * The templates, in the order the page shows them, each with the default of each placeholder.
     * The default is what a test run uses and what the form shows first.
     */
    public const TEMPLATES = [
        'morning_brief' => ['time' => '07:00'],
        'good_night' => ['room' => ''],
        'leave_home' => ['room' => ''],
        'arrive_home' => ['title' => '', 'room' => ''],
        'timer_chain' => ['minutes' => '10', 'minutes_2' => '5'],
        'daily_digest' => ['time' => '18:00'],
        'media_evening' => ['room' => '', 'level' => '30', 'screen' => ''],
        'door_watch' => ['device' => 'front door'],
    ];

    /** The folder of the template files. */
    public static function folder(): string
    {
        return resource_path('routine_pack');
    }

    /**
     * One template file as it is stored, or null when there is no such template.
     *
     * @return array<string, mixed>|null
     */
    public static function file(string $id): ?array
    {
        if (! isset(self::TEMPLATES[$id])) {
            return null;
        }
        $path = self::folder().'/'.$id.'.json';
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return is_array($data) ? $data : null;
    }

    /**
     * The templates for the page: id, name, the steps in plain words, the trigger, and the
     * placeholders with their kind and default.
     *
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        $out = [];
        foreach (self::TEMPLATES as $id => $defaults) {
            $file = self::file($id);
            if ($file === null) {
                continue;
            }
            $out[] = [
                'id' => $id, 'name' => (string) ($file['name'] ?? $id), 'phrase' => $file['phrase'] ?? null,
                'run_at' => $file['run_at'] ?? null, 'days' => $file['days'] ?? [],
                'steps' => array_map(fn ($s) => ['kind' => (string) ($s['kind'] ?? ''), 'label' => (string) ($s['label'] ?? ''),
                    'tool' => $s['tool'] ?? null, 'tool_name' => isset($s['tool']) ? RoutineTools::name((string) $s['tool']) : null], (array) ($file['steps'] ?? [])),
                'fills' => array_map(fn ($key) => ['key' => $key, 'kind' => Placeholders::kindOf($key), 'default' => (string) ($defaults[$key] ?? '')], Placeholders::keys($file)),
            ];
        }

        return $out;
    }

    /**
     * Checks one routine file against the stored shape, without the person's switches: the file
     * reads as a routine file, each step is a kind the engine knows with only the fields of that
     * kind, each tool is in the tool catalog and built, the values of each tool step pass the
     * tool's own list, no step is approved in advance, and each link names a step of the routine.
     * Returns null when the file is right, or a sentence.
     *
     * @param  array<string, mixed>  $file
     */
    public static function check(array $file): ?string
    {
        $parsed = RoutineFlow::parse((string) json_encode($file, JSON_UNESCAPED_UNICODE));
        if (is_string($parsed)) {
            return $parsed;
        }
        $steps = $parsed['steps'];
        if ($steps === [] || count($steps) > Routines::MAX_STEPS) {
            return __('A routine has between 1 and :max_steps steps.', ['max_steps' => Routines::MAX_STEPS]);
        }
        $ids = [];
        foreach ($steps as $s) {
            if (! is_array($s) || ! is_string($s['id'] ?? null) || ! preg_match('/^[a-z][a-z0-9_]{0,31}$/', $s['id']) || isset($ids[$s['id']])) {
                return __('Each step needs its own id.');
            }
            $ids[$s['id']] = true;
        }
        foreach ($steps as $i => $s) {
            $n = $i + 1;
            $kind = (string) ($s['kind'] ?? '');
            $handler = RoutineFlow::kind($kind);
            if ($handler === null) {
                return __('Step :count is not a kind this box knows.', ['count' => $n]);
            }
            if (array_diff(array_map('strval', array_keys($s)), array_merge(RoutineFlow::SHARED, $handler->fields())) !== []) {
                return __('Step :count has a field this box does not know.', ['count' => $n]);
            }
            if ($kind === RoutineTools::KIND) {
                $tool = ToolCatalog::find((string) ($s['tool'] ?? ''));
                if ($tool === null || $tool['status'] === 'not_built') {
                    return __('Step :count names a tool this box does not have.', ['count' => $n]);
                }
                // Lane sec-injection (W-0657): the read of a file drops the mark, so the template's own step is checked here.
                if (! empty($s['pre_approved']) || (is_array($file['steps'][$i] ?? null) && ! empty($file['steps'][$i]['pre_approved']))) {
                    return __('Step :count is approved in advance. A template never is.', ['count' => $n]);
                }
                $args = app(RoutineTools::class)->checkArgs((string) $s['tool'], is_array($s['args'] ?? null) ? $s['args'] : []);
                if (is_string($args)) {
                    return 'Step '.$n.': '.$args;
                }
            } else {
                $own = $handler->clean('', $s);
                if (is_string($own)) {
                    return 'Step '.$n.': '.$own;
                }
            }
            foreach (['next', 'then', 'else'] as $way) {
                if (isset($s[$way]) && $s[$way] !== 'end' && ! isset($ids[$s[$way]])) {
                    return __('Step :count goes on to a step that does not exist.', ['count' => $n]);
                }
            }
        }

        return null;
    }

    /**
     * Checks the values the person filled in for these placeholder keys. Missing values take the
     * default. Returns the checked values, or a sentence for the first value that cannot be kept.
     *
     * @param  list<string>  $keys
     * @param  array<string, mixed>  $given
     * @param  array<string, string>  $defaults
     * @return array<string, string|int>|string
     */
    public static function checkFills(array $keys, array $given, array $defaults = []): array|string
    {
        $out = [];
        foreach ($keys as $key) {
            $kind = Placeholders::kindOf($key) ?? 'text';
            $value = array_key_exists($key, $given) ? $given[$key] : ($defaults[$key] ?? '');
            $kept = Placeholders::check($kind, $value);
            if ($kept === null) {
                return Placeholders::refusal($kind);
            }
            $out[$key] = $kept;
        }

        return $out;
    }

    /**
     * The template with its placeholders filled, as a routine file. Null when there is no such
     * template, or a sentence when a value cannot be kept.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>|string|null
     */
    public static function filled(string $id, array $values = []): array|string|null
    {
        $file = self::file($id);
        if ($file === null) {
            return null;
        }
        $fills = self::checkFills(Placeholders::keys($file), $values, self::TEMPLATES[$id]);
        if (is_string($fills)) {
            return $fills;
        }

        return Placeholders::fill($file, $fills);
    }

    /**
     * Adds one template as a routine of the person. $name, when given, takes the place of the
     * template's name. Returns the id of the new routine, or a sentence.
     *
     * @param  array<string, mixed>  $values
     * @return array{id: string}|string
     */
    public function add(string $userId, string $id, array $values, ?string $name = null): array|string
    {
        $file = self::filled($id, $values);
        if ($file === null) {
            return __('That template does not exist.');
        }
        if (is_string($file)) {
            return $file;
        }
        if ($name !== null && trim($name) !== '') {
            $file['name'] = mb_substr(trim($name), 0, 80);
        }
        $parsed = RoutineFlow::parse((string) json_encode($file, JSON_UNESCAPED_UNICODE));
        if (is_string($parsed)) {
            return $parsed;
        }
        // The person picked and filled the template, so it starts switched on.
        $saved = app(Routines::class)->store($userId, null, ['enabled' => true] + $parsed);
        if (is_string($saved)) {
            return $saved;
        }
        self::remember($userId, $saved['id'], 'template', $id, (string) $file['name'], null, null);

        return $saved;
    }

    /**
     * The placeholders still open in one routine of the person, with their kind. Null when the
     * person may not change the routine.
     *
     * @return list<array{key: string, kind: string}>|null
     */
    public function open(string $userId, string $routineId): ?array
    {
        $r = DB::table('routines')->where('id', $routineId)->whereNull('deleted_at')->first();
        if (! $r || ! app(RoutineOwners::class)->may($userId, $r)) {
            return null;
        }

        return array_map(fn ($key) => ['key' => $key, 'kind' => (string) Placeholders::kindOf($key)],
            Placeholders::keys([RoutineFlow::load((string) $r->steps), (string) ($r->phrase ?? '')]));
    }

    /**
     * The person fills the open placeholders of one of their routines, for example one brought in
     * from a feature package. The routine is saved again with the same checks as any save.
     * Returns null when it is saved, or a sentence.
     *
     * @param  array<string, mixed>  $values
     */
    public function fillRoutine(string $userId, string $routineId, array $values): ?string
    {
        $r = DB::table('routines')->where('id', $routineId)->whereNull('deleted_at')->first();
        if (! $r || ! app(RoutineOwners::class)->may($userId, $r)) {
            return __('That routine is gone.');
        }
        $steps = RoutineFlow::load((string) $r->steps);
        $keys = Placeholders::keys([$steps, (string) ($r->phrase ?? '')]);
        // Only the placeholders the person filled are changed. The others stay open.
        $given = array_intersect_key($values, array_flip($keys));
        $fills = self::checkFills(array_keys($given), $given);
        if (is_string($fills)) {
            return $fills;
        }
        $saved = app(Routines::class)->store($userId, (string) $r->id, [
            'name' => (string) $r->name, 'phrase' => Placeholders::fill((string) ($r->phrase ?? ''), $fills) ?: null,
            'steps' => Placeholders::fill($steps, $fills), 'run_at' => $r->run_at,
            'days' => $r->days ? array_map('intval', explode(',', (string) $r->days)) : [],
            'enabled' => (bool) $r->enabled, 'repeat_minutes' => isset($r->repeat_minutes) ? $r->repeat_minutes : null,
        ]);

        return is_string($saved) ? $saved : null;
    }

    /** Whether this node keeps where its routines came from (migration 2027_01_03_110000). */
    public static function ready(): bool
    {
        return Schema::hasTable('routine_sources');
    }

    /**
     * Notes where one routine came from. Nothing is noted on a node before its database update.
     *
     * @param  array<string, mixed>|null  $report
     */
    public static function remember(string $userId, string $routineId, string $source, string $ref, string $name, ?string $group, ?array $report): void
    {
        if (! self::ready()) {
            return;
        }
        DB::table('routine_sources')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $userId, 'routine_id' => $routineId, 'source' => $source,
            'ref' => mb_substr($ref, 0, 80), 'name' => mb_substr($name, 0, 120), 'flow_group' => $group,
            'report' => $report === null ? null : json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
