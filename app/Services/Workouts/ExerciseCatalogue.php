<?php

namespace App\Services\Workouts;

/**
 * Lane workout-model (W-0626): the shared exercise library, written for this project as plain facts.
 *
 * Each entry has a key, a name, the muscles it works, the equipment it uses, how it is measured
 * (repetitions or time) and a short plain description of the movement. No text, picture or video
 * comes from any other source. There is no link: each person adds their own.
 * ExerciseLibrary::seed() writes these rows and can run again without making copies.
 */
final class ExerciseCatalogue
{
    /** @return list<array{slug: string, name: string, muscles: string, equipment: string, measure: string, description: string}> */
    public static function all(): array
    {
        $rows = [];
        foreach (self::ROWS as [$slug, $name, $muscles, $equipment, $measure, $description]) {
            $rows[] = ['slug' => $slug, 'name' => $name, 'muscles' => $muscles, 'equipment' => $equipment, 'measure' => $measure, 'description' => $description];
        }

        return $rows;
    }

    /**
     * A name as a person reads or hears it. Programs and sets keep the name of a library entry in
     * English; it is shown in the language of the reader. A name a person made up stays as typed.
     */
    public static function shown(string $name): string
    {
        return isset(self::names()[$name]) ? (string) __($name) : $name;
    }

    /**
     * The other way: the library name for a name the person typed, said or sent back in their own
     * language. A name that is no library name stays as it is.
     */
    public static function stored(string $name): string
    {
        $lower = mb_strtolower(trim($name));
        foreach (array_keys(self::names()) as $own) {
            if ($lower !== mb_strtolower($own) && $lower === mb_strtolower((string) __($own))) {
                return $own;
            }
        }

        return $name;
    }

    /** @return array<string, int> the names of the library */
    private static function names(): array
    {
        static $names = null;

        return $names ??= array_flip(array_column(self::ROWS, 1));
    }

    /** key, name, muscles, equipment, measure, description */
    private const ROWS = [
        // Chest
        ['push-up', 'Push-up', 'chest, shoulders, triceps', 'none', 'reps', 'Hands on the floor under the shoulders, body straight. Lower the chest toward the floor, then push back up.'],
        ['knee-push-up', 'Push-up on the knees', 'chest, shoulders, triceps', 'none', 'reps', 'A push-up with the knees on the floor instead of the toes.'],
        ['incline-push-up', 'Incline push-up', 'chest, shoulders, triceps', 'bench or box', 'reps', 'A push-up with the hands on a raised surface such as a bench.'],
        ['bench-press', 'Bench press', 'chest, shoulders, triceps', 'barbell, bench', 'reps', 'Lie on a flat bench. Lower the bar to the chest and press it up until the arms are straight.'],
        ['dumbbell-bench-press', 'Dumbbell bench press', 'chest, shoulders, triceps', 'dumbbells, bench', 'reps', 'Lie on a flat bench with a dumbbell in each hand. Lower them beside the chest and press them up.'],
        ['incline-dumbbell-press', 'Incline dumbbell press', 'upper chest, shoulders, triceps', 'dumbbells, incline bench', 'reps', 'The dumbbell press on a bench set at an angle, with the head higher than the hips.'],
        ['dumbbell-fly', 'Dumbbell fly', 'chest', 'dumbbells, bench', 'reps', 'Lie on a bench with the arms up and a slight bend at the elbows. Open the arms out to the sides, then bring them back together.'],
        ['chest-dip', 'Dip', 'chest, triceps, shoulders', 'parallel bars', 'reps', 'Hold yourself up on two bars. Bend the elbows to lower the body, then push back up.'],
        ['cable-crossover', 'Cable crossover', 'chest', 'cable machine', 'reps', 'Stand between two cable handles. Pull them forward and together in front of the chest.'],
        // Back
        ['pull-up', 'Pull-up', 'upper back, biceps', 'pull-up bar', 'reps', 'Hang from a bar with the palms facing away. Pull up until the chin is over the bar, then lower down.'],
        ['chin-up', 'Chin-up', 'upper back, biceps', 'pull-up bar', 'reps', 'A pull-up with the palms facing you.'],
        ['lat-pulldown', 'Lat pulldown', 'upper back, biceps', 'cable machine', 'reps', 'Sit at the machine and pull the wide bar down to the top of the chest, then let it rise.'],
        ['barbell-row', 'Barbell row', 'upper back, lower back, biceps', 'barbell', 'reps', 'Lean forward with a flat back. Pull the bar to the lower ribs, then lower it.'],
        ['dumbbell-row', 'One-arm dumbbell row', 'upper back, biceps', 'dumbbell, bench', 'reps', 'One hand and one knee on a bench. Pull the dumbbell up beside the ribs with the other hand, then lower it.'],
        ['seated-cable-row', 'Seated cable row', 'upper back, biceps', 'cable machine', 'reps', 'Sit with the feet braced. Pull the handle to the stomach, then let the arms go forward again.'],
        ['inverted-row', 'Inverted row', 'upper back, biceps', 'low bar or rings', 'reps', 'Hang under a low bar with the body straight and the heels on the floor. Pull the chest up to the bar.'],
        ['deadlift', 'Deadlift', 'hips, hamstrings, lower back, grip', 'barbell', 'reps', 'Stand with the bar over the middle of the feet. Hold it, keep the back flat, and stand up tall. Lower it the same way.'],
        ['romanian-deadlift', 'Romanian deadlift', 'hamstrings, hips, lower back', 'barbell or dumbbells', 'reps', 'Stand tall with the weight. Push the hips back with a slight knee bend until you feel the back of the legs, then stand up.'],
        ['back-extension', 'Back extension', 'lower back, hips', 'back extension bench', 'reps', 'Lie face down on the bench with the hips at the pad. Lower the upper body, then raise it until the body is straight.'],
        ['superman', 'Superman hold', 'lower back, hips', 'none', 'time', 'Lie face down. Lift the arms and legs a little off the floor and hold.'],
        ['face-pull', 'Face pull', 'rear shoulders, upper back', 'cable machine with rope', 'reps', 'Pull the rope toward the face, with the hands moving apart and the elbows high.'],
        ['shrug', 'Shrug', 'upper back (trapezius)', 'dumbbells or barbell', 'reps', 'Hold the weight with straight arms. Raise the shoulders toward the ears, then lower them.'],
        // Shoulders
        ['overhead-press', 'Overhead press', 'shoulders, triceps', 'barbell', 'reps', 'Stand with the bar at the front of the shoulders. Press it straight up over the head, then lower it.'],
        ['dumbbell-shoulder-press', 'Dumbbell shoulder press', 'shoulders, triceps', 'dumbbells', 'reps', 'Seated or standing, press two dumbbells from the shoulders up over the head.'],
        ['lateral-raise', 'Lateral raise', 'side shoulders', 'dumbbells', 'reps', 'Stand with a dumbbell in each hand. Raise the arms out to the sides to shoulder height, then lower them.'],
        ['front-raise', 'Front raise', 'front shoulders', 'dumbbells or plate', 'reps', 'Raise the weight in front of you to shoulder height with nearly straight arms, then lower it.'],
        ['rear-delt-fly', 'Rear shoulder fly', 'rear shoulders, upper back', 'dumbbells', 'reps', 'Lean forward with a flat back. Raise the dumbbells out to the sides, then lower them.'],
        ['pike-push-up', 'Pike push-up', 'shoulders, triceps', 'none', 'reps', 'Start with the hips high and the body in an upside-down V. Bend the arms to bring the head toward the floor, then push up.'],
        ['arnold-press', 'Rotating dumbbell press', 'shoulders, triceps', 'dumbbells', 'reps', 'Start with the palms toward you at the shoulders. Turn the palms forward as you press up over the head.'],
        // Arms
        ['barbell-curl', 'Barbell curl', 'biceps', 'barbell', 'reps', 'Stand with the bar in front of the legs, palms forward. Bend the elbows to lift the bar to the shoulders, then lower it.'],
        ['dumbbell-curl', 'Dumbbell curl', 'biceps', 'dumbbells', 'reps', 'Bend the elbows to lift the dumbbells toward the shoulders, then lower them. The elbows stay at the sides.'],
        ['hammer-curl', 'Hammer curl', 'biceps, forearms', 'dumbbells', 'reps', 'A dumbbell curl with the palms facing each other.'],
        ['triceps-pushdown', 'Triceps pushdown', 'triceps', 'cable machine', 'reps', 'Stand at the cable with the elbows at the sides. Push the handle down until the arms are straight.'],
        ['overhead-triceps-extension', 'Overhead triceps extension', 'triceps', 'dumbbell', 'reps', 'Hold one dumbbell over the head with both hands. Bend the elbows to lower it behind the head, then straighten the arms.'],
        ['bench-dip', 'Bench dip', 'triceps, shoulders', 'bench', 'reps', 'Hands on the edge of a bench behind you, feet on the floor. Bend the elbows to lower the hips, then push up.'],
        ['close-grip-bench-press', 'Close-grip bench press', 'triceps, chest', 'barbell, bench', 'reps', 'A bench press with the hands about shoulder width apart.'],
        ['skull-crusher', 'Lying triceps extension', 'triceps', 'barbell or dumbbells, bench', 'reps', 'Lie on a bench with the weight above you. Bend only the elbows to lower it toward the forehead, then straighten the arms.'],
        ['wrist-curl', 'Wrist curl', 'forearms', 'dumbbells', 'reps', 'Rest the forearms on the knees with the hands over the edge. Curl the wrists up, then lower them.'],
        // Legs
        ['bodyweight-squat', 'Squat with body weight', 'thighs, hips', 'none', 'reps', 'Stand with the feet about shoulder width apart. Bend the knees and hips to sit down, then stand up.'],
        ['back-squat', 'Back squat', 'thighs, hips, lower back', 'barbell, rack', 'reps', 'Hold the bar across the upper back. Bend the knees and hips to sit down, then stand up.'],
        ['front-squat', 'Front squat', 'thighs, hips, upper back', 'barbell, rack', 'reps', 'Hold the bar across the front of the shoulders. Squat down with the chest up, then stand.'],
        ['goblet-squat', 'Goblet squat', 'thighs, hips', 'dumbbell or kettlebell', 'reps', 'Hold one weight at the chest with both hands and squat down, then stand.'],
        ['leg-press', 'Leg press', 'thighs, hips', 'leg press machine', 'reps', 'Sit in the machine with the feet on the plate. Bend the knees to lower the plate, then push it away.'],
        ['lunge', 'Lunge', 'thighs, hips', 'none or dumbbells', 'reps', 'Step forward and bend both knees until the back knee is near the floor. Push back to standing.'],
        ['reverse-lunge', 'Reverse lunge', 'thighs, hips', 'none or dumbbells', 'reps', 'Step back and bend both knees until the back knee is near the floor. Return to standing.'],
        ['walking-lunge', 'Walking lunge', 'thighs, hips', 'none or dumbbells', 'reps', 'Lunges that move forward, one step after the other.'],
        ['split-squat', 'Split squat', 'thighs, hips', 'bench, none or dumbbells', 'reps', 'One foot forward and the back foot on a bench. Bend the front knee to lower down, then stand up.'],
        ['step-up', 'Step-up', 'thighs, hips', 'box or bench', 'reps', 'Step up onto a box with one foot and stand tall. Step back down.'],
        ['leg-extension', 'Leg extension', 'front thighs', 'leg extension machine', 'reps', 'Sit in the machine and straighten the knees to lift the pad, then lower it.'],
        ['leg-curl', 'Leg curl', 'hamstrings', 'leg curl machine', 'reps', 'Bend the knees against the pad to bring the heels toward the hips, then let them back.'],
        ['hip-thrust', 'Hip thrust', 'hips (glutes), hamstrings', 'bench, barbell or none', 'reps', 'Upper back against a bench, feet on the floor. Push the hips up until the body is flat from the knees to the shoulders.'],
        ['glute-bridge', 'Glute bridge', 'hips (glutes), hamstrings', 'none', 'reps', 'Lie on the back with the knees bent. Lift the hips off the floor, then lower them.'],
        ['calf-raise', 'Calf raise', 'calves', 'none, step or machine', 'reps', 'Stand on the balls of the feet. Rise up onto the toes, then lower the heels.'],
        ['wall-sit', 'Wall sit', 'thighs', 'wall', 'time', 'Lean the back against a wall with the knees bent as if sitting on a chair. Hold.'],
        ['kettlebell-swing', 'Kettlebell swing', 'hips, hamstrings, lower back, shoulders', 'kettlebell', 'reps', 'Push the hips back with the kettlebell between the legs, then drive the hips forward to swing it to chest height.'],
        ['box-jump', 'Box jump', 'thighs, hips, calves', 'box', 'reps', 'Jump from the floor onto a box with both feet, stand tall, then step down.'],
        ['sumo-deadlift', 'Wide-stance deadlift', 'hips, inner thighs, hamstrings', 'barbell', 'reps', 'A deadlift with the feet wide and the hands inside the knees.'],
        // Core
        ['plank', 'Plank', 'stomach, shoulders', 'none', 'time', 'Hold the body straight on the forearms and toes.'],
        ['side-plank', 'Side plank', 'side of stomach, shoulders', 'none', 'time', 'Lie on one side and hold the body straight on one forearm and the side of one foot.'],
        ['crunch', 'Crunch', 'stomach', 'none', 'reps', 'Lie on the back with the knees bent. Curl the shoulders up off the floor, then lower them.'],
        ['sit-up', 'Sit-up', 'stomach, hip flexors', 'none', 'reps', 'Lie on the back with the knees bent and sit all the way up, then lie back down.'],
        ['leg-raise', 'Lying leg raise', 'lower stomach, hip flexors', 'none', 'reps', 'Lie on the back with the legs straight. Raise the legs up, then lower them slowly.'],
        ['hanging-knee-raise', 'Hanging knee raise', 'lower stomach, hip flexors', 'pull-up bar', 'reps', 'Hang from a bar and lift the knees toward the chest, then lower them.'],
        ['russian-twist', 'Seated twist', 'side of stomach', 'none or weight', 'reps', 'Sit with the knees bent and lean back a little. Turn the upper body from one side to the other.'],
        ['bicycle-crunch', 'Bicycle crunch', 'stomach, side of stomach', 'none', 'reps', 'Lie on the back and bring one elbow toward the opposite knee, then switch sides.'],
        ['dead-bug', 'Dead bug', 'stomach', 'none', 'reps', 'Lie on the back with the arms and knees up. Lower one arm and the opposite leg, then switch.'],
        ['bird-dog', 'Bird dog', 'lower back, stomach, hips', 'none', 'reps', 'On hands and knees, reach one arm forward and the opposite leg back. Return and switch.'],
        ['mountain-climber', 'Mountain climber', 'stomach, shoulders, hip flexors', 'none', 'time', 'From the top of a push-up, bring the knees toward the chest one after the other at a quick pace.'],
        ['hollow-hold', 'Hollow hold', 'stomach', 'none', 'time', 'Lie on the back, lift the shoulders and the straight legs a little off the floor, and hold.'],
        ['ab-wheel-rollout', 'Ab wheel rollout', 'stomach, shoulders', 'ab wheel', 'reps', 'Kneel with the hands on the wheel. Roll it forward as far as you can control, then roll back.'],
        // Whole body and cardio
        ['burpee', 'Burpee', 'whole body', 'none', 'reps', 'Squat down, put the hands on the floor, jump the feet back, jump them in again, and jump up.'],
        ['jumping-jack', 'Jumping jack', 'whole body', 'none', 'time', 'Jump the feet apart while raising the arms over the head, then jump back together.'],
        ['jump-rope', 'Jump rope', 'calves, shoulders, heart and lungs', 'jump rope', 'time', 'Turn the rope and jump over it with small hops.'],
        ['high-knees', 'High knees', 'hip flexors, heart and lungs', 'none', 'time', 'Run in place and bring the knees up high.'],
        ['farmers-carry', 'Loaded carry', 'grip, shoulders, stomach', 'dumbbells or kettlebells', 'time', 'Hold a heavy weight in each hand and walk with a tall body.'],
        ['thruster', 'Squat to press', 'thighs, hips, shoulders', 'dumbbells or barbell', 'reps', 'Squat down with the weight at the shoulders, then stand and press it over the head in one movement.'],
        ['clean', 'Power clean', 'whole body', 'barbell', 'reps', 'Pull the bar fast from the floor and catch it at the front of the shoulders.'],
        ['rowing-machine', 'Rowing machine', 'whole body, heart and lungs', 'rowing machine', 'time', 'Push with the legs, then pull the handle to the stomach. Return in the opposite order.'],
        ['stationary-bike', 'Stationary bike', 'thighs, heart and lungs', 'exercise bike', 'time', 'Ride the bike at a steady pace.'],
        ['brisk-walk', 'Brisk walk', 'legs, heart and lungs', 'none', 'time', 'Walk at a pace that is faster than usual.'],
        ['run', 'Run', 'legs, heart and lungs', 'none', 'time', 'Run at a steady pace.'],
        ['stair-climb', 'Stair climb', 'thighs, hips, heart and lungs', 'stairs or stair machine', 'time', 'Walk up stairs at a steady pace.'],
        ['bear-crawl', 'Bear crawl', 'shoulders, stomach, thighs', 'none', 'time', 'On hands and feet with the knees just off the floor, move forward with the opposite hand and foot together.'],
    ];
}
