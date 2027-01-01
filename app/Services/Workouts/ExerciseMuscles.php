<?php

namespace App\Services\Workouts;

/**
 * The muscles of an exercise for the muscle map: the main ones and the ones that help.
 *
 * The table is written for the shared library of this project, from general knowledge of anatomy.
 * It copies no list of another site. The areas are those of resources/js/lib/muscleMap.js.
 * An exercise a person added has only the words they typed: the first muscle is the main one.
 */
final class ExerciseMuscles
{
    /** Every area the map can show. */
    public const AREAS = ['chest', 'delt-front', 'delt-side', 'biceps', 'forearms', 'abs', 'obliques', 'serratus', 'hipflex', 'quads', 'adductors',
        'traps', 'delt-rear', 'rotator', 'lats', 'midback', 'lowerback', 'triceps', 'glutes', 'abductors', 'hamstrings', 'calves'];

    /**
     * @return array{main: list<string>, help: list<string>}
     */
    public static function of(?string $slug, string $words = ''): array
    {
        $row = self::ROWS[(string) $slug] ?? null;
        if ($row !== null) {
            return ['main' => array_values(array_filter(explode(' ', $row[0]))), 'help' => array_values(array_filter(explode(' ', $row[1])))];
        }
        $main = $help = [];
        foreach (explode(',', mb_strtolower($words)) as $word) {
            $areas = self::areas(trim($word));
            if ($areas === []) {
                continue;
            }
            if ($main === []) {
                $main = $areas;
            } else {
                $help = array_merge($help, $areas);
            }
        }

        return ['main' => $main, 'help' => array_values(array_diff(array_unique($help), $main))];
    }

    /** @return list<string> the areas one typed muscle means. The first match wins, so a longer name stands before its short form. */
    private static function areas(string $word): array
    {
        foreach (self::WORDS as $pattern => $areas) {
            if ($word !== '' && preg_match('/'.$pattern.'/u', $word) === 1) {
                return explode(' ', $areas);
            }
        }

        return [];
    }

    private const WORDS = [
        'hip flexor' => 'hipflex', 'rear (shoulder|delt)' => 'delt-rear', 'side (shoulder|delt)' => 'delt-side', 'front (shoulder|delt)' => 'delt-front',
        'rotator' => 'rotator', 'shoulder|delt' => 'delt-front delt-side', 'chest|pec' => 'chest', 'tricep' => 'triceps', 'bicep' => 'biceps',
        'forearm|grip|wrist' => 'forearms', 'oblique|side of stomach' => 'obliques', 'stomach|\\babs?\\b|core|abdom' => 'abs', 'serratus' => 'serratus',
        'inner thigh|adductor|groin' => 'adductors', 'outer (hip|thigh)|abductor' => 'abductors', 'hamstring|back of (the )?thigh' => 'hamstrings',
        'quad|thigh' => 'quads', 'glute|butt|hips?\\b' => 'glutes', 'cal(f|ves)' => 'calves', 'trap' => 'traps', 'lower back' => 'lowerback',
        '\\blats?\\b' => 'lats', 'upper back|\\bback\\b' => 'lats midback', 'legs?\\b' => 'quads hamstrings calves',
    ];

    /** key of the library => [main areas, helping areas] */
    private const ROWS = [
        'push-up' => ['chest', 'delt-front triceps serratus abs'],
        'knee-push-up' => ['chest', 'delt-front triceps serratus'],
        'incline-push-up' => ['chest', 'delt-front triceps serratus'],
        'bench-press' => ['chest', 'delt-front triceps'],
        'dumbbell-bench-press' => ['chest', 'delt-front triceps'],
        'incline-dumbbell-press' => ['chest delt-front', 'triceps'],
        'dumbbell-fly' => ['chest', 'delt-front biceps'],
        'chest-dip' => ['chest triceps', 'delt-front'],
        'cable-crossover' => ['chest', 'delt-front'],
        'pull-up' => ['lats', 'biceps midback traps delt-rear forearms'],
        'chin-up' => ['lats biceps', 'midback traps delt-rear forearms'],
        'lat-pulldown' => ['lats', 'biceps midback traps delt-rear'],
        'barbell-row' => ['lats midback', 'traps delt-rear biceps lowerback forearms'],
        'dumbbell-row' => ['lats midback', 'traps delt-rear biceps forearms'],
        'seated-cable-row' => ['lats midback', 'traps delt-rear biceps forearms'],
        'inverted-row' => ['lats midback', 'traps delt-rear biceps forearms'],
        'deadlift' => ['glutes hamstrings lowerback', 'quads traps forearms adductors'],
        'romanian-deadlift' => ['hamstrings glutes', 'lowerback forearms'],
        'back-extension' => ['lowerback', 'glutes hamstrings'],
        'superman' => ['lowerback', 'glutes hamstrings delt-rear'],
        'face-pull' => ['delt-rear midback', 'traps rotator biceps'],
        'shrug' => ['traps', 'forearms'],
        'overhead-press' => ['delt-front delt-side', 'triceps traps serratus'],
        'dumbbell-shoulder-press' => ['delt-front delt-side', 'triceps traps serratus'],
        'lateral-raise' => ['delt-side', 'delt-front traps'],
        'front-raise' => ['delt-front', 'delt-side chest serratus'],
        'rear-delt-fly' => ['delt-rear', 'midback traps rotator'],
        'pike-push-up' => ['delt-front', 'triceps chest serratus'],
        'arnold-press' => ['delt-front delt-side', 'triceps traps serratus'],
        'barbell-curl' => ['biceps', 'forearms'],
        'dumbbell-curl' => ['biceps', 'forearms'],
        'hammer-curl' => ['biceps forearms', ''],
        'triceps-pushdown' => ['triceps', 'forearms'],
        'overhead-triceps-extension' => ['triceps', ''],
        'bench-dip' => ['triceps', 'delt-front chest'],
        'close-grip-bench-press' => ['triceps', 'chest delt-front'],
        'skull-crusher' => ['triceps', ''],
        'wrist-curl' => ['forearms', ''],
        'bodyweight-squat' => ['quads glutes', 'adductors hamstrings calves'],
        'back-squat' => ['quads glutes', 'adductors hamstrings lowerback calves'],
        'front-squat' => ['quads', 'glutes adductors abs midback calves'],
        'goblet-squat' => ['quads glutes', 'adductors abs calves'],
        'leg-press' => ['quads glutes', 'adductors hamstrings'],
        'lunge' => ['quads glutes', 'hamstrings adductors calves'],
        'reverse-lunge' => ['quads glutes', 'hamstrings adductors calves'],
        'walking-lunge' => ['quads glutes', 'hamstrings adductors calves'],
        'split-squat' => ['quads glutes', 'hamstrings adductors calves'],
        'step-up' => ['quads glutes', 'hamstrings calves'],
        'leg-extension' => ['quads', ''],
        'leg-curl' => ['hamstrings', 'calves'],
        'hip-thrust' => ['glutes', 'hamstrings quads'],
        'glute-bridge' => ['glutes', 'hamstrings'],
        'calf-raise' => ['calves', ''],
        'wall-sit' => ['quads', 'glutes adductors'],
        'kettlebell-swing' => ['glutes hamstrings', 'lowerback delt-front abs'],
        'box-jump' => ['quads glutes calves', 'hamstrings'],
        'sumo-deadlift' => ['glutes adductors', 'quads hamstrings lowerback forearms'],
        'plank' => ['abs', 'obliques delt-front quads'],
        'side-plank' => ['obliques', 'abs abductors delt-side'],
        'crunch' => ['abs', 'obliques'],
        'sit-up' => ['abs', 'hipflex obliques'],
        'leg-raise' => ['abs', 'hipflex obliques'],
        'hanging-knee-raise' => ['abs hipflex', 'obliques forearms'],
        'russian-twist' => ['obliques', 'abs hipflex'],
        'bicycle-crunch' => ['abs obliques', 'hipflex'],
        'dead-bug' => ['abs', 'hipflex obliques'],
        'bird-dog' => ['lowerback glutes', 'abs delt-front hamstrings'],
        'mountain-climber' => ['abs', 'hipflex delt-front chest quads'],
        'hollow-hold' => ['abs', 'hipflex quads'],
        'ab-wheel-rollout' => ['abs', 'lats obliques hipflex triceps'],
        'burpee' => ['quads chest', 'delt-front triceps glutes abs calves'],
        'jumping-jack' => ['calves delt-side', 'abductors adductors quads'],
        'jump-rope' => ['calves', 'quads forearms delt-side'],
        'high-knees' => ['hipflex', 'quads calves abs'],
        'farmers-carry' => ['forearms traps', 'abs obliques glutes'],
        'thruster' => ['quads glutes delt-front', 'triceps delt-side abs'],
        'clean' => ['glutes quads traps', 'hamstrings lowerback delt-front calves'],
        'rowing-machine' => ['quads lats midback', 'glutes hamstrings biceps lowerback'],
        'stationary-bike' => ['quads', 'hamstrings glutes calves'],
        'brisk-walk' => ['calves', 'quads hamstrings glutes'],
        'run' => ['quads calves', 'hamstrings glutes hipflex'],
        'stair-climb' => ['quads glutes', 'calves hamstrings'],
        'bear-crawl' => ['delt-front abs quads', 'chest triceps hipflex'],
    ];
}
