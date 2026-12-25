<?php

namespace App\Services\Routines\Pack;

use App\Services\Routines\RoutineFlow;
use App\Services\Routines\Routines;
use Illuminate\Support\Facades\DB;

/**
 * Lane routine-pack (W-0677). Brings the flows of a feature package in as routines of the person.
 *
 * The feature package (W-0536) is a file another program writes. It lists the features of a home
 * assistant and its flows. This node reads only its flows here. The file is data: it is checked
 * against a strict shape, and nothing in it is run or read as an instruction.
 *
 *   {"format": "cga-feature-package", "version": 1,
 *    "made_at": "2027-01-01", "note": "...", "features": [...],
 *    "flows": [ one flow in the package form or in the export form, see FlowMapper ]}
 *
 * Each flow becomes one routine of the person, switched off, so it never starts before the person
 * looked at it. A step that cannot be mapped becomes a marked step. A step that the save refuses
 * (for example a device with a placeholder name) becomes a marked step with the reason. Each
 * personal value becomes a placeholder. The report lists all of it, flow by flow.
 * No outside workflow service is called, and none is needed.
 */
class PackImporter
{
    public const FORMAT = 'cga-feature-package';

    public const VERSION = 1;

    /** The fields of the package file. A file with any other field is refused. */
    public const FILE_FIELDS = ['format', 'version', 'made_at', 'note', 'features', 'flows'];

    /** The largest package file, in bytes. */
    public const MAX_FILE_BYTES = 262144;

    /** The most flows one package brings in. */
    public const MAX_FLOWS = 50;

    /**
     * Reads a package file and brings in its flows for the person. Returns the report, or a
     * sentence when the file is not a feature package.
     *
     * @return array{flows: list<array<string, mixed>>, features: int, made: int}|string
     */
    public function import(string $userId, string $text): array|string
    {
        $data = self::parse($text);
        if (is_string($data)) {
            return $data;
        }
        $reports = [];
        $made = 0;
        foreach (array_slice($data['flows'], 0, self::MAX_FLOWS) as $i => $flow) {
            $report = $this->one($userId, $flow, $i);
            $made += $report['routine_id'] !== null ? 1 : 0;
            $reports[] = $report;
        }
        if (count($data['flows']) > self::MAX_FLOWS) {
            $reports[] = ['key' => 'more', 'name' => __('More flows'), 'group' => 'tools', 'routine_id' => null, 'trigger' => '', 'lines' => [], 'fills' => [],
                'left_out' => [trans_choice('{1} :count more flow was not brought in. One package brings in at most :max_flows flows. Bring the others in with a second file.|[2,*] :count more flows were not brought in. One package brings in at most :max_flows flows. Bring the others in with a second file.', (int) ((count($data['flows']) - self::MAX_FLOWS)), ['count' => (count($data['flows']) - self::MAX_FLOWS), 'max_flows' => self::MAX_FLOWS])],
                'problem' => __('Not brought in.')];
        }

        return ['flows' => $reports, 'features' => count($data['features']), 'made' => $made];
    }

    /**
     * Checks the outer shape of a package file. Returns the features and the flows, or a sentence.
     *
     * @return array{features: list<mixed>, flows: list<mixed>}|string
     */
    public static function parse(string $text): array|string
    {
        if (trim($text) === '' || strlen($text) > self::MAX_FILE_BYTES) {
            return __('The file is empty or too large.');
        }
        try {
            $d = json_decode($text, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return __('The file is not a feature package. It could not be read.');
        }
        if (! is_array($d) || array_is_list($d)) {
            return __('The file is not a feature package.');
        }
        if (($d['format'] ?? null) !== self::FORMAT || ($d['version'] ?? null) !== self::VERSION) {
            return __('The file is not a feature package of a version this box reads.');
        }
        if (array_diff(array_map('strval', array_keys($d)), self::FILE_FIELDS) !== []) {
            return __('The file has a field this box does not read.');
        }
        foreach (['features', 'flows'] as $k) {
            if (isset($d[$k]) && (! is_array($d[$k]) || ! array_is_list($d[$k]))) {
                return __('The :value of the file are not a list.', ['value' => $k]);
            }
        }
        if (empty($d['flows'])) {
            return __('The file holds no flows.');
        }

        return ['features' => $d['features'] ?? [], 'flows' => $d['flows']];
    }

    /**
     * One flow: map it, save it as a routine, note where it came from. Returns its report.
     *
     * @return array<string, mixed>
     */
    private function one(string $userId, mixed $flow, int $index): array
    {
        $mapper = new FlowMapper;
        $m = is_array($flow) && ! array_is_list($flow) ? $mapper->map($flow, $index) : __('The flow is not in the right shape.');
        if (is_string($m)) {
            return ['key' => 'flow-'.($index + 1), 'name' => __('Flow :number', ['number' => $index + 1]), 'group' => 'tools', 'routine_id' => null, 'trigger' => '',
                'lines' => [], 'fills' => [], 'left_out' => [], 'problem' => __('Not brought in.').' '.$m];
        }
        $steps = $this->checked($userId, $m);
        $report = ['key' => $m['key'], 'name' => $m['name'], 'group' => $m['group'], 'routine_id' => null, 'trigger' => $m['trigger'],
            'lines' => $m['lines'], 'fills' => $m['fills'], 'left_out' => $m['left_out'], 'problem' => null];
        if (is_string($steps)) {
            return ['problem' => __('Not brought in.').' '.$steps] + $report;
        }
        $report['lines'] = $steps['lines'];
        // Every value that was taken out is listed. Those still in the steps are open for the person to fill.
        // A value of a step that became a marked step is listed too, as not open.
        $open = Placeholders::keys($steps['steps']);
        $report['fills'] = array_map(fn ($f) => $f + ['open' => in_array($f['key'], $open, true)], $m['fills']);
        $saved = $this->save($userId, $m, $steps['steps'], $report['left_out']);
        if (is_string($saved)) {
            return ['problem' => __('Not brought in.').' '.$saved] + $report;
        }
        $report['routine_id'] = $saved['id'];
        $report['name'] = $saved['name'];
        RoutinePack::remember($userId, $saved['id'], 'package', $m['key'], $saved['name'], $m['group'], $report);

        return $report;
    }

    /**
     * The steps as the engine keeps them. A step the engine refuses becomes a marked step with the
     * engine's sentence, and the others are checked again. Returns the steps and the report lines,
     * or a sentence when the steps still cannot be kept.
     *
     * @param  array<string, mixed>  $m
     * @return array{steps: list<array<string, mixed>>, lines: list<array<string, mixed>>}|string
     */
    private function checked(string $userId, array $m): array|string
    {
        $flow = app(RoutineFlow::class);
        $steps = $m['steps'];
        $lines = $m['lines'];
        $clean = $flow->clean($userId, $steps);
        if (is_array($clean)) {
            return ['steps' => $clean, 'lines' => $lines];
        }
        $ids = array_column($steps, 'id');
        foreach ($steps as $i => $s) {
            // Each step is checked alone. Its links are set to the end, so only its own fields are judged.
            $alone = $s;
            foreach (['next', 'then', 'else'] as $way) {
                if (isset($alone[$way])) {
                    $alone[$way] = 'end';
                }
            }
            $one = $flow->clean($userId, [$alone]);
            if (is_string($one)) {
                $reason = __('It could not be checked: :one', ['one' => $one]);
                $steps[$i] = ['id' => $s['id'], 'kind' => 'say', 'label' => __('To fill in'), 'text' => mb_substr(__('This step is not filled in yet.').' '.$reason, 0, 300)]
                    + (isset($s['next']) ? ['next' => $s['next']] : []);
                $lines[$i] = ['n' => $i + 1, 'label' => __('To fill in'), 'state' => 'marked', 'reason' => $reason];
            }
        }
        // A link may name a step id that the engine gives a new form. Links to unknown ids go to the next step.
        foreach ($steps as $i => $s) {
            if (isset($s['next']) && $s['next'] !== 'end' && ! in_array($s['next'], $ids, true)) {
                unset($steps[$i]['next']);
            }
            // A test that goes on to a step that is not in the routine (for example a step cut at the
            // end of a long flow) becomes a marked step, so the rest of the flow is still brought in.
            foreach (['then', 'else'] as $way) {
                if (isset($s[$way]) && $s[$way] !== 'end' && ! in_array($s[$way], $ids, true)) {
                    $reason = __('It was a test that went on to a step that is not in the routine.');
                    $steps[$i] = ['id' => $s['id'], 'kind' => 'say', 'label' => __('To fill in'), 'text' => __('This step is not filled in yet.').' '.$reason];
                    $lines[$i] = ['n' => $i + 1, 'label' => __('To fill in'), 'state' => 'marked', 'reason' => $reason];
                    break;
                }
            }
        }
        $clean = $flow->clean($userId, array_values($steps));

        return is_string($clean) ? $clean : ['steps' => $clean, 'lines' => array_values($lines)];
    }

    /**
     * Saves the routine, switched off. A name that the person already uses gets a number. Words
     * that start another routine of the person are not kept, and the report says so.
     *
     * @param  array<string, mixed>  $m
     * @param  list<array<string, mixed>>  $steps
     * @param  list<string>  $leftOut
     * @return array{id: string, name: string}|string
     */
    private function save(string $userId, array $m, array $steps, array &$leftOut): array|string
    {
        $phrase = $m['phrase'];
        if ($phrase !== null && DB::table('routines')->where('user_id', $userId)->whereNull('deleted_at')->where('phrase', $phrase)->exists()) {
            $leftOut[] = __('Another routine of yours already starts with the words of this flow. The words were left out.');
            $phrase = null;
        }
        $base = mb_substr((string) $m['name'], 0, 74);
        $last = '';
        for ($try = 1; $try <= 9; $try++) {
            $name = $try === 1 ? $base : $base.' ('.$try.')';
            $saved = app(Routines::class)->store($userId, null, [
                'name' => $name, 'phrase' => $phrase, 'steps' => $steps, 'run_at' => $m['run_at'], 'days' => $m['days'],
                'repeat_minutes' => $m['repeat_minutes'], 'enabled' => false,
            ]);
            if (is_array($saved)) {
                return ['id' => $saved['id'], 'name' => $name];
            }
            $last = $saved;
            if ($saved !== __('You already have a routine with that name.')) {
                break;
            }
        }

        return $last;
    }
}
