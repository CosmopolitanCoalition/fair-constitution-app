<?php

namespace App\Services\Flows\Spoken\Screens;

use App\Services\Flows\Spoken\SpokenAnswers;
use App\Services\Flows\Spoken\SpokenScreen;
use App\Services\Flows\Spoken\SpokenStep;

/**
 * Lane F29-W1: the spoken forms of the choice screens of the citizen path. Each one reads the same
 * service as its screen, says the same catalogue words and keeps the same answer.
 *
 *   resident-place    (screens/CitPlace.vue, become-resident) the places a person may name as home.
 *                     In practice the read lists the sample town: the person names it by name or
 *                     number. In a real run the screen searches the places of the box by name over
 *                     the real map: that needs a screen, so the runner opens the flow there.
 *                     The run keeps { jurisdiction_id, name }.
 *   candidacy-office  (screens/CitOffice.vue, stand-for-office) the elections that take a candidacy
 *                     from the person now. One election is the choice; of several the person names
 *                     one. None: the step says why. The run keeps { why, election_id?, place? }.
 */
final class CitizenSpoken implements SpokenScreen
{
    private const KINDS = ['general' => 'cand_kind_general', 'special' => 'cand_kind_special', 'executive' => 'cand_kind_executive',
        'judicial' => 'cand_kind_judicial', 'restoration' => 'cand_kind_restoration'];

    private const WHY = ['not_resident' => 'cand_office_not_resident', 'declared' => 'cand_office_declared', 'none' => 'cand_office_none'];

    public function ask(SpokenStep $step): array
    {
        return self::place($step) ? $this->askPlace($step) : $this->askOffice($step);
    }

    public function hear(SpokenStep $step, string $said): array
    {
        $items = self::place($step) ? $this->places($step) : $this->offices($step);
        if ($items === [] && self::place($step)) {
            return ['say' => [], 'screen' => true];
        }
        if ($items === null || $items === []) {
            return ['say' => [$step->t('spoken_help_next')]];
        }
        if (! self::place($step) && count($items) === 1) {
            // One election: the screen took it as the choice already.
            return ['say' => [$step->t('spoken_help_next')]];
        }
        $labels = array_column($items, 'label');
        [$kind, $hit] = SpokenAnswers::option($said, $labels);
        if ($kind !== 'one') {
            $say = [$step->t($kind === 'many' ? 'spoken_again_two' : 'spoken_again_option')];
            foreach ($kind === 'many' ? $hit : array_keys($items) as $i) {
                $say[] = $step->t('spoken_option', ['n' => $i + 1, 'label' => $labels[$i]]);
            }

            return ['say' => $say, 'wants' => 'option'];
        }
        $it = $items[$hit[0]];

        return self::place($step)
            ? ['say' => [rtrim($step->t('res_place_chosen', ['place' => $it['name']]), '.').'.'], 'next' => true,
                'answer' => ['jurisdiction_id' => $it['id'], 'name' => $it['name']]]
            : ['say' => [$step->t('spoken_chose', ['label' => $it['label']])], 'next' => true,
                'answer' => ['why' => 'open', 'election_id' => $it['id'], 'place' => $it['name']]];
    }

    private static function place(SpokenStep $step): bool
    {
        return ($step->step['spoken'] ?? null) === 'resident-place';
    }

    private function askPlace(SpokenStep $step): array
    {
        $got = $step->read();
        if ($got === null) {
            return ['say' => [$step->t('spoken_read_failed')], 'wants' => 'next'];
        }
        $places = $this->places($step) ?? [];
        if ($places === []) {
            // The search over the places of the box: by name, on a screen.
            return ['say' => [], 'wants' => 'next', 'screen' => true];
        }
        $say = $step->practice() ? [$step->t('res_place_practice')] : [];
        foreach ($places as $i => $p) {
            $say[] = $step->t('spoken_option', ['n' => $i + 1, 'label' => $p['label']]);
        }
        $say[] = $step->t('spoken_options');
        $mine = $step->mine();
        if (is_string($mine['name'] ?? null) && $mine['name'] !== '') {
            $say[] = rtrim($step->t('res_place_chosen', ['place' => $mine['name']]), '.').'.';
        }

        return ['say' => $say, 'wants' => 'option'];
    }

    private function askOffice(SpokenStep $step): array
    {
        $got = $step->read();
        if ($got === null) {
            return ['say' => [$step->t('spoken_read_failed')], 'wants' => 'next'];
        }
        if (empty($got['open'])) {
            $why = (string) ($got['why'] ?? 'none');

            return ['say' => [$step->t(self::WHY[$why] ?? self::WHY['none'])], 'wants' => 'next', 'answer' => ['why' => $why]];
        }
        $offices = $this->offices($step) ?? [];
        $say = $step->practice() ? [$step->t('cand_office_practice')] : [];
        if (count($offices) === 1) {
            // One election: it is the choice, as on the screen.
            $o = $offices[0];
            $say[] = rtrim($o['label'], '.').'.';

            return ['say' => $say, 'wants' => 'next', 'answer' => ['why' => 'open', 'election_id' => $o['id'], 'place' => $o['name']]];
        }
        foreach ($offices as $i => $o) {
            $say[] = $step->t('spoken_option', ['n' => $i + 1, 'label' => $o['label']]);
        }
        $say[] = $step->t('spoken_options');

        return ['say' => $say, 'wants' => 'option'];
    }

    /**
     * The places the read lists, as the screen labels them.
     *
     * @return list<array{id: string, name: string, label: string}>|null
     */
    private function places(SpokenStep $step): ?array
    {
        $got = $step->read();
        if ($got === null) {
            return null;
        }

        return array_values(array_map(fn ($p) => ['id' => (string) ($p['id'] ?? ''), 'name' => (string) ($p['name'] ?? ''),
            'label' => ! empty($p['parent']) ? $step->t('res_place_in', ['place' => (string) $p['name'], 'parent' => (string) $p['parent']]) : (string) ($p['name'] ?? '')],
            array_filter((array) ($got['places'] ?? []), 'is_array')));
    }

    /**
     * The elections the read lists, as the screen labels them.
     *
     * @return list<array{id: string, name: string, label: string}>|null
     */
    private function offices(SpokenStep $step): ?array
    {
        $got = $step->read();
        if ($got === null) {
            return null;
        }
        if (empty($got['open'])) {
            return [];
        }

        return array_values(array_map(fn ($o) => ['id' => (string) ($o['election_id'] ?? ''), 'name' => (string) ($o['place'] ?? ''),
            'label' => $step->t('cand_office_item', ['place' => (string) ($o['place'] ?? ''), 'kind' => $step->t(self::KINDS[$o['kind'] ?? ''] ?? 'cand_kind_other')])],
            array_filter((array) ($got['offices'] ?? []), 'is_array')));
    }
}
