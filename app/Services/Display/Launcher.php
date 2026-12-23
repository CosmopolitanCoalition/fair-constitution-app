<?php

namespace App\Services\Display;

use App\Services\Assistant\ToolCatalog;
use App\Services\Node\NodeKits;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * W-0555 - the app launcher of a display: the pages and the assistant tools a person may use now.
 *
 * Nothing here decides by itself that a page is on. A page is shown when this node has a route
 * for it and no node kit that is switched off owns its path (NodeKits). A tool is shown when the
 * tool catalog says it is on for this turn (ToolCatalog): built, its kit on, and not switched off
 * by the node, the household of the display or the person.
 *
 * A guest display gets the guest page and the tools a guest may use. Nothing else.
 */
class Launcher
{
    /**
     * The pages a launcher may offer, by group. Each one still passes the route check and the kit
     * check at the moment of reading. "toolkit" names the assistant toolkit the page belongs with.
     */
    private const PAGES = [
        ['id' => 'home', 'path' => '/workspace', 'group' => 'home', 'glyph' => '⌂'],
        ['id' => 'questions', 'path' => '/workspace/questions', 'group' => 'home', 'glyph' => '?'],
        ['id' => 'assistant', 'path' => '/workspace/jarvis', 'group' => 'talk', 'glyph' => '✦'],
        ['id' => 'voice', 'path' => '/workspace/voice', 'group' => 'talk', 'glyph' => '●'],
        ['id' => 'phone', 'path' => '/workspace/phone', 'group' => 'talk', 'glyph' => '☎', 'toolkit' => 'phone'],
        ['id' => 'texts', 'path' => '/workspace/texts', 'group' => 'talk', 'glyph' => '✉'],
        ['id' => 'inbox', 'path' => '/workspace/inbox', 'group' => 'talk', 'glyph' => '✉', 'toolkit' => 'mail'],
        ['id' => 'contacts', 'path' => '/workspace/contacts', 'group' => 'talk', 'glyph' => '☺', 'toolkit' => 'people'],
        ['id' => 'calendar', 'path' => '/workspace/calendar', 'group' => 'plan', 'glyph' => '▦', 'toolkit' => 'calendar'],
        ['id' => 'tasks', 'path' => '/workspace/tasks', 'group' => 'plan', 'glyph' => '✓', 'toolkit' => 'tasks'],
        ['id' => 'notes', 'path' => '/workspace/notes', 'group' => 'plan', 'glyph' => '✎', 'toolkit' => 'notes'],
        ['id' => 'media', 'path' => '/workspace/media', 'group' => 'media', 'glyph' => '▶', 'toolkit' => 'media'],
        ['id' => 'household', 'path' => '/household', 'group' => 'people', 'glyph' => '⌂'],
        ['id' => 'organizations', 'path' => '/organizations', 'group' => 'people', 'glyph' => '▣', 'toolkit' => 'organizations'],
        ['id' => 'communities', 'path' => '/civic', 'group' => 'people', 'glyph' => '◎'],
        ['id' => 'devices', 'path' => '/workspace/devices', 'group' => 'system', 'glyph' => '◐'],
        ['id' => 'health', 'path' => '/node/health', 'group' => 'system', 'glyph' => '◔', 'toolkit' => 'node'],
        ['id' => 'services', 'path' => '/connections/services', 'group' => 'system', 'glyph' => '⚙'],
        ['id' => 'settings', 'path' => '/settings', 'group' => 'system', 'glyph' => '⚙'],
        ['id' => 'display', 'path' => '/workspace?part=display', 'group' => 'system', 'glyph' => '▤'],
        // Lane layouts-undo (W-0734): the screens page, with its layouts of tiles.
        ['id' => 'screens', 'path' => '/display/screens', 'group' => 'system', 'glyph' => '▦'],
        // Lane voice-join: the Machines and network page and the display box page, with the words that open them by voice.
        ['id' => 'machines', 'path' => '/machines', 'group' => 'system', 'glyph' => '▤', 'toolkit' => 'network',
            'spoken' => ['machines', 'machines and network', 'machine and network', 'machines and networks', 'network page', 'monitoring', 'network map', 'map of the network', 'network topology', 'topology']],
        ['id' => 'box', 'path' => '/display/box', 'group' => 'system', 'glyph' => '⏏',
            'spoken' => ['display box', 'box', 'the box', 'box settings', 'display box settings']],
    ];

    /** @var array<string, bool> route answers of this request, by path */
    private array $routed = [];

    public function __construct(private readonly NodeKits $kits, private readonly ToolCatalog $tools) {}

    /**
     * The launcher of a signed-in person. $householdId is the household of the shared display,
     * or null on the person's own device: the household's tool switches apply on its display only.
     *
     * @return array{pages: list<array<string, mixed>>, tools: list<array<string, mixed>>}
     */
    public function forPerson(string $userId, ?string $householdId = null): array
    {
        $pages = $this->pages();
        $byToolkit = [];
        foreach ($pages as $p) {
            if ($p['toolkit'] !== null) {
                $byToolkit[$p['toolkit']] ??= $p['href'];
            }
        }
        // A tool with no page of its own opens the assistant page, where the person asks for it.
        $ask = collect($pages)->firstWhere('id', 'assistant')['href'] ?? null;

        return ['pages' => $pages, 'tools' => $this->toolTiles($this->tools->forTurn($userId, $householdId), $byToolkit, $ask)];
    }

    /**
     * The launcher of a display a guest uses: the guest page, and the tools a guest may use to read.
     *
     * @return array{pages: list<array<string, mixed>>, tools: list<array<string, mixed>>}
     */
    public function forGuest(string $householdId): array
    {
        $guest = ['id' => 'guest', 'href' => '/display/guest', 'group' => 'home', 'glyph' => '⌂', 'kit' => 'individual', 'toolkit' => null];

        return [
            'pages' => $this->hasRoute('/display/guest') ? [$guest] : [],
            'tools' => $this->toolTiles($this->tools->forTurn(null, $householdId), [], '/display/guest'),
        ];
    }

    /**
     * The pages that are on right now.
     *
     * @return list<array{id: string, href: string, group: string, glyph: string, kit: string, toolkit: ?string}>
     */
    public function pages(): array
    {
        $out = [];
        foreach (self::PAGES as $p) {
            if ($this->kits->blocks($p['path']) !== null || ! $this->hasRoute($p['path'])) {
                continue;
            }
            $out[] = ['id' => $p['id'], 'href' => $p['path'], 'group' => $p['group'], 'glyph' => $p['glyph'],
                'kit' => NodeKits::kitForPath($p['path']) ?? 'individual', 'toolkit' => $p['toolkit'] ?? null];
        }

        return $out;
    }

    /**
     * Lane voice-join: the address of a launcher page named by spoken words ("machines and network",
     * "display box"), or null. Only a page that is on now is found.
     */
    public function spoken(string $words): ?string
    {
        $w = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9 ]+/', ' ', mb_strtolower($words))));
        $w = trim((string) preg_replace('/^(?:the|my|our) /', '', $w));
        if ($w === '') {
            return null;
        }
        foreach (self::PAGES as $p) {
            if (in_array($w, $p['spoken'] ?? [], true)) {
                return in_array($p['path'], array_column($this->pages(), 'href'), true) ? $p['path'] : null;
            }
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $tools  tools that are on for the turn
     * @param  array<string, string>  $byToolkit  the page of each toolkit that has one
     * @return list<array<string, mixed>>
     */
    private function toolTiles(array $tools, array $byToolkit, ?string $fallback): array
    {
        $out = [];
        foreach ($tools as $t) {
            $out[] = [
                'id' => (string) $t['id'], 'name' => (string) $t['name'], 'does' => (string) $t['does'],
                'toolkit' => (string) $t['toolkit'], 'kit' => (string) $t['kit'],
                'needs_approval' => (bool) $t['needs_approval'],
                'phrase' => (string) ($t['phrases'][0] ?? ''),
                'href' => $byToolkit[$t['toolkit']] ?? $fallback,
            ];
        }

        return $out;
    }

    /** True when this node answers a page request for the path. */
    private function hasRoute(string $path): bool
    {
        if (! isset($this->routed[$path])) {
            try {
                Route::getRoutes()->match(Request::create($path, 'GET'));
                $this->routed[$path] = true;
            } catch (\Throwable) {
                $this->routed[$path] = false;
            }
        }

        return $this->routed[$path];
    }
}
