<?php

namespace Tests\Feature\Flows\Concerns;

use App\Models\User;
use App\Services\Flows\FlowPath;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowRuns;
use App\Services\Flows\Practice\Scenarios;
use App\Services\Flows\Spoken\SpokenCarry;
use App\Services\Flows\Spoken\SpokenFlows;
use App\Services\Flows\Spoken\SpokenWords;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Lane F29-W1: a practice flow walked BY VOICE with the answers of its proof walks (the `prove`
 * list of its scenario, the same data `flows:prove-practice` walks). Each answer is said as words,
 * as a person says it: the label of an option, the text of a field, the number of an item of a
 * list a step reads out, the names of a ranking by their numbers, "yes" to an act, "next" on a
 * step that only shows.
 *
 * A walk ends in one of two ways, and both are lawful:
 *   finished  the run is finished by voice
 *   screen    a step needs a screen: the runner says so and opens the flow on the person's paired
 *             screen (the step's spoken mark is "screen", or this run of a contract needs one)
 * Anything else (a loop, a raw key, an unfilled name, a step asked again and again, an act that
 * answers what the walk does not expect, a held ballot choice said in a turn not marked private)
 * fails the test.
 */
trait SpokenWalk
{
    /** Spoken numbers, for the items of a list ("two then one"). */
    private static array $NUMBER_WORDS = [1 => 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten', 'eleven', 'twelve'];

    /**
     * Walks every proof walk of each flow by voice as $person.
     *
     * @param  list<string>  $ids
     * @return array<string, list<array{walk: string, end: string, at: ?string, turns: int}>> by flow id
     */
    protected function walkFlowsByVoice(User $person, array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $def = app(FlowRegistry::class)->get($id);
            $this->assertNotNull($def, $id);
            $scenario = app(Scenarios::class)->get((string) $def['practice']);
            $walks = array_values(array_filter((array) ($scenario['prove'] ?? []), 'is_array'));
            $this->assertNotSame([], $walks, $id.': the scenario lists no proof walk');
            foreach ($walks as $i => $walk) {
                $out[$id][] = $this->walkByVoice($person, $def, $walk, (string) ($walk['name'] ?? 'walk '.($i + 1)));
            }
        }

        return $out;
    }

    /** @return array{walk: string, end: string, at: ?string, turns: int} */
    protected function walkByVoice(User $person, array $def, array $walk, string $name): array
    {
        $id = (string) $def['id'];
        $tag = $id.' / '.$name;
        DB::table('flow_runs')->where('flow_id', $id)->where('user_id', $person->getKey())->delete();
        Cache::forget('jarvis:act:'.$person->getKey());
        $this->assertNotEmpty($def['spoken_names'] ?? [], $id.': a flow names itself for voice (spoken_names)');
        $carry = null;
        $sealedLines = [];
        $say = function (string $words) use ($person, &$carry, $tag, &$sealedLines): array {
            $out = app(SpokenFlows::class)->turn($person, $words, $carry);
            $carry = $out['carry'];
            // Lane Q2, THE STANDING CHECK OF A SEALED VALUE: the lines that read a held ballot choice
            // back (held_say) are said only in a turn marked private, which the loop writes down and
            // shows nowhere (SpokenFlows, SEALED VALUES). Any other turn that says one fails.
            $state = SpokenCarry::open((string) $person->getKey(), is_string($carry) ? $carry : null);
            if (is_array($state) && ((array) ($state['held'] ?? [])) !== []) {
                foreach ((array) ($state['held_say'] ?? []) as $line) {
                    if (trim((string) $line) !== '') {
                        $sealedLines[trim((string) $line)] = true;
                    }
                }
            }
            if (empty($out['private'])) {
                foreach (array_keys($sealedLines) as $line) {
                    $this->assertStringNotContainsString($line, (string) $out['speech'], $tag.': a sealed choice said in a turn that is not private: '.$out['speech']);
                }
            }
            $this->assertSame('flow', $out['mode'], $tag.': "'.$words.'" went to the assistant');
            $this->assertNotSame('', $out['speech'], $tag.': "'.$words.'" said nothing');
            $this->assertDoesNotMatchRegularExpression('/\{[a-z_]+\}/', $out['speech'], $tag.': an unfilled name: '.$out['speech']);
            $this->assertDoesNotMatchRegularExpression('/\b(spoken|rb|bc|leg|add_task|practice|check|act|count|cm|sp|pt|res|cand|adv|court|rt|ce|ps|hi|home|meter|read)_[a-z_]+/', $out['speech'], $tag.': a raw key: '.$out['speech']);

            return $out;
        };
        // Started by the first of its spoken names, as a person says it.
        $out = $say('Practice '.$def['spoken_names'][0]);
        $this->assertSame($id, $out['flow'], $tag.': the spoken name opens the flow');
        $queues = [];
        $seen = [];
        for ($turns = 1; $turns <= 150; $turns++) {
            if (! empty($out['finished'])) {
                $this->assertFalse($out['active'], $tag);

                return ['walk' => $name, 'end' => 'finished', 'at' => null, 'turns' => $turns];
            }
            $at = (string) $out['step'];
            $step = FlowPath::step($def, $at);
            $this->assertNotNull($step, $tag.': the runner is on a step of the flow');
            if (! empty($out['needs_screen'])) {
                // A hand-over to the paired screen: the words say so, and the screen is sent to the run.
                $words = app(SpokenWords::class);
                $this->assertTrue(str_contains($out['speech'], $words->t($def, 'spoken_needs_screen')) || str_contains($out['speech'], $words->t($def, 'spoken_opened')),
                    $tag.' '.$at.': the words name the screen: '.$out['speech']);
                $sent = (array) Cache::get('jarvis:act:'.$person->getKey());
                $this->assertSame(['nav', '/flows/'.$id.'?mode=practice'], [$sent['act'] ?? null, $sent['arg'] ?? null], $tag.' '.$at.': the paired screen opens the run');
                $this->assertSame('own', $step['kind'] ?? null, $tag.' '.$at.': in practice only an own step needs a screen');

                return ['walk' => $name, 'end' => 'screen', 'at' => $at, 'turns' => $turns];
            }
            $key = $at.'|'.($out['wants'] ?? '');
            $seen[$key] = ($seen[$key] ?? 0) + 1;
            $this->assertLessThanOrEqual(12, $seen[$key], $tag.' '.$at.': the step is asked again and again: '.$out['speech']);
            $words = $this->wordsFor($def, $step, $walk, (string) ($out['wants'] ?? 'next'), $queues);
            $out = $say($words);
            if (($step['kind'] ?? null) === 'act' && $words === 'yes') {
                $row = DB::table('flow_runs')->where('flow_id', $id)->where('user_id', $person->getKey())->first();
                $status = FlowRuns::currentActs($row)[$at]['status'] ?? 'none';
                $this->assertSame((string) ($walk['expect'][$at] ?? 'accepted'), $status, $tag.' '.$at.': the act by voice answered: '.$out['speech']);
            }
        }
        $this->fail($tag.': the walk did not end');
    }

    /** The words a person says on this step for this walk. */
    private function wordsFor(array $def, array $step, array $walk, string $wants, array &$queues): string
    {
        $at = (string) $step['id'];
        $t = fn (?string $key) => app(SpokenWords::class)->t($def, $key);
        $answer = $walk['answers'][$at] ?? null;
        switch ($step['kind'] ?? 'own') {
            case 'info':
                return 'next';
            case 'act':
                return $wants === 'yes' ? 'yes' : 'next';
            case 'choice':
                if (! is_array($answer)) {
                    return 'skip';
                }
                $values = isset($answer['values']) ? (array) $answer['values'] : [$answer['value'] ?? null];
                $labels = [];
                foreach ($values as $v) {
                    foreach ((array) $step['options'] as $o) {
                        if (($o['value'] ?? null) === $v) {
                            $labels[] = rtrim($t($o['label'] ?? null), '.');
                        }
                    }
                }
                $this->assertCount(count($values), $labels, $def['id'].' '.$at.': every walk value is an option');

                return implode(' and ', $labels);
            case 'input':
                if (! isset($queues[$at])) {
                    $queues[$at] = [];
                    foreach ((array) $step['fields'] as $f) {
                        $v = is_array($answer) ? ($answer[$f['name']] ?? null) : null;
                        $queues[$at][] = $v === null || $v === '' ? 'skip' : (string) $v;
                    }
                }

                return array_shift($queues[$at]) ?? 'next';
            case 'check':
                if (! isset($queues[$at])) {
                    $queues[$at] = [];
                    foreach ((array) $step['questions'] as $q) {
                        foreach ((array) $q['options'] as $o) {
                            if (($o['value'] ?? null) === ($q['answer'] ?? null)) {
                                $queues[$at][] = rtrim($t($o['label'] ?? null), '.');
                            }
                        }
                    }
                }

                return array_shift($queues[$at]) ?? 'next';
        }
        // An own step with a spoken contract: by what it asks for.
        return match ($wants) {
            'yes' => 'yes',
            'option' => self::$NUMBER_WORDS[($this->itemsOf($walk, $at)[0] ?? 0) + 1],
            'names' => implode(' then ', array_map(fn ($i) => self::$NUMBER_WORDS[$i + 1], $this->itemsOf($walk, $at))),
            default => 'next',
        };
    }

    /**
     * The items of a list a step read that the walk picks, by their place: the walk names them as
     * "read.<step>.<list>.<n>.<field>" in its answer of the step or in a sealed value.
     *
     * @return list<int>
     */
    private function itemsOf(array $walk, string $at): array
    {
        $refs = [];
        $mine = (array) ($walk['answers'][$at] ?? []);
        $sealed = (array) ($walk['sealed'] ?? []);
        array_walk_recursive($mine, function ($v) use (&$refs) {
            $refs[] = $v;
        });
        array_walk_recursive($sealed, function ($v) use (&$refs) {
            $refs[] = $v;
        });
        $out = [];
        foreach ($refs as $r) {
            if (is_string($r) && preg_match('/^read\.'.preg_quote($at, '/').'\.[a-z_]+\.(\d+)\.(id|election_id|race_id)$/', $r, $m) && ! in_array((int) $m[1], $out, true)) {
                $out[] = (int) $m[1];
            }
        }

        return $out;
    }

    /** One line per walk, for the log of the run. */
    protected function voiceTable(array $walked): string
    {
        $lines = [];
        foreach ($walked as $id => $walks) {
            foreach ($walks as $w) {
                $lines[] = sprintf('%-22s %-18s %s (%d turns)', $id, $w['walk'], $w['end'] === 'finished' ? 'finishes by voice' : 'stops at '.$w['at'], $w['turns']);
            }
        }

        return implode("\n", $lines);
    }
}
