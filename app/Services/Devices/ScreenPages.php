<?php

namespace App\Services\Devices;

/**
 * W-0591 - the pages a screen can be asked to open.
 *
 * The pages come from the page registry (resources/js/registry/surfaces.js). A build step
 * (node scripts/registry/build_page_list.mjs) writes a copy of every row to
 * resources/registry/pages.json, with the kit of each page and the names a person can say for it
 * (W-0597). This class reads that copy. tests/js/pageList.test.mjs fails when the copy is stale.
 * A box with no copy reads the rows of the registry file as text, and knows fewer spoken names.
 * A person names a page by a common spoken word, by its registry id, or by one of its spoken names.
 *
 * Each page is marked private or not. A private page shows a person's own items. A page of the
 * public record, the rooms, the help pages and the display pages is not private.
 */
class ScreenPages
{
    /**
     * The words of the list page_words: the registry id each one means, and the address to use when
     * the registry file cannot be read. Another language gives its own words for the same keys. tests/js/screenActs.test.mjs holds each pair to the registry.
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
        'music' => ['workspace-music', '/workspace/music'],
        'questions' => ['workspace-questions', '/workspace/questions'],
        'routines' => ['workspace-routines', '/workspace/routines'],
        'posts' => ['posts', '/posts'],
        'household' => ['household', '/household'],
        'settings' => ['settings-home', '/settings'],
        'display home' => ['display-home', '/workspace?part=display'],
    ];

    /** The areas of the registry whose pages show no person's own items. */
    private const OPEN_AREAS = ['screens', 'rooms', 'elections', 'chamber', 'executive', 'courts', 'places', 'market', 'help', 'records'];

    /** Pages outside those areas that also show no person's own items. The media page lists the media folder. */
    private const OPEN_PAGES = ['workspace-media'];

    /** An address a screen may be sent to: a path on this node, with no record id to fill in. Two slashes at the start name another host and are refused. */
    private const ADDRESS = '#^/(?!/)[A-Za-z0-9/_\-.?=&%]{0,190}$#';

    /** @var array<string, array{id: string, href: string, name: string, area: string, kit: string, operator: bool, sandbox: bool, spoken: list<string>}>|null the registry rows, by id */
    private static ?array $rows = null;

    /** @var array<string, string>|null the id of the page each spoken name means */
    private static ?array $names = null;

    /**
     * The page a person named, or null when no page has that id, name or spoken word.
     * A page of a test world is known only on a test world.
     *
     * @return array{id: string, href: string, name: string, private: bool, kit: string, operator: bool}|null
     */
    public static function find(string $said): ?array
    {
        $rows = self::rows();
        $word = self::normalize($said);
        // An address is never a name. Only a name or an id of the registry finds a page.
        if ($word === '' || preg_match('#[/\\\\:]#', $said) === 1) {
            return null;
        }
        // A spoken word comes first: "home" means the person's own start page.
        $meant = \App\Services\Assistant\Voice\CommandWords::current()->value('page_words', $word) ?? $word;
        if (isset(self::SPOKEN[$meant])) {
            [$id, $href] = self::SPOKEN[$meant];

            return self::page($rows[$id] ?? ['id' => $id, 'href' => $href, 'name' => ucfirst($word), 'area' => 'workspace']);
        }
        // Then a registry id, as it was given or in lower case.
        foreach ([trim($said), $word] as $id) {
            if (isset($rows[$id])) {
                return self::known($rows[$id]);
            }
        }
        // Then a spoken name from the copy of the registry: a common word ("to-do"), the name of the page or the words of its id.
        $id = self::names()[$word] ?? null;
        if ($id !== null && isset($rows[$id])) {
            return self::known($rows[$id]);
        }
        // The name of the page in the registry, for a box that has no copy with spoken names.
        foreach ($rows as $row) {
            if (self::normalize($row['name']) === $word) {
                return self::known($row);
            }
        }

        return null;
    }

    /**
     * Work row W-0930: the pages whose name, or one of whose spoken names, holds every word of the
     * search. A page whose name is the words comes first, then a name that starts with them, then
     * the rest, each group by name. A page of a test world is found only on a test world.
     *
     * @return list<array{id: string, href: string, name: string, private: bool, kit: string, operator: bool}>
     */
    public static function matching(string $said, int $limit = 8): array
    {
        $words = array_values(array_filter(explode(' ', self::normalize($said)), fn ($w) => $w !== ''));
        if ($words === [] || preg_match('#[/\\\\:]#', $said) === 1) {
            return [];
        }
        $whole = implode(' ', $words);
        $found = [];
        foreach (self::rows() as $row) {
            $name = self::normalize($row['name']);
            $texts = array_merge([$name], $row['spoken']);
            $best = null;
            foreach ($texts as $text) {
                foreach ($words as $w) {
                    if (! str_contains($text, $w)) {
                        continue 2;
                    }
                }
                $rank = $text === $whole ? 0 : (str_starts_with($text, $whole) ? 1 : 2);
                $best = $best === null ? $rank : min($best, $rank);
            }
            if ($best !== null && ($page = self::known($row)) !== null) {
                $found[] = [$best, $name, $page];
            }
        }
        usort($found, fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return array_map(fn ($f) => $f[2], array_slice($found, 0, max(1, $limit)));
    }

    /** True when the copy of the page registry was read. False on a box that reads the registry file as text. */
    public static function fromCopy(): bool
    {
        self::rows();

        return self::$names !== null && self::$names !== [];
    }

    /** Drops the rows that were read, so the next call reads the files again. For tests. */
    public static function forget(): void
    {
        self::$rows = null;
        self::$names = null;
    }

    /** A few words a person can say, for the answer to an unknown page. */
    public static function examples(): string
    {
        return __('calendar, tasks, notes, messages, home or media');
    }

    /** True when the address is one a screen may be sent to. */
    public static function allowsAddress(string $href): bool
    {
        return preg_match(self::ADDRESS, $href) === 1;
    }

    /** What a person said, in lower case, without "my", "the" and the word "page". */
    public static function normalize(string $said): string
    {
        $s = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^\p{L}\p{M}\p{N}\- ]+/u', ' ', mb_strtolower(\App\Services\Flows\Spoken\SpokenScript::letters($said)))));
        // The names of the registry are English, so their small words come off in every language.
        $lex = \App\Services\Assistant\Voice\CommandWords::current();
        foreach ($lex->locale === 'en' ? [$lex] : [$lex, \App\Services\Assistant\Voice\CommandWords::for('en')] as $of) {
            $s = $of->withoutTail('page_noun', $of->withoutLead('page_article', $s));
        }

        return $s;
    }

    /**
     * What the tool needs to know about one page. `kit` is the node kit of the page in the
     * registry. `operator` is true when the menus show the page to a node operator only.
     *
     * @param  array<string, mixed>  $row
     * @return array{id: string, href: string, name: string, private: bool, kit: string, operator: bool}
     */
    private static function page(array $row): array
    {
        return ['id' => $row['id'], 'href' => $row['href'], 'name' => $row['name'],
            'private' => ! in_array($row['area'], self::OPEN_AREAS, true) && ! in_array($row['id'], self::OPEN_PAGES, true),
            'kit' => (string) ($row['kit'] ?? 'individual'), 'operator' => (bool) ($row['operator'] ?? false)];
    }

    /**
     * A page found by its id or by a name. A page that exists only on a test world is not known on any other node.
     *
     * @param  array<string, mixed>  $row
     * @return array{id: string, href: string, name: string, private: bool, kit: string, operator: bool}|null
     */
    private static function known(array $row): ?array
    {
        if (($row['sandbox'] ?? false) && ! \App\Http\Middleware\DevToolsEnabled::allowed()) {
            return null;
        }

        return self::page($row);
    }

    /**
     * The id of the page each spoken name means. A name belongs to one page: the build step decides.
     *
     * @return array<string, string>
     */
    private static function names(): array
    {
        self::rows();

        return self::$names ?? [];
    }

    /**
     * The rows of the page registry that have an address, by id. The files are read once for each process.
     *
     * @return array<string, array{id: string, href: string, name: string, area: string, kit: string, operator: bool, sandbox: bool, spoken: list<string>}>
     */
    private static function rows(): array
    {
        if (self::$rows !== null) {
            return self::$rows;
        }
        $out = [];
        $names = [];
        // The copy the build step wrote. It holds every page with its kit and its spoken names.
        $copy = resource_path('registry/pages.json');
        $list = is_file($copy) ? json_decode((string) file_get_contents($copy), true) : null;
        foreach (is_array($list) && is_array($list['pages'] ?? null) ? $list['pages'] : [] as $row) {
            $id = is_array($row) && is_string($row['id'] ?? null) ? $row['id'] : '';
            $href = is_array($row) && is_string($row['href'] ?? null) ? $row['href'] : '';
            if (preg_match('/^[A-Za-z0-9\-]{1,80}$/', $id) !== 1 || ! self::allowsAddress($href) || isset($out[$id])) {
                continue;
            }
            $spoken = array_values(array_filter(is_array($row['spoken'] ?? null) ? $row['spoken'] : [], 'is_string'));
            $out[$id] = ['id' => $id, 'href' => $href, 'name' => is_string($row['label'] ?? null) && $row['label'] !== '' ? $row['label'] : $id,
                'area' => is_string($row['area'] ?? null) ? $row['area'] : 'workspace', 'kit' => is_string($row['kit'] ?? null) ? $row['kit'] : 'individual',
                'operator' => ($row['operator'] ?? false) === true, 'sandbox' => ($row['sandbox'] ?? false) === true, 'spoken' => $spoken];
            foreach ($spoken as $name) {
                // The first page that holds a name keeps it.
                $names[$name] ??= $id;
            }
        }
        if ($out !== []) {
            self::$names = $names;

            return self::$rows = $out;
        }

        // No copy on this box. The registry keeps each row on one line with id before href, so the rows are read as text.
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
            $out[$id[1]] = ['id' => $id[1], 'href' => $href[1], 'name' => $name, 'area' => $area[1],
                // The text of a row does not say its kit. The address decides, as it does for the route check.
                'kit' => \App\Services\Node\NodeKits::kitForPath($href[1]) ?? 'individual',
                'operator' => str_starts_with($href[1], '/operator'), 'sandbox' => preg_match('/\\bsandbox:\\s*true\\b/', $line) === 1, 'spoken' => []];
        }
        self::$names = [];

        return self::$rows = $out;
    }
}
