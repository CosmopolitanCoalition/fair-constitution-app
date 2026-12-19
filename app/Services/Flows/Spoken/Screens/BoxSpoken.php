<?php

namespace App\Services\Flows\Spoken\Screens;

use App\Services\Flows\Spoken\SpokenAnswers;
use App\Services\Flows\Spoken\SpokenScreen;
use App\Services\Flows\Spoken\SpokenStep;

/**
 * Lane GF11: the spoken form of three screens of the box guides.
 *
 *   box-digits  (screens/BoxMeshDigits.vue, join-mesh) reads the name of the other box and its six
 *               groups of numbers (mesh.digits), slowly, group by group. The run keeps { id }, as
 *               the screen does. No request: it says so and keeps { id: null }.
 *   box-voice   (screens/BoxVoicePick.vue, voice-setup) the voices of the box (voice.voices). The
 *               person names one by its words or its number. The run keeps { voice }.
 *   box-sound   (screens/BoxSoundCheck.vue, voice-setup) by voice the check is already done: the
 *               person hears this line, so the speaker works, and the box heard them, so the
 *               microphone works. The run keeps { speaker: heard, mic: heard }.
 *
 * Each reads the same service as its screen, says the flow's catalogue words and keeps the same answer.
 */
final class BoxSpoken implements SpokenScreen
{
    public function ask(SpokenStep $step): array
    {
        return match ($step->step['spoken']) {
            'box-digits' => $this->digits($step),
            'box-voice' => $this->voices($step),
            'box-sound' => ['say' => [$step->t('vs_sound_spoken')], 'wants' => 'next', 'answer' => ['speaker' => 'heard', 'mic' => 'heard']],
        };
    }

    public function hear(SpokenStep $step, string $said): array
    {
        if ($step->step['spoken'] !== 'box-voice') {
            return ['say' => [$step->t('spoken_help_next')]];
        }
        $items = $this->items($step);
        if ($items === []) {
            return ['say' => [$step->t('spoken_help_next')]];
        }
        $labels = array_column($items, 'name');
        [$kind, $hit] = SpokenAnswers::option($said, $labels);
        if ($kind !== 'one') {
            $say = [$step->t('spoken_again_option')];
            foreach (array_keys($items) as $i) {
                $say[] = $step->t('spoken_option', ['n' => $i + 1, 'label' => $labels[$i]]);
            }

            return ['say' => $say, 'wants' => 'option'];
        }
        $it = $items[$hit[0]];

        return ['say' => [$step->t('spoken_chose', ['label' => $it['name']])], 'next' => true, 'answer' => ['voice' => $it['id']]];
    }

    private function digits(SpokenStep $step): array
    {
        $got = $step->read();
        if ($got === null) {
            return ['say' => [$step->t('spoken_read_failed')], 'wants' => 'next'];
        }
        if (! is_string($got['id'] ?? null)) {
            return ['say' => [$step->t('jm_digits_none')], 'wants' => 'next', 'answer' => ['id' => null]];
        }
        $groups = implode(', ', explode(' ', (string) $got['digits']));

        return ['say' => [$step->t('jm_digits_spoken', ['box' => (string) $got['box'], 'digits' => $groups])], 'wants' => 'next', 'answer' => ['id' => $got['id']]];
    }

    private function voices(SpokenStep $step): array
    {
        $items = $this->items($step);
        if ($items === []) {
            return ['say' => [$step->t('spoken_read_failed')], 'wants' => 'next'];
        }
        $say = [];
        foreach ($items as $i => $it) {
            $say[] = $step->t('spoken_option', ['n' => $i + 1, 'label' => $it['name']]);
        }
        $say[] = $step->t('spoken_options');

        return ['say' => $say, 'wants' => 'option'];
    }

    /** @return list<array{id: string, name: string}> */
    private function items(SpokenStep $step): array
    {
        $out = [];
        foreach ((array) ($step->read()['items'] ?? []) as $it) {
            if (is_array($it) && is_string($it['id'] ?? null)) {
                $out[] = ['id' => $it['id'], 'name' => (string) ($it['name'] ?? $it['id'])];
            }
        }

        return $out;
    }
}
