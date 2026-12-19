<?php

namespace App\Services\FirstStart;

use App\Services\Flows\Spoken\SpokenAnswers;
use App\Services\Flows\Spoken\SpokenScreen;
use App\Services\Flows\Spoken\SpokenStep;

/**
 * Lane GF7: the spoken forms of the first-start screens that a person can do by voice. Each one
 * says the same catalogue words as its screen and keeps the same answer, and the run makes the
 * answer real through the same step class (FirstStart::HANDLERS).
 *
 *   first-start-next       Welcome, Done: nothing to choose. The person says next.
 *   first-start-look       LightDark: dark, light, or follow the device        keeps { theme }
 *   first-start-colours    Colours: one of the four colour sets                keeps { scheme }
 *   first-start-size       TextSize: standard, larger, largest                 keeps { text }
 *   first-start-assistant  Assistant: talk, show words only, own assistant     keeps { mode }
 *
 * Every other first-start step says "spoken": "screen" in the flow file. A step that asks for a
 * password, a key, a code or a place on the map is never asked by voice.
 */
final class FirstStartSpoken implements SpokenScreen
{
    /** contract id => [the answer field, value => catalogue key] */
    private const CHOICES = [
        'first-start-look' => ['theme', ['dark' => 'theme_dark', 'light' => 'theme_light', 'device' => 'theme_device']],
        'first-start-colours' => ['scheme', ['standard' => 'scheme_standard', 'blue-orange' => 'scheme_blue_orange',
            'magenta-teal' => 'scheme_magenta_teal', 'shades' => 'scheme_shades']],
        'first-start-size' => ['text', ['normal' => 'size_normal', 'large' => 'size_large', 'largest' => 'size_largest']],
        'first-start-assistant' => ['mode', ['voice' => 'assistant_voice', 'quiet' => 'assistant_quiet', 'own' => 'assistant_own']],
    ];

    public function ask(SpokenStep $step): array
    {
        $spec = self::CHOICES[$step->step['spoken'] ?? ''] ?? null;
        if ($spec === null) {
            return ['say' => [], 'wants' => 'next'];
        }
        [$field, $options] = $spec;
        $say = [];
        foreach (array_values($options) as $i => $key) {
            $say[] = $step->t('spoken_option', ['n' => $i + 1, 'label' => rtrim($step->t($key), '.')]);
        }
        $say[] = $step->t('spoken_options');
        $mine = $step->mine()[$field] ?? null;
        if (is_string($mine) && isset($options[$mine])) {
            $say[] = $step->t('spoken_chose', ['label' => rtrim($step->t($options[$mine]), '.')]);
        }
        if (! empty($step->step['optional'])) {
            $say[] = $step->t('spoken_skip');
        }

        return ['say' => $say, 'wants' => 'option'];
    }

    public function hear(SpokenStep $step, string $said): array
    {
        $spec = self::CHOICES[$step->step['spoken'] ?? ''] ?? null;
        if ($spec === null) {
            return ['say' => [$step->t('spoken_help_next')]];
        }
        [$field, $options] = $spec;
        $values = array_keys($options);
        $labels = array_map(fn ($key) => rtrim($step->t($key), '.'), array_values($options));
        [$kind, $hit] = SpokenAnswers::option($said, $labels, $values);
        if ($kind !== 'one') {
            $say = [$step->t($kind === 'many' ? 'spoken_again_two' : 'spoken_again_option')];
            foreach ($kind === 'many' ? $hit : array_keys($labels) as $i) {
                $say[] = $step->t('spoken_option', ['n' => $i + 1, 'label' => $labels[$i]]);
            }

            return ['say' => $say, 'wants' => 'option'];
        }

        return [
            'say' => [$step->t('spoken_chose', ['label' => $labels[$hit[0]]])],
            // What the screen kept before stays (the contrast beside the theme).
            'answer' => [$field => $values[$hit[0]]] + $step->mine(),
            'next' => true,
        ];
    }
}
