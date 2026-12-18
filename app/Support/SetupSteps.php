<?php

namespace App\Support;

use App\Services\Setup\Steps\StepPage;

/**
 * Setup flow wave V1 (W-0766): the step list of the setup flow and its order rules.
 *
 * The list is config('cga.setup_steps'), loaded from resources/js/registry/setupSteps.json, the
 * same file the page reads. The rules are the same as in resources/js/lib/setupFlow.js:
 * a step shows when its box_kinds hold the box kind, when it shows on a light install or the box
 * is not light, when it needs no internet or the box is online, when its device list holds the
 * device (devices for the owner, later_devices for every other role), when it is asked of a
 * group the role belongs to, and when its hidden_for does not hold the role or the context key
 * 'shown' holds the step (a household head switched it on for a child, S9.5). Outside the
 * rehearsal, a step asked only of 'nobody', a terminal step and a row of the flows 'tool' and
 * 'about' do not show, and a 'fallback' row does not show.
 *
 * Order: the list order, with the lead of the variant first (lead.<variant> in the file).
 * next, back and first stay inside one walk: setup (with the fallback), guest, tool or about.
 *
 * Each row has a scope: 'box', 'person', 'both' (a split step) or 'none'. scopes() gives the
 * halves a context answers. A handler of a split step saves only those halves.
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

    /**
     * True when the step has a real page of its own at /setup/walk/{id}: a handler with a component.
     * A step in the list with no page shows as its card at /setup/stage/{id}.
     */
    public static function hasPage(string $id): bool
    {
        $handler = self::handler($id);

        return $handler !== null && $handler->component() !== '';
    }

    /** @return list<string> the ids of the steps that show in this context, in flow order; with a flow, only its rows */
    public static function visible(array $ctx, ?string $flow = null): array
    {
        $out = [];
        foreach (self::ordered($ctx) as $row) {
            if (($flow === null || ($row['flow'] ?? 'setup') === $flow) && self::reasonFor($row, $ctx) === null) {
                $out[] = (string) $row['id'];
            }
        }

        return $out;
    }

    /** 'box_kind', 'light', 'online', 'device', 'rehearsal_only', 'fallback', 'asked', 'role', or null when the step shows. An unknown id gives 'asked'. */
    public static function hiddenReason(string $id, array $ctx): ?string
    {
        $row = self::find($id);

        return $row === null ? 'asked' : self::reasonFor($row, $ctx);
    }

    /** The next step that shows after this one in the same walk, or null. */
    public static function next(string $id, array $ctx): ?string
    {
        return self::step($id, $ctx, 1);
    }

    /** The step that shows before this one in the same walk, or null. */
    public static function back(string $id, array $ctx): ?string
    {
        return self::step($id, $ctx, -1);
    }

    /** The first step that shows in the setup walk or the guest walk, in one stage when a stage is given, or null. */
    public static function first(array $ctx, ?string $stage = null): ?string
    {
        foreach (self::ordered($ctx) as $row) {
            if ($stage !== null && ($row['stage'] ?? null) !== $stage) {
                continue;
            }
            if ($stage === null && ! in_array(self::walkOf($row), ['setup', 'guest'], true)) {
                continue;
            }
            if (self::reasonFor($row, $ctx) === null) {
                return (string) $row['id'];
            }
        }

        return null;
    }

    /**
     * The halves of a step this context answers: 'box' and 'person', in that order. A row asked
     * of nobody, or an unknown id, gives none. A split row ('both') gives the box half only to a
     * role whose groups hold the box or host group of the row.
     *
     * @return list<string>
     */
    public static function scopes(string $id, array $ctx): array
    {
        $row = self::find($id);
        if ($row === null) {
            return [];
        }

        return match ((string) ($row['scope'] ?? 'person')) {
            'none' => [],
            'box' => ['box'],
            'both' => array_intersect((array) ($row['asked'] ?? []), array_intersect(['box', 'host'], self::ROLE_ASKED[$ctx['role'] ?? ''] ?? [])) === []
                ? ['person'] : ['box', 'person'],
            default => ['person'],
        };
    }

    /** @return list<array> the rows in flow order for this context: the lead of the variant first, then the rest */
    private static function ordered(array $ctx): array
    {
        $rows = array_values(self::all());
        $lead = (array) ((config('cga.setup_steps')['lead'] ?? [])[$ctx['variant'] ?? ''] ?? []);
        if ($lead === []) {
            return $rows;
        }
        $first = [];
        foreach ($lead as $id) {
            foreach ($rows as $row) {
                if ($row['id'] === $id) {
                    $first[] = $row;
                }
            }
        }

        return array_merge($first, array_values(array_filter($rows, fn ($row) => ! in_array($row['id'], $lead, true))));
    }

    /** The walk a row belongs to. The fallback row walks with the setup rows. */
    private static function walkOf(array $row): string
    {
        $flow = (string) ($row['flow'] ?? 'setup');

        return $flow === 'fallback' ? 'setup' : $flow;
    }

    private static function step(string $id, array $ctx, int $by): ?string
    {
        $list = self::ordered($ctx);
        $at = null;
        foreach ($list as $i => $row) {
            if ($row['id'] === $id) {
                $at = $i;
                break;
            }
        }
        if ($at === null) {
            return null;
        }
        $walk = self::walkOf($list[$at]);
        for ($i = $at + $by; $i >= 0 && $i < count($list); $i += $by) {
            if (self::walkOf($list[$i]) === $walk && self::reasonFor($list[$i], $ctx) === null) {
                return (string) $list[$i]['id'];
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
        if (($ctx['online'] ?? true) === false && ($row['needs_online'] ?? false) === true) {
            return 'online';
        }
        $device = $ctx['device'] ?? null;
        $devices = ($ctx['role'] ?? null) === 'owner' ? ($row['devices'] ?? []) : ($row['later_devices'] ?? $row['devices'] ?? []);
        if ($device !== null && $device !== '' && ! in_array($device, (array) $devices, true)) {
            return 'device';
        }
        $asked = array_values((array) ($row['asked'] ?? []));
        $nobodyOnly = $asked !== [] && array_diff($asked, ['nobody']) === [];
        $flow = (string) ($row['flow'] ?? 'setup');
        $rehearsal = ! empty($ctx['rehearsal']);
        if (! $rehearsal && ($nobodyOnly || ($row['terminal'] ?? false) === true || in_array($flow, ['tool', 'about'], true))) {
            return 'rehearsal_only';
        }
        if (! $rehearsal && $flow === 'fallback') {
            return 'fallback';
        }
        if ($nobodyOnly) {
            return null;
        }
        $groups = self::ROLE_ASKED[$ctx['role'] ?? ''] ?? [];
        if (array_intersect($asked, $groups) === []) {
            return 'asked';
        }

        // S9.5: a household head switches a step on for a child. ctx.shown holds the ids.
        return in_array($ctx['role'] ?? '', (array) ($row['hidden_for'] ?? []), true)
            && ! in_array((string) $row['id'], (array) ($ctx['shown'] ?? []), true) ? 'role' : null;
    }

    /** @return list<string> the steps a household head may switch on for a child: the rows whose hidden_for holds 'child' (S9.5) */
    public static function childSwitchable(): array
    {
        $out = [];
        foreach (self::all() as $id => $row) {
            if (in_array('child', (array) ($row['hidden_for'] ?? []), true)) {
                $out[] = (string) $id;
            }
        }

        return $out;
    }
}
