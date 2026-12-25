<?php

namespace App\Services\Flows\Spoken\Screens;

use App\Services\Flows\Spoken\SpokenAnswers;
use App\Services\Flows\Spoken\SpokenScreen;
use App\Services\Flows\Spoken\SpokenStep;
use App\Support\ReaderLanguage;

/**
 * Lane F29-W1: the spoken forms of the ranked-ballot screens that are not the ranking itself.
 *
 *   ballot-race   (screens/BallotRace.vue) says the race the person votes in and keeps the same
 *                 answer the screen keeps: { why, race_id, election_id, jurisdiction_id, many }.
 *   ballot-which  (screens/BallotWhich.vue) several races are open: the person names one.
 *   ballot-count  (screens/BallotCount.vue) the count of the sample race in practice (the quota
 *                 and who is elected); in a real run it says the count runs when the ballot closes.
 */
final class BallotSpoken implements SpokenScreen
{
    public function ask(SpokenStep $step): array
    {
        return match ($step->step['spoken'] ?? null) {
            'ballot-race' => $this->race($step),
            'ballot-which' => $this->which($step),
            default => $this->count($step),
        };
    }

    public function hear(SpokenStep $step, string $said): array
    {
        if (($step->step['spoken'] ?? null) !== 'ballot-which') {
            return ['say' => [$step->t('spoken_help_next')]];
        }
        $races = array_values((array) ($step->read()['races'] ?? []));
        $labels = array_map(fn ($r) => $step->t('rb_race_open', ['place' => $r['place'] ?? '', 'seats' => $r['seats'] ?? '']), $races);
        [$kind, $hit] = SpokenAnswers::option($said, $labels);
        if ($kind !== 'one') {
            return ['say' => [$step->t($kind === 'many' ? 'spoken_again_two' : 'spoken_again_option')], 'wants' => 'option'];
        }
        $r = $races[$hit[0]];

        return ['say' => [$step->t('spoken_chose', ['label' => $labels[$hit[0]]])], 'next' => true,
            'answer' => ['race_id' => $r['race_id'], 'election_id' => $r['election_id'], 'jurisdiction_id' => $r['jurisdiction_id']]];
    }

    private function race(SpokenStep $step): array
    {
        $got = $step->read();
        if ($got === null) {
            return ['say' => [$step->t('spoken_read_failed')], 'wants' => 'next'];
        }
        $open = ! empty($got['open']);
        $why = $open ? 'open' : (string) ($got['why'] ?? 'none');
        $answer = $open && isset($got['race_id'])
            ? ['why' => $why, 'race_id' => $got['race_id'], 'election_id' => $got['election_id'], 'jurisdiction_id' => $got['jurisdiction_id']]
            : ['why' => $why];
        if (! empty($got['many'])) {
            $answer['many'] = true;
        }
        if ($open && ! isset($got['race_id'])) {
            $say = [$step->t('rb_race_many', ['n' => $got['count'] ?? ''])];
        } elseif ($open) {
            $say = array_merge($step->practice() ? [$step->t('rb_practice_note')] : [], [
                $step->t('rb_race_open', ['place' => $got['place'] ?? '', 'seats' => $got['seats'] ?? '']),
                $step->t('rb_race_candidates', ['n' => count((array) ($got['candidates'] ?? []))]),
                $step->t('rb_race_where'),
            ]);
        } else {
            $say = [$step->t($why === 'voted' ? 'rb_race_voted' : 'rb_race_none')];
        }

        return ['say' => $say, 'wants' => 'next', 'answer' => $answer];
    }

    private function which(SpokenStep $step): array
    {
        $got = $step->read();
        if ($got === null) {
            return ['say' => [$step->t('spoken_read_failed')], 'wants' => 'next'];
        }
        $races = array_values((array) ($got['races'] ?? []));
        if ($races === []) {
            return ['say' => [$step->t('rb_race_none')], 'wants' => 'next'];
        }
        $say = [$step->t('rb_which_count', ['n' => count($races)])];
        foreach ($races as $i => $r) {
            $say[] = $step->t('spoken_option', ['n' => $i + 1, 'label' => $step->t('rb_race_open', ['place' => $r['place'] ?? '', 'seats' => $r['seats'] ?? ''])]);
        }
        $say[] = $step->t('spoken_options');

        return ['say' => $say, 'wants' => 'option'];
    }

    private function count(SpokenStep $step): array
    {
        if (! $step->practice()) {
            return ['say' => [$step->t('rb_count_real')], 'wants' => 'next'];
        }
        $count = null;
        foreach ((array) ($step->acts()['cast']['others'] ?? []) as $o) {
            if (is_array($o['count'] ?? null)) {
                $count = $o['count'];
            }
        }
        if ($count === null) {
            return ['say' => [$step->t('rb_count_none')], 'wants' => 'next'];
        }

        return ['say' => [
            $step->t('rb_count_lede'),
            $step->t('count_quota', ['total' => $count['total'] ?? '', 'seats' => $count['seats'] ?? '', 'quota' => $count['quota'] ?? '', 'count' => $count['quota'] ?? '']),
            $step->t('count_elected', ['names' => ReaderLanguage::list((array) ($count['elected'] ?? []))]),
        ], 'wants' => 'next'];
    }
}
