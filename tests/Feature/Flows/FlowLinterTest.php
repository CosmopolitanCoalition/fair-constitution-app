<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\Condition;
use App\Services\Flows\FlowPath;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowValidator;
use Tests\TestCase;

/**
 * Lane GF1 - the flow linter and the condition language on the server.
 *
 *   - every flow file in resources/flows is sound: ids unique, every screen exists, every key is in
 *     the English catalogue, every condition reads an earlier answer or a declared fact, every act
 *     names an engine form with a handler or an allow-listed service, no step is unreachable;
 *   - a broken definition is refused with the reason (a form with no handler: F-LEG-020);
 *   - Condition.php gives every answer of the table the JS twin reads (tests/js/fixtures_flow_conditions.json);
 *   - FlowPath walks the first start's data file the way the page does.
 * Needs no database.
 */
class FlowLinterTest extends TestCase
{
    private function def(string $id): array
    {
        $def = app(FlowRegistry::class)->get($id);
        $this->assertIsArray($def, $id);

        return $def;
    }

    public function test_every_flow_file_is_sound(): void
    {
        $files = glob(resource_path('flows').'/*.json');
        $this->assertNotEmpty($files);
        $ids = [];
        foreach ($files as $file) {
            $def = json_decode((string) file_get_contents($file), true);
            $this->assertIsArray($def, basename($file).' is JSON');
            $this->assertNotContains($def['id'], $ids, 'flow id used twice');
            $ids[] = $def['id'];
            $this->assertSame([], app(FlowValidator::class)->validate($def, basename($file)), basename($file));
        }
        $this->assertContains('first-start', $ids);
        $this->assertContains('add-task', $ids);
        $this->assertEqualsCanonicalizing($ids, app(FlowRegistry::class)->ids(), 'the registry loads every file');
    }

    /**
     * Work row W-0856: a role id in the audience or in an offer rule names a role RoleService
     * derives. R-99 is refused; R-31 (the last derived role) is accepted. The list is derive() itself.
     */
    public function test_a_role_that_role_service_does_not_derive_is_refused(): void
    {
        $base = $this->def('chamber-vote');
        $v = app(FlowValidator::class);
        $broken = function (callable $mutate) use ($base, $v): string {
            $d = $base;
            $mutate($d);

            return implode("\n", $v->validate($d));
        };
        $this->assertSame('', $broken(function (&$d) {}), 'the file as it is');
        $this->assertMatchesRegularExpression('/audience: R-99 is not a role RoleService derives/', $broken(function (&$d) { $d['audience'] = ['R-99']; }));
        $this->assertMatchesRegularExpression('/offer 1: R-99 is not a role RoleService derives/', $broken(function (&$d) { $d['offer'] = [['role' => 'R-99', 'reason' => $d['offer'][0]['reason']]]; }));
        $this->assertSame('', $broken(function (&$d) { $d['audience'] = ['R-31']; }), 'R-31 is derived');
        $this->assertSame(array_map(fn ($n) => sprintf('R-%02d', $n), range(1, 31)), \App\Services\RoleService::derivableRoles());
    }

    public function test_an_act_maps_a_kebab_option_value_to_the_value_the_form_takes(): void
    {
        $base = $this->def('court-hearing');
        $v = app(FlowValidator::class);
        $at = array_search('accept', array_column($base['steps'], 'id'), true);
        $broken = function (callable $mutate) use ($base, $v): string {
            $d = $base;
            $mutate($d);

            return implode("\n", $v->validate($d));
        };
        $this->assertSame('', $broken(function (&$d) {}), 'the file as it is');
        $sev = $base['steps'][array_search('severity', array_column($base['steps'], 'id'), true)];
        $this->assertSame(['minor', 'moderate', 'serious', 'constitutional-major'], array_column($sev['options'], 'value'));
        $this->assertMatchesRegularExpression('/values nothing: names a payload key/', $broken(function (&$d) use ($at) { $d['steps'][$at]['act']['values'] = ['nothing' => ['a-b' => 'a_b']]; }));
        $this->assertMatchesRegularExpression('/maps a kebab-case option value/', $broken(function (&$d) use ($at) { $d['steps'][$at]['act']['values'] = ['court_severity' => ['constitutional_major' => 'x']]; }));

        // The payload files the form's spelling; a value with no entry passes unchanged.
        $acts = app(\App\Services\Flows\FlowActs::class);
        $facts = ['subject' => ['id' => 'case-1']];
        $this->assertSame('constitutional_major', $acts->payload($base['steps'][$at]['act'], ['severity' => ['value' => 'constitutional-major']], $facts)['court_severity']);
        $this->assertSame('serious', $acts->payload($base['steps'][$at]['act'], ['severity' => ['value' => 'serious']], $facts)['court_severity']);
    }

    public function test_a_broken_definition_is_refused_with_the_reason(): void
    {
        $base = $this->def('add-task');
        $v = app(FlowValidator::class);
        $broken = function (callable $mutate) use ($base, $v): string {
            $d = $base;
            $mutate($d);

            return implode("\n", $v->validate($d));
        };
        $this->assertMatchesRegularExpression('/F-LEG-020 has no handler/', $broken(function (&$d) { $d['steps'][3]['act'] = ['form' => 'F-LEG-020']; }));
        $this->assertSame('', $broken(function (&$d) { $d['steps'][3]['act'] = ['form' => 'F-IND-010', 'label' => 'add_task_file_button']; }), 'a form with a handler is accepted');
        // Lane GF4: an act names its button words; a launch entry names a place and a label.
        $this->assertMatchesRegularExpression('/act names its button words/', $broken(function (&$d) { unset($d['steps'][3]['act']['label']); }));
        $this->assertMatchesRegularExpression('/surface is a dotted name/', $broken(function (&$d) { $d['launch'] = [['surface' => 'Me Tasks', 'label' => 'add_task_launch']]; }));
        $this->assertMatchesRegularExpression('/show is always, may-act or first/', $broken(function (&$d) { $d['launch'][0]['show'] = 'sometimes'; }));
        $this->assertMatchesRegularExpression('/learn is required/', $broken(function (&$d) { unset($d['learn']); }));
        $this->assertMatchesRegularExpression('/group nobody has no key/', $broken(function (&$d) { $d['group'] = 'nobody'; }));
        $this->assertMatchesRegularExpression('/not on the allow-list/', $broken(function (&$d) { $d['steps'][3]['act'] = ['service' => 'shell.exec']; }));
        $this->assertMatchesRegularExpression('/never hands-free/', $broken(function (&$d) { $d['steps'][3]['act'] = ['form' => 'F-IND-010']; $d['steps'][3]['handsFree'] = true; }));
        $this->assertMatchesRegularExpression('/the id is used twice/', $broken(function (&$d) { $d['steps'][1]['id'] = 'title'; }));
        $this->assertMatchesRegularExpression('/screen NoSuchScreen is not in/', $broken(function (&$d) { $d['steps'][0]['kind'] = 'own'; $d['steps'][0]['screen'] = 'NoSuchScreen'; }));
        $this->assertMatchesRegularExpression('/c_flow\.no_such_key is not in the English catalogue/', $broken(function (&$d) { $d['steps'][0]['say'] = 'no_such_key'; }));
        $this->assertMatchesRegularExpression('/reads the answer of a step that is not before it/', $broken(function (&$d) { $d['steps'][0]['when'] = ['eq' => ['answers.day.value', 'yes']]; }));
        $this->assertMatchesRegularExpression('/which is no option of step day/', $broken(function (&$d) { $d['steps'][2]['when'] = ['eq' => ['answers.day.value', 'maybe']]; }));
        $this->assertMatchesRegularExpression('/unreachable/', $broken(function (&$d) { $d['steps'][2]['when'] = false; }));
        $this->assertMatchesRegularExpression('/unreachable/', $broken(function (&$d) { $d['steps'][2]['variants'] = ['box']; }));
        $this->assertMatchesRegularExpression('/modes must list real/', $broken(function (&$d) { $d['modes'] = ['practice']; }));

        $fs = $this->def('first-start');
        $fs['steps'][] = ['id' => 'no-handler', 'kind' => 'own', 'screen' => 'Done', 'chapter' => 'done', 'say' => 'say_done', 'server' => true];
        $this->assertMatchesRegularExpression('/a server step needs a host that serves it/', implode("\n", $v->validate($fs)));

        // Lane GF7: the host of a flow, the box as a holder, the look, the card.
        $first = function (callable $mutate) use ($v): string {
            $d = $this->def('first-start');
            $mutate($d);

            return implode("\n", $v->validate($d));
        };
        $this->assertSame('', $first(function (&$d) {}));
        $this->assertMatchesRegularExpression('/host must be one of first-start/', $first(function (&$d) { $d['host'] = 'nobody'; }));
        $this->assertMatchesRegularExpression('/a flow the box may hold needs a host/', $first(function (&$d) { unset($d['host']); }));
        $this->assertMatchesRegularExpression('/a flow the box may hold needs a host/', $broken(function (&$d) { $d['holders'] = ['box', 'person']; }));
        $this->assertMatchesRegularExpression('/presentation must be one of welcome/', $first(function (&$d) { $d['presentation'] = 'party'; }));
        $this->assertMatchesRegularExpression('/listed is true or false/', $first(function (&$d) { $d['listed'] = 'no'; }));
        $this->assertMatchesRegularExpression('/a flow that is not listed has no launch cards/', $first(function (&$d) { $d['launch'] = [['surface' => 'me.tasks', 'label' => 'brand']]; }));
        $this->assertMatchesRegularExpression('/learn is required/', $first(function (&$d) { $d['listed'] = true; }));
        $this->assertMatchesRegularExpression('/runs must be one of flow_runs/', $first(function (&$d) { $d['runs'] = 'first_start_runs'; }));
    }

    public function test_the_condition_language_gives_every_answer_of_the_shared_table(): void
    {
        $t = json_decode((string) file_get_contents(base_path('tests/js/fixtures_flow_conditions.json')), true);
        foreach ($t['cases'] as $c) {
            $this->assertSame($c['want'], Condition::evaluate($c['cond'], $t['scope']), json_encode($c['cond']));
        }
        $this->expectException(\InvalidArgumentException::class);
        Condition::evaluate(['nope' => 1], $t['scope']);
    }

    public function test_the_path_of_the_first_start_data_file_matches_the_page(): void
    {
        $def = $this->def('first-start');
        $early = ['welcome', 'language', 'look', 'colours', 'size', 'hearing', 'assistant'];
        $box = ['variant' => 'box', 'mode' => 'real'];
        $this->assertSame([...$early, 'start', 'who', 'home', 'uses', 'where', 'places', 'ready', 'accounts', 'done'], FlowPath::path($def, [], $box));
        $this->assertSame([...$early, 'start', 'restore', 'done'], FlowPath::path($def, ['start' => ['choice' => 'restore']], $box));
        $this->assertSame([...$early, 'home', 'done'], FlowPath::path($def, [], ['variant' => 'person']));
        $this->assertSame('find', FlowPath::prev($def, 'who', ['start' => ['choice' => 'join']], $box));
        $this->assertSame('ready', FlowPath::resumeAt($def, 'places', ['where' => ['mode' => 'move']], $box));
        $this->assertFalse(FlowPath::canGoOn($def, 'language', [], $box));
        $this->assertTrue(FlowPath::canGoOn($def, 'language', ['language' => ['locale' => 'fr']], $box));
    }
}
