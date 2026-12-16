<?php

namespace App\Support;

use App\Services\Setup\Steps\StepPage;

/**
 * Setup flow wave V1 (W-0766): the step list of the setup flow and its order rules.
 *
 * The list is config('cga.setup_steps'), loaded from resources/js/registry/setupSteps.json, the
 * same file the page reads. The rules are the same as in resources/js/lib/setupFlow.js:
 * a step shows when its box_kinds hold the box kind, when it shows on a light install or the box
 * is not light, when its devices hold the device (or no device is set), and when it is asked of a
 * group the role belongs to. A step asked only of 'nobody', and a terminal step, show only in
 * the rehearsal.
 *
 * The context has the same keys everywhere: see App\Support\SetupContext.
 *
 * A step has a handler when the class App\Services\Setup\Steps\<slug> exists (S1.2 -> S1_2), or
 * the container binds that name. No registry file exists; discovery is by class name.
 */
final class SetupSteps
{
    /** The groups of the 'asked' column that each role belongs to. */
    public const ROLE_ASKED = [
        'owner' => ['box', 'person', 'head', 'host', 'call_host'],
        'head' => ['person', 'head', 'call_host'],
        'person' => ['person'],
        'child' => ['person'],
        'house_guest' => ['person'],
        'guest' => ['guest'],
    ];

    /** The namespace of the step handlers. */
    public const HANDLER_NAMESPACE = 'App\\Services\\Setup\\Steps\\';

    /** @return array<string, array> every step row, keyed by id, in flow order */
    public static function all(): array
    {
        $out = [];
        foreach ((array) (config('cga.setup_steps')['steps'] ?? []) as $row) {
            if (is_array($row) && isset($row['id'])) {
                $out[(string) $row['id']] = $row;
            }
        }

        return $out;
    }

    /** @return list<string> the stage ids in order */
    public static function stages(): array
    {
        return array_values((array) (config('cga.setup_steps')['stages'] ?? []));
    }

    public static function find(string $id): ?array
    {
        return self::all()[$id] ?? null;
    }

    /** The step id with its dot written as an underscore: S1.2 -> S1_2, S7.4a -> S7_4a. */
    public static function slug(string $id): string
    {
        $at = strpos($id, '.');

        return $at === false ? $id : substr_replace($id, '_', $at, 1);
    }

    /** The handler of a step, or null when the step or its class does not exist. */
    public static function handler(string $id): ?StepPage
    {
        if (self::find($id) === null) {
            return null;
        }
        $class = self::HANDLER_NAMESPACE.self::slug($id);
        if (! app()->bound($class) && ! class_exists($class)) {
            return null;
        }
        $handler = app($class);

        return $handler instanceof StepPage ? $handler : null;
    }

    /** @return list<string> the ids of the steps that show in this context, in flow order */
    public static function visible(array $ctx): array
    {
        $out = [];
        foreach (self::all() as $id => $row) {
            if (self::reasonFor($row, $ctx) === null) {
                $out[] = $id;
            }
        }

        return $out;
    }

    /** 'box_kind', 'light', 'device', 'asked', 'rehearsal_only', or null when the step shows. An unknown id gives 'asked'. */
    public static function hiddenReason(string $id, array $ctx): ?string
    {
        $row = self::find($id);

        return $row === null ? 'asked' : self::reasonFor($row, $ctx);
    }

    /** The next step that shows after this one, or null. */
    public static function next(string $id, array $ctx): ?string
    {
        $ids = array_keys(self::all());
        $at = array_search($id, $ids, true);
        if ($at === false) {
            return null;
        }
        $all = self::all();
        for ($i = $at + 1; $i < count($ids); $i++) {
            if (self::reasonFor($all[$ids[$i]], $ctx) === null) {
                return $ids[$i];
            }
        }

        return null;
    }

    /** The step that shows before this one, or null. */
    public static function back(string $id, array $ctx): ?string
    {
        $ids = array_keys(self::all());
        $at = array_search($id, $ids, true);
        if ($at === false) {
            return null;
        }
        $all = self::all();
        for ($i = $at - 1; $i >= 0; $i--) {
            if (self::reasonFor($all[$ids[$i]], $ctx) === null) {
                return $ids[$i];
            }
        }

        return null;
    }

    /** The first step that shows, in one stage when a stage is given, or null. */
    public static function first(array $ctx, ?string $stage = null): ?string
    {
        foreach (self::all() as $id => $row) {
            if (($stage === null || ($row['stage'] ?? null) === $stage) && self::reasonFor($row, $ctx) === null) {
                return $id;
            }
        }

        return null;
    }

    private static function reasonFor(array $row, array $ctx): ?string
    {
        if (! in_array($ctx['box_kind'] ?? 'full', (array) ($row['box_kinds'] ?? []), true)) {
            return 'box_kind';
        }
        if (! empty($ctx['light']) && empty($row['light'])) {
            return 'light';
        }
        $device = $ctx['device'] ?? null;
        if ($device !== null && $device !== '' && ! in_array($device, (array) ($row['devices'] ?? []), true)) {
            return 'device';
        }
        $asked = array_values((array) ($row['asked'] ?? []));
        $nobodyOnly = $asked !== [] && array_diff($asked, ['nobody']) === [];
        if (($nobodyOnly || ($row['terminal'] ?? false) === true) && empty($ctx['rehearsal'])) {
            return 'rehearsal_only';
        }
        if ($nobodyOnly) {
            return null;
        }
        $groups = self::ROLE_ASKED[$ctx['role'] ?? ''] ?? [];

        return array_intersect($asked, $groups) === [] ? 'asked' : null;
    }
}
