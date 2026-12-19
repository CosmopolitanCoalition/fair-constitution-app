<?php

namespace App\Services\Flows\Spoken\Screens;

use App\Services\Flows\Spoken\SpokenAnswers;
use App\Services\Flows\Spoken\SpokenScreen;
use App\Services\Flows\Spoken\SpokenStep;
use App\Services\Flows\Spoken\SpokenWords;

/**
 * Lane GF9: the spoken form of the own screens of the flows vote-referendum, committee-preferences
 * and department-governors. Each reads the same service as its screen, says the same catalogue
 * words and keeps the same answer.
 *
 *   more-ballot  (screens/MoreBallot.vue) a referendum ballot is SECRET. The person says yes or
 *                no (or one or two). The run keeps { ready: true, question_id } only; the choice
 *                is held in the closed token of the voice loop (SpokenCarry) for the vote step and
 *                is shown, logged and stored nowhere.
 *   more-rank    (screens/MoreRank.vue) a committee ranking is PUBLIC. The person says the names
 *                in their order; the order is read back; a yes keeps { rankings, names }.
 *   more-pick    (screens/MorePick.vue) one item of a list (a resident to nominate). One item is
 *                the choice; of several the person names one. The run keeps { id, name }.
 */
final class MoreSpoken implements SpokenScreen
{
    public function __construct(private readonly SpokenWords $words) {}

    public function ask(SpokenStep $step): array
    {
        $got = $step->read();
        if ($got === null) {
            return ['say' => [$step->t('spoken_read_failed')], 'wants' => 'next'];
        }
        $say = $this->lines($step, $got);
        $items = $this->items($step, $got);
        $kind = (string) ($step->step['spoken'] ?? '');
        if ($kind === 'more-ballot' && empty($got['open'])) {
            return ['say' => array_merge($say, [$step->t('rf_ballot_closed')]), 'wants' => 'next'];
        }
        if ($items === []) {
            return ['say' => $say, 'wants' => 'next'];
        }
        if ($kind === 'more-pick' && count($items) === 1) {
            $it = $items[0];
            $say[] = rtrim($it['label'], '.').'.';

            return ['say' => $say, 'wants' => 'next', 'answer' => ['id' => $it['id'], 'name' => $it['name']]];
        }
        foreach ($items as $i => $it) {
            $say[] = $step->t('spoken_option', ['n' => $i + 1, 'label' => rtrim($it['label'], '.')]);
        }
        if ($kind === 'more-rank') {
            $order = $this->pending($step, $items);
            if ($order !== []) {
                return ['say' => array_merge($say, $this->readBack($step, $items, $order)), 'wants' => 'yes'];
            }
            $say[] = $step->t('spoken_rank_how');

            return ['say' => $say, 'wants' => 'names'];
        }
        $say[] = $step->t('spoken_options');
        if ($kind === 'more-ballot') {
            $say[] = $step->t('rf_secret_spoken');

            return ['say' => $say, 'wants' => 'option', 'sealed' => true];
        }

        return ['say' => $say, 'wants' => 'option'];
    }

    public function hear(SpokenStep $step, string $said): array
    {
        $got = $step->read();
        $items = $got === null ? [] : $this->items($step, $got);
        $kind = (string) ($step->step['spoken'] ?? '');
        if ($items === [] || ($kind === 'more-ballot' && empty($got['open']))) {
            return ['say' => [$step->t('spoken_help_next')]];
        }
        if ($kind === 'more-rank') {
            return $this->rank($step, $items, $said);
        }
        $labels = array_column($items, 'label');
        [$found, $hit] = SpokenAnswers::option($said, $labels, array_column($items, 'id'));
        if ($found !== 'one') {
            $say = [$step->t($found === 'many' ? 'spoken_again_two' : 'spoken_again_option')];
            foreach ($found === 'many' ? $hit : array_keys($items) as $i) {
                $say[] = $step->t('spoken_option', ['n' => $i + 1, 'label' => rtrim($labels[$i], '.')]);
            }

            return ['say' => $say, 'wants' => 'option'] + ($kind === 'more-ballot' ? ['sealed' => true, 'private' => true] : []);
        }
        $it = $items[$hit[0]];
        if ($kind === 'more-ballot') {
            return ['say' => [$step->t('rf_kept_spoken')], 'answer' => ['ready' => true, 'question_id' => (string) ($got['question_id'] ?? '')],
                'next' => true, 'hold' => ['choice' => $it['id']], 'hold_say' => [$step->t('rf_hold_back', ['label' => rtrim($it['label'], '.')])]];
        }

        return ['say' => [$step->t('spoken_chose', ['label' => rtrim($it['label'], '.')])], 'next' => true,
            'answer' => ['id' => $it['id'], 'name' => $it['name']]];
    }

    /** A ranking said aloud: read back, then kept on a yes. */
    private function rank(SpokenStep $step, array $items, string $said): array
    {
        $order = $this->pending($step, $items);
        $yes = $order !== [] ? SpokenAnswers::yesNo($said) : null;
        if ($yes === true) {
            return ['say' => [$step->t('spoken_rank_kept')], 'pending' => null, 'next' => true, 'answer' => [
                'rankings' => array_map(fn ($i) => $items[$i]['id'], $order), 'names' => array_map(fn ($i) => $items[$i]['name'], $order)]];
        }
        if ($yes === false) {
            return ['say' => [$step->t('spoken_rank_how')], 'pending' => null, 'wants' => 'names'];
        }
        $r = SpokenAnswers::names($said, array_column($items, 'name'));
        $faults = [];
        foreach ($r['unknown'] as $w) {
            $faults[] = $step->t('spoken_rank_unknown', ['word' => $w]);
        }
        foreach ($r['two'] as $w) {
            $faults[] = $step->t('spoken_rank_two', ['word' => $w]);
        }
        foreach ($r['twice'] as $i) {
            $faults[] = $step->t('spoken_rank_twice', ['name' => $items[$i]['name']]);
        }
        if ($faults === [] && $r['order'] === []) {
            $faults[] = $step->t('spoken_again_text');
        }
        if ($faults !== []) {
            return ['say' => array_merge($faults, [$step->t('spoken_rank_how')]), 'pending' => null, 'wants' => 'names'];
        }

        return ['say' => $this->readBack($step, $items, $r['order']), 'pending' => ['order' => array_map(fn ($i) => $items[$i]['id'], $r['order'])],
            'wants' => 'yes'];
    }

    /** @return list<int> the order that waits for a yes, as indexes of the list */
    private function pending(SpokenStep $step, array $items): array
    {
        $ids = array_column($items, 'id');
        $out = [];
        foreach ((array) ($step->pending['order'] ?? []) as $id) {
            $i = array_search($id, $ids, true);
            if ($i === false) {
                return [];
            }
            $out[] = (int) $i;
        }

        return $out;
    }

    /** @return list<string> */
    private function readBack(SpokenStep $step, array $items, array $order): array
    {
        $say = [$step->t('spoken_rank_back')];
        foreach (array_values($order) as $n => $i) {
            $say[] = $step->t('spoken_option', ['n' => $n + 1, 'label' => $items[$i]['name']]);
        }
        $say[] = $step->t('spoken_rank_confirm');

        return $say;
    }

    /** @return list<string> the read's lines in words */
    private function lines(SpokenStep $step, array $got): array
    {
        return array_values(array_filter(array_map(fn ($l) => is_array($l) ? $this->words->line($step->def, $l) : '', (array) ($got['lines'] ?? []))));
    }

    /** @return list<array{id: string, name: string, label: string}> */
    private function items(SpokenStep $step, array $got): array
    {
        $out = [];
        foreach ((array) ($got['items'] ?? []) as $it) {
            if (! is_array($it) || ! is_string($it['id'] ?? null)) {
                continue;
            }
            $label = is_array($it['line'] ?? null) ? $this->words->line($step->def, $it['line']) : (string) ($it['name'] ?? '');
            $out[] = ['id' => $it['id'], 'name' => (string) ($it['name'] ?? ''), 'label' => $label];
        }

        return $out;
    }
}
