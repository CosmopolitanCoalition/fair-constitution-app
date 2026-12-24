<?php

namespace App\Services\Assistant;

/**
 * Lane wj-typed-acts: the page where a person makes a record themselves, for each tool that makes one.
 *
 * When no brain can do what the person asked (the tool is refused, or no tool of the turn can do it),
 * the answer says so plainly and names this page. The reply carries it as "page": {title, link}, and the
 * sentence in the text names the same address. The links are the links of TurnResult, so the card and
 * the page agree.
 */
class ActionPages
{
    /** The tool ids that make a record, with the kind of record they make. */
    public const TOOLS = [
        'tasks' => 'task', 'journal' => 'note', 'schedule' => 'event',
        \App\Services\Timers\SpokenTimers::TOOL => 'timer', 'wch_watches' => 'watch',
        \App\Services\Tasks\SpokenWorkList::CHANGE => 'task',
    ];

    /** The plain name of each page. */
    private const TITLES = ['task' => 'Tasks', 'note' => 'Notes', 'event' => 'Calendar', 'timer' => 'Timers', 'alarm' => 'Timers', 'watch' => 'Watches'];

    /** @return array{title: string, link: string}|null the page for this tool, or null when the tool makes no record */
    public static function forTool(?string $toolId): ?array
    {
        $kind = self::TOOLS[(string) $toolId] ?? null;

        return $kind === null ? null : ['title' => \App\Support\Words::of(self::TITLES[$kind]), 'link' => TurnResult::LINKS[$kind]];
    }

    /** The sentence that names the page, or an empty string when the tool has none. */
    public static function sentence(?string $toolId): string
    {
        $page = self::forTool($toolId);

        return $page === null ? '' : __('You can do it yourself on the :title page: :link.', ['title' => $page['title'], 'link' => $page['link']]);
    }

    /** The list of pages for the standing instructions of a brain. */
    public static function promptLines(): string
    {
        $lines = [];
        foreach (array_unique(array_values(self::TOOLS)) as $kind) {
            $lines[] = '- '.\App\Support\Words::of(self::TITLES[$kind]).': '.TurnResult::LINKS[$kind];
        }

        return implode("\n", $lines);
    }
}
