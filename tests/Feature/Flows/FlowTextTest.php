<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\FlowActs;
use App\Services\Flows\FlowCitations;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowText;
use App\Services\Flows\Practice\Scenarios;
use App\Services\Flows\Tour\FlowTour;
use Illuminate\Support\Facades\Lang;
use Tests\Support\ServerText;
use Tests\TestCase;

/**
 * Lane Q1: the words of the guided flows on the server (App\Services\Flows\FlowText).
 *   - every line of the shared table (tests/js/fixtures_flow_text.json) gives the same rules as the
 *     page twin (resources/js/flows/flowText.js, tests/js/flowText.test.mjs);
 *   - the minutes of every listed flow follow the rule of its steps;
 *   - the faults of every flow and every English flow catalogue stay under the ceilings;
 *   - the words of the practice worlds, the fixed values of the acts and the founding names have an
 *     English entry and are played and shown in the language of the reader.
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

    public function test_every_sample_word_and_founding_name_has_an_english_entry_and_follows_the_text_rules(): void
    {
        $catalogue = json_decode((string) file_get_contents(base_path('lang/en.json')), true);
        $texts = ServerText::guideTexts(base_path());
        $this->assertGreaterThan(190, count($texts));
        foreach (['Sample judge A', 'Sample town court', 'Sample motion: the workshop shares its tools.', 'Sample cause: a voter asked the board to check the count.', 'Legislatures: Basic Duties'] as $t) {
            $this->assertContains($t, $texts);
        }
        $this->assertSame([], array_values(array_filter($texts, fn ($t) => trim((string) ($catalogue[$t] ?? '')) === '')), 'Run: node scripts/i18n/extract_flows.mjs --guides --write');
        foreach ($texts as $t) {
            // The names of the founding text are the words of the document.
            $this->assertTrue(in_array($t, app(FlowCitations::class)->articles(), true) || FlowText::lineFaults($t) === [], $t);
        }
    }

    public function test_the_sample_world_and_the_founding_names_are_in_the_language_of_the_reader(): void
    {
        $dir = sys_get_temp_dir().'/cga_guides_'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir.'/es.json', json_encode([
            'Sample box' => 'Caja de ejemplo', 'Another box' => 'Otra caja', 'Sample neighbour' => 'Vecina de ejemplo', 'Sample motion for more time' => 'Mocion de ejemplo',
            'Sample cause: a voter asked the board to check the count.' => 'Causa de ejemplo.', 'Legislatures: Basic Duties' => 'Legislaturas: Deberes',
        ]));
        try {
            // The Spanish catalogue of the box holds these keys as well, so only the texts of the test are loaded.
            Lang::setLoaded(['*' => ['*' => ['es' => json_decode((string) file_get_contents($dir.'/es.json'), true)]]]);
            app()->setLocale('es');
            $scenarios = new Scenarios(resource_path('flows/scenarios'));
            // The world, the moves of the others and the sample answers.
            $leave = $scenarios->play('sample-leave-mesh');
            $this->assertSame('Caja de ejemplo', $leave['world'][0]['with']['name']);
            $this->assertSame('Caja de ejemplo', $leave['prove'][0]['answers']['box']['box'], 'The answer names the box the world made.');
            $this->assertSame('ends-the-sample-link', $leave['prove'][0]['name'], 'The name of a walk is an id.');
            $case = $scenarios->play('sample-court-case');
            $this->assertSame('Mocion de ejemplo', $case['moves'][0]['act']['fixed']['title']);
            $this->assertSame('liable', $case['moves'][2]['act']['fixed']['outcome'], 'A code stays.');
            $deal = $scenarios->play('sample-agreement');
            $this->assertSame(['Vecina de ejemplo', 'Vecina de ejemplo'], [$deal['cast'][0]['name'], $deal['prove'][0]['answers']['find']['name']]);
            $this->assertSame('samp le22', $scenarios->play('sample-screen')['prove'][1]['answers']['code-practice']['code'], 'A code to type stays.');
            // The checker reads the file as it is written.
            $this->assertSame('Sample box', $scenarios->get('sample-leave-mesh')['world'][0]['with']['name']);
            // The script of the tour.
            $flows = new FlowRegistry(resource_path('flows'));
            $script = (new FlowTour($flows, $scenarios))->script($flows->get('leave-mesh'), 'a-name-with-no-link');
            $this->assertSame('Otra caja', $script['answers']->box['box']);
            // A fixed value of an act.
            $act = collect($flows->get('certify-election')['steps'])->first(fn ($s) => isset($s['act']['fixed']['cause']))['act'];
            $this->assertSame('Causa de ejemplo.', app(FlowActs::class)->payload($act, [], ['subject' => ['id' => 'x']])['cause']);
            // A founding name.
            config(['flows.founding_citations' => true]);
            $this->assertSame('Legislaturas: Deberes', app(FlowCitations::class)->resolve('founding:II.2')[0]['name']);
        } finally {
            app()->setLocale('en');
            unlink($dir.'/es.json');
            rmdir($dir);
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
