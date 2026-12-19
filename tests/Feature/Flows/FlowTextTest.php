<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\FlowText;
use Tests\TestCase;

/**
 * Lane Q1: the words of the guided flows on the server (App\Services\Flows\FlowText).
 *   - every line of the shared table (tests/js/fixtures_flow_text.json) gives the same rules as the
 *     page twin (resources/js/flows/flowText.js, tests/js/flowText.test.mjs);
 *   - the minutes of every listed flow follow the rule of its steps;
 *   - the faults of every flow and every English flow catalogue stay under the ceilings.
 * The catalogue c_flow_roles belongs to a sibling lane. Needs no database.
 */
class FlowTextTest extends TestCase
{
    private function table(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/js/fixtures_flow_text.json')), true);
    }

    private static function rulesOf(array $faults): array
    {
        $r = array_values(array_unique(array_column($faults, 'rule')));
        sort($r);

        return $r;
    }

    public function test_every_line_of_the_shared_table_breaks_the_rules_it_names(): void
    {
        foreach ($this->table()['lines'] as $l) {
            $want = $l['want'];
            sort($want);
            $this->assertSame($want, self::rulesOf(FlowText::lineFaults($l['text'], ! empty($l['spoken']), ! empty($l['say']))), $l['text']);
        }
        foreach ($this->table()['repeat'] as $r) {
            $def = ['listed' => false, 'steps' => [['id' => 'a', 'kind' => 'info', 'say' => 's', 'lede' => 'l']]];
            $this->assertCount($r['want'], array_filter(FlowText::textFaults($def, ['s' => $r['say'], 'l' => $r['lede']]), fn ($f) => $f['rule'] === 'repeat'), $r['say']);
        }
    }

    public function test_the_minutes_rule(): void
    {
        foreach ($this->table()['minutes'] as $m) {
            $steps = [];
            foreach ($m['kinds'] as $i => $k) {
                [$kind, $n] = array_pad(explode(':', $k), 2, 0);
                $steps[] = $kind === 'check' ? ['id' => 's'.$i, 'kind' => $kind, 'questions' => array_fill(0, (int) $n, [])] : ['id' => 's'.$i, 'kind' => $kind];
            }
            $this->assertSame($m['want'], FlowText::minutesFor(['steps' => $steps]), implode(',', $m['kinds']));
        }
    }

    public function test_every_flow_stays_under_the_ceilings(): void
    {
        $en = resource_path('js/i18n/locales/en');
        $read = fn (string $c) => json_decode((string) file_get_contents($en.'/'.$c.'.json'), true) ?: [];
        $base = $read('c_flow');
        $faults = [];
        $named = [];
        foreach (glob(resource_path('flows').'/*.json') as $file) {
            $def = json_decode((string) file_get_contents($file), true);
            if (($def['catalogue'] ?? '') === 'c_flow_roles') {
                continue;
            }
            foreach (FlowText::keysOf($def) as $k) {
                $named[$k['key']] = true;
            }
            if (($def['listed'] ?? true) !== false) {
                $this->assertSame(FlowText::minutesFor($def), $def['minutes'], $def['id'].': minutes follow the steps');
            }
            foreach (FlowText::textFaults($def, array_merge($base, $read($def['catalogue']))) as $f) {
                $faults[] = $f + ['at' => $def['id']];
            }
        }
        foreach (glob($en.'/c_flow*.json') as $file) {
            $c = basename($file, '.json');
            if ($c === 'c_flow_roles') {
                continue;
            }
            foreach (FlowText::catalogueFaults($read($c), $named) as $f) {
                $faults[] = $f + ['at' => $c];
            }
        }
        $ceilings = FlowText::rules()['ceilings'];
        foreach (array_count_values(array_column($faults, 'rule')) as $rule => $n) {
            $list = implode("\n", array_map(fn ($f) => $f['at'].' '.$f['key'].': '.$f['why'], array_filter($faults, fn ($f) => $f['rule'] === $rule)));
            $this->assertLessThanOrEqual($ceilings[$rule] ?? 0, $n, $rule."\n".$list);
        }
    }
}
