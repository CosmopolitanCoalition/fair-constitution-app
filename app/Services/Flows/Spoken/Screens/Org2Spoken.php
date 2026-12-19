<?php

namespace App\Services\Flows\Spoken\Screens;

use App\Services\Flows\Spoken\SpokenAnswers;
use App\Services\Flows\Spoken\SpokenScreen;
use App\Services\Flows\Spoken\SpokenStep;
use App\Services\Flows\Spoken\SpokenWords;

/**
 * Lane GF12: the spoken form of the pick screen of the flows inside an organization
 * (screens/Org2Pick.vue): an organization to join, a board race, an employer, a party to an
 * agreement, a change to decide, a candidacy or a request to endorse. It reads the same service as
 * the screen, says the same catalogue words and keeps the same answer: { id, name } and the values
 * the item carries under `keep`. One item is the choice; of several the person names one.
 */
final class Org2Spoken implements SpokenScreen
{
    public function __construct(private readonly SpokenWords $words) {}

    public function ask(SpokenStep $step): array
    {
        $got = $step->read();
        if ($got === null) {
            return ['say' => [$step->t('spoken_read_failed')], 'wants' => 'next'];
        }
        $say = $this->lines($step, (array) ($got['lines'] ?? []));
        $items = $this->items($step, $got);
        if ($items === []) {
            return ['say' => $say, 'wants' => 'next'];
        }
        if (count($items) === 1) {
            $it = $items[0];
            $say[] = rtrim($it['label'], '.').'.';
            $say = array_merge($say, $it['more']);

            return ['say' => $say, 'wants' => 'next', 'answer' => $it['answer']];
        }
        foreach ($items as $i => $it) {
            $say[] = $step->t('spoken_option', ['n' => $i + 1, 'label' => rtrim($it['label'], '.')]);
        }
        $say[] = $step->t('spoken_options');

        return ['say' => $say, 'wants' => 'option'];
    }

    public function hear(SpokenStep $step, string $said): array
    {
        $got = $step->read();
        $items = $got === null ? [] : $this->items($step, $got);
        if ($items === []) {
            return ['say' => [$step->t('spoken_help_next')]];
        }
        $labels = array_column($items, 'label');
        [$found, $hit] = SpokenAnswers::option($said, $labels, array_column($items, 'id'));
        if ($found !== 'one') {
            $say = [$step->t($found === 'many' ? 'spoken_again_two' : 'spoken_again_option')];
            foreach ($found === 'many' ? $hit : array_keys($items) as $i) {
                $say[] = $step->t('spoken_option', ['n' => $i + 1, 'label' => rtrim($labels[$i], '.')]);
            }

            return ['say' => $say, 'wants' => 'option'];
        }
        $it = $items[$hit[0]];

        return ['say' => array_merge([$step->t('spoken_chose', ['label' => rtrim($it['label'], '.')])], $it['more']), 'next' => true,
            'answer' => $it['answer']];
    }

    /** @return list<string> */
    private function lines(SpokenStep $step, array $lines): array
    {
        return array_values(array_filter(array_map(fn ($l) => is_array($l) ? $this->words->line($step->def, $l) : '', $lines)));
    }

    /** @return list<array{id: string, label: string, more: list<string>, answer: array}> */
    private function items(SpokenStep $step, array $got): array
    {
        $out = [];
        foreach ((array) ($got['items'] ?? []) as $it) {
            if (! is_array($it) || ! is_string($it['id'] ?? null)) {
                continue;
            }
            $label = is_array($it['line'] ?? null) ? $this->words->line($step->def, $it['line']) : (string) ($it['name'] ?? '');
            $out[] = ['id' => $it['id'], 'label' => $label, 'more' => $this->lines($step, (array) ($it['lines'] ?? [])),
                'answer' => ['id' => $it['id'], 'name' => (string) ($it['name'] ?? '')] + (array) ($it['keep'] ?? [])];
        }

        return $out;
    }
}
