<?php

namespace App\Services\Flows\Spoken\Screens;

use App\Services\Flows\Spoken\SpokenAnswers;
use App\Services\Flows\Spoken\SpokenScreen;
use App\Services\Flows\Spoken\SpokenStep;
use App\Services\Flows\Spoken\SpokenWords;

/**
 * Lane GF6-B: the spoken form of the pick screen of the flow `executive-order`.
 *
 *   exo-basis  (screens/ExoPick.vue) the instruments an order may rest on (exo.bases). One
 *              instrument is the choice, as on the screen; of several the person names one by its
 *              words or its number. None: the step says so and keeps { type: none }, as the screen
 *              does; the engine then refuses the order with the reason. The run keeps
 *              { id, type, name }.
 *
 * It reads the same service as the screen, says the same catalogue words and keeps the same answer.
 */
final class ExoSpoken implements SpokenScreen
{
    public function __construct(private readonly SpokenWords $words) {}

    public function ask(SpokenStep $step): array
    {
        $got = $step->read();
        if ($got === null) {
            return ['say' => [$step->t('spoken_read_failed')], 'wants' => 'next'];
        }
        $say = array_values(array_filter(array_map(fn ($l) => is_array($l) ? $this->words->line($step->def, $l) : '', (array) ($got['lines'] ?? []))));
        $items = $this->items($step, $got);
        if ($items === []) {
            return ['say' => $say, 'wants' => 'next', 'answer' => ['type' => 'none']];
        }
        if (count($items) === 1) {
            // One instrument: it is the choice, as on the screen.
            $it = $items[0];
            $say[] = rtrim($it['label'], '.').'.';

            return ['say' => $say, 'wants' => 'next', 'answer' => ['id' => $it['id'], 'type' => $it['type'], 'name' => $it['name']]];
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
        if (count($items) < 2) {
            return ['say' => [$step->t('spoken_help_next')]];
        }
        $labels = array_column($items, 'label');
        [$kind, $hit] = SpokenAnswers::option($said, $labels);
        if ($kind !== 'one') {
            $say = [$step->t($kind === 'many' ? 'spoken_again_two' : 'spoken_again_option')];
            foreach ($kind === 'many' ? $hit : array_keys($items) as $i) {
                $say[] = $step->t('spoken_option', ['n' => $i + 1, 'label' => rtrim($labels[$i], '.')]);
            }

            return ['say' => $say, 'wants' => 'option'];
        }
        $it = $items[$hit[0]];

        return ['say' => [$step->t('spoken_chose', ['label' => rtrim($it['label'], '.')])], 'next' => true,
            'answer' => ['id' => $it['id'], 'type' => $it['type'], 'name' => $it['name']]];
    }

    /** @return list<array{id: string, type: string, name: string, label: string}> */
    private function items(SpokenStep $step, array $got): array
    {
        $out = [];
        foreach ((array) ($got['items'] ?? []) as $it) {
            if (! is_array($it) || ! is_string($it['id'] ?? null)) {
                continue;
            }
            $label = is_array($it['line'] ?? null) ? $this->words->line($step->def, $it['line']) : (string) ($it['name'] ?? '');
            $out[] = ['id' => $it['id'], 'type' => (string) ($it['type'] ?? ''), 'name' => (string) ($it['name'] ?? ''), 'label' => $label];
        }

        return $out;
    }
}
