<?php

namespace App\Services\Devices;

/**
 * W-0591 - the pages a screen can be asked to open.
 *
 * The pages come from the page registry (resources/js/registry/surfaces.js). The registry keeps
 * each row on one line with id before href, so this class reads the rows as text. A person names
 * a page by its registry id, by its name in the registry, or by a common spoken word.
 *
 * Each page is marked private or not. A private page shows a person's own items. A page of the
 * public record, the rooms, the help pages and the display pages is not private.
 */
class ScreenPages
{
    /**
     * Spoken words, the registry id each one means, and the address to use when the registry
     * file cannot be read. tests/js/screenActs.test.mjs holds each pair to the registry.
     */
    public const SPOKEN = [
        'home' => ['workspace-home', '/workspace'],
        'start' => ['workspace-home', '/workspace'],
        'calendar' => ['workspace-calendar', '/workspace/calendar'],
        'agenda' => ['workspace-calendar', '/workspace/calendar'],
        'tasks' => ['workspace-tasks', '/workspace/tasks'],
        'task list' => ['workspace-tasks', '/workspace/tasks'],
        'to do list' => ['workspace-tasks', '/workspace/tasks'],
        'notes' => ['workspace-notes', '/workspace/notes'],
        'messages' => ['workspace-messages', '/messages'],
        'texts' => ['workspace-texts', '/workspace/texts'],
        'mail' => ['workspace-inbox', '/workspace/inbox'],
        'email' => ['workspace-inbox', '/workspace/inbox'],
        'inbox' => ['workspace-inbox', '/workspace/inbox'],
        'contacts' => ['workspace-contacts', '/workspace/contacts'],
        'phone' => ['workspace-phone', '/workspace/phone'],
        'media' => ['workspace-media', '/workspace/media'],
        'film' => ['workspace-media', '/workspace/media'],
        'films' => ['workspace-media', '/workspace/media'],
        'movie' => ['workspace-media', '/workspace/media'],
        'movies' => ['workspace-media', '/workspace/media'],
        'video' => ['workspace-media', '/workspace/media'],
        'videos' => ['workspace-media', '/workspace/media'],
        'music' => ['workspace-media', '/workspace/media'],
        'questions' => ['workspace-questions', '/workspace/questions'],
        'routines' => ['workspace-routines', '/workspace/routines'],
        'posts' => ['posts', '/posts'],
        'household' => ['household', '/household'],
        'settings' => ['settings-home', '/settings'],
        'display home' => ['display-home', '/display/home'],
    ];

    /** The areas of the registry whose pages show no person's own items. */
    private const OPEN_AREAS = ['screens', 'rooms', 'elections', 'chamber', 'executive', 'courts', 'places', 'market', 'help', 'records'];

    /** Pages outside those areas that also show no person's own items. The media page lists the media folder. */
    private const OPEN_PAGES = ['workspace-media'];

    /** An address a screen may be sent to: a path on this node, with no record id to fill in. Two slashes at the start name another host and are refused. */
    private const ADDRESS = '#^/(?!/)[A-Za-z0-9/_\-.?=&%]{0,190}$#';

    /** @var array<string, array{id: string, href: string, name: string, area: string}>|null the registry rows, by id */
    private static ?array $rows = null;

    /**
     * The page a person named, or null when no page has that id, name or spoken word.
     *
     * @return array{id: string, href: string, name: string, private: bool}|null
     */
    public static function find(string $said): ?array
    {
        $rows = self::rows();
        $word = self::normalize($said);
        if ($word === '') {
            return null;
        }
        // A spoken word comes first: "home" means the person's own start page.
        if (isset(self::SPOKEN[$word])) {
            [$id, $href] = self::SPOKEN[$word];

            return self::page($rows[$id] ?? ['id' => $id, 'href' => $href, 'name' => ucfirst($word), 'area' => 'workspace']);
        }
        // Then a registry id, as it was given or in lower case.
        foreach ([trim($said), $word] as $id) {
            if (isset($rows[$id])) {
                return self::page($rows[$id]);
            }
        }
        // The name of the page in the registry, for example "who sees what".
        foreach ($rows as $row) {
            if (self::normalize($row['name']) === $word) {
                return self::page($row);
            }
        }

        return null;
    }

    /** A few words a person can say, for the answer to an unknown page. */
    public static function examples(): string
    {
        return 'calendar, tasks, notes, messages, home or media';
    }

    /** True when the address is one a screen may be sent to. */
    public static function allowsAddress(string $href): bool
    {
        return preg_match(self::ADDRESS, $href) === 1;
    }

    /** What a person said, in lower case, without "my", "the" and the word "page". */
    public static function normalize(string $said): string
    {
        $s = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^\p{L}\p{N}\- ]+/u', ' ', mb_strtolower($said))));
        $s = (string) preg_replace('/^(?:my|the|our|a|an) /', '', $s);

        return trim((string) preg_replace('/ (?:page|screen|tab)$/', '', $s));
    }

    /**
     * @param  array{id: string, href: string, name: string, area: string}  $row
     * @return array{id: string, href: string, name: string, private: bool}
     */
    private static function page(array $row): array
    {
        return ['id' => $row['id'], 'href' => $row['href'], 'name' => $row['name'],
            'private' => ! in_array($row['area'], self::OPEN_AREAS, true) && ! in_array($row['id'], self::OPEN_PAGES, true)];
    }

    /**
     * The rows of the page registry that have an address, by id. The file is read once for each process.
     *
     * @return array<string, array{id: string, href: string, name: string, area: string}>
     */
    private static function rows(): array
    {
        if (self::$rows !== null) {
            return self::$rows;
        }
        $out = [];
        $path = base_path('resources/js/registry/surfaces.js');
        $lines = is_file($path) ? (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
        foreach ($lines as $line) {
            // One row is one line. A row with no address is a planned page and is left out.
            if (preg_match("/\\{\\s*id:\\s*'([A-Za-z0-9\\-]+)'/", $line, $id) !== 1
                || preg_match("/\\bhref:\\s*'([^']+)'/", $line, $href) !== 1
                || preg_match("/\\barea:\\s*'([a-z\\-]+)'/", $line, $area) !== 1) {
                continue;
            }
            if (! self::allowsAddress($href[1]) || isset($out[$id[1]])) {
                continue;
            }
            $name = preg_match("/\\blabel:\\s*'((?:[^'\\\\]|\\\\.)*)'/u", $line, $label) === 1 ? stripslashes($label[1]) : $id[1];
            $out[$id[1]] = ['id' => $id[1], 'href' => $href[1], 'name' => $name, 'area' => $area[1]];
        }

        return self::$rows = $out;
    }
}
