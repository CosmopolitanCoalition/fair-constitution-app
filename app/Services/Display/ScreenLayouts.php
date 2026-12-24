<?php

namespace App\Services\Display;

use App\Services\Devices\ScreenPages;
use App\Services\Integrations\Integrations;
use App\Services\Node\NodeKits;
use App\Support\DisplaySession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane layouts-undo (W-0734) - the screen layout one person keeps on one display.
 *
 * A layout is a grid of tiles: single, split (side by side), vsplit (top and bottom), three, quad,
 * six and eight. Each tile holds a page of this node, a connected outside service (its own address,
 * for example a monitoring page), the assistant panel, or nothing yet.
 *
 * A layout is offered only when every tile reaches the smallest tile size (a setting) on the screen
 * size the display last reported. A display that reported no size is not refused here: the screen
 * checks again when it draws.
 *
 * Every change (a new layout, a tile filled, a tile closed) keeps the layout before it in a short
 * list (its length is a setting). "Back" returns to the newest entry of that list.
 *
 * Every read and write names the person and the display, so nobody reads another person's layout.
 */
class ScreenLayouts
{
    /** The layouts, with their tile count and their grid of columns and rows. */
    public const LAYOUTS = [
        'single' => ['tiles' => 1, 'cols' => 1, 'rows' => 1],
        'split' => ['tiles' => 2, 'cols' => 2, 'rows' => 1],
        'vsplit' => ['tiles' => 2, 'cols' => 1, 'rows' => 2],
        'three' => ['tiles' => 3, 'cols' => 2, 'rows' => 2],
        'quad' => ['tiles' => 4, 'cols' => 2, 'rows' => 2],
        'six' => ['tiles' => 6, 'cols' => 3, 'rows' => 2],
        'eight' => ['tiles' => 8, 'cols' => 4, 'rows' => 2],
    ];

    /** The plain name of each layout, for a spoken answer. */
    public const NAMES = [
        'single' => 'one screen', 'split' => 'side by side', 'vsplit' => 'top and bottom', 'three' => 'three screens',
        'quad' => 'four screens', 'six' => 'six screens', 'eight' => 'eight screens',
    ];

    /** The layout that holds a number of tiles after one tile closes. */
    private const REFLOW = [1 => 'single', 2 => 'split', 3 => 'three', 4 => 'quad', 5 => 'six', 6 => 'six', 7 => 'eight', 8 => 'eight'];

    /** The tiles page itself. It never opens inside one of its own tiles. */
    public const PAGE = '/display/screens';

    /** The page of the assistant panel. */
    public const ASSISTANT = '/workspace/jarvis';

    /** @var bool|null whether the table exists, read once for each instance */
    private ?bool $ready = null;

    public function __construct(private readonly NodeKits $kits) {}

    public function ready(): bool
    {
        return $this->ready ??= (bool) rescue(fn () => Schema::hasTable('display_layouts'), false, false);
    }

    /**
     * The layout of the person on this display.
     *
     * @return array{layout: string, cols: int, rows: int, tiles: list<array<string, mixed>>, focus: int, viewport: ?array{w: int, h: int}, can_go_back: bool, changed_at: ?string}
     */
    public function state(string $userId, string $displayKey): array
    {
        $row = $this->row($userId, $displayKey);
        $layout = $row !== null && isset(self::LAYOUTS[$row->layout]) ? (string) $row->layout : 'single';
        $tiles = self::fit($row !== null ? json_decode((string) $row->tiles, true) : [], self::LAYOUTS[$layout]['tiles']);
        $history = $row !== null ? (json_decode((string) $row->history, true) ?: []) : [];

        return [
            'layout' => $layout, 'cols' => self::LAYOUTS[$layout]['cols'], 'rows' => self::LAYOUTS[$layout]['rows'],
            'tiles' => $tiles,
            'focus' => max(0, min(count($tiles) - 1, (int) ($row->focus ?? 0))),
            'viewport' => $row !== null && $row->viewport_w && $row->viewport_h ? ['w' => (int) $row->viewport_w, 'h' => (int) $row->viewport_h] : null,
            'can_go_back' => $history !== [],
            'changed_at' => $row !== null && $row->changed_at ? (string) $row->changed_at : null,
        ];
    }

    /** True when the person keeps a layout on this display. */
    public function has(string $userId, string $displayKey): bool
    {
        return $this->row($userId, $displayKey) !== null;
    }

    /** The display key of the layout the person changed last, or null when they keep none. */
    public function latestKey(string $userId): ?string
    {
        if (! $this->ready()) {
            return null;
        }
        $key = DB::table('display_layouts')->where('user_id', $userId)->orderByDesc('updated_at')->limit(1)->value('display_key');

        return $key === null ? null : (string) $key;
    }

    /**
     * The layouts whose every tile reaches the smallest tile size on a screen of this size.
     * With no size, every layout is offered.
     *
     * @return list<string>
     */
    public static function fitting(?int $w, ?int $h): array
    {
        $out = [];
        foreach (self::LAYOUTS as $id => $l) {
            if (self::fits($id, $w, $h)) {
                $out[] = $id;
            }
        }

        return $out;
    }

    public static function fits(string $layout, ?int $w, ?int $h): bool
    {
        if (! isset(self::LAYOUTS[$layout])) {
            return false;
        }
        if (! $w || ! $h) {
            return true;
        }
        [$minW, $minH] = self::tileMin();

        return intdiv($w, self::LAYOUTS[$layout]['cols']) >= $minW && intdiv($h, self::LAYOUTS[$layout]['rows']) >= $minH;
    }

    /** @return array{0: int, 1: int} the smallest tile width and height, in CSS pixels */
    public static function tileMin(): array
    {
        return [max(80, (int) config('display.layout_tile_min_width', 320)), max(60, (int) config('display.layout_tile_min_height', 220))];
    }

    /** Keeps the screen size the display reports. */
    public function setViewport(string $userId, string $displayKey, int $w, int $h): void
    {
        if (! $this->ready()) {
            return;
        }
        $w = max(1, min(20000, $w));
        $h = max(1, min(20000, $h));
        $row = $this->row($userId, $displayKey);
        if ($row === null) {
            $this->write($userId, $displayKey, ['layout' => 'single', 'tiles' => self::fit([], 1), 'focus' => 0], [], false, ['viewport_w' => $w, 'viewport_h' => $h]);

            return;
        }
        if ((int) $row->viewport_w !== $w || (int) $row->viewport_h !== $h) {
            DB::table('display_layouts')->where('id', $row->id)->update(['viewport_w' => $w, 'viewport_h' => $h]);
        }
    }

    /**
     * Changes the layout. Tiles that hold something keep their place; a smaller layout keeps the first ones.
     * Returns a sentence when it cannot be done, else null.
     */
    public function setLayout(string $userId, string $displayKey, string $layout, ?int $w = null, ?int $h = null): ?string
    {
        if (! $this->ready()) {
            return __('This box needs a database update before it can keep screen layouts.');
        }
        if (! isset(self::LAYOUTS[$layout])) {
            return __('I do not know that layout. Try one screen, split, top and bottom, three, four, six or eight screens.');
        }
        if ($w && $h) {
            $this->setViewport($userId, $displayKey, $w, $h);
        }
        $now = $this->state($userId, $displayKey);
        $size = $now['viewport'];
        if (! self::fits($layout, $size['w'] ?? null, $size['h'] ?? null)) {
            return self::tooLarge($layout, $size['w'] ?? null, $size['h'] ?? null);
        }
        if ($now['layout'] === $layout) {
            return null;
        }
        $this->change($userId, $displayKey, $now, ['layout' => $layout, 'tiles' => self::fit($now['tiles'], self::LAYOUTS[$layout]['tiles']), 'focus' => min($now['focus'], self::LAYOUTS[$layout]['tiles'] - 1)]);

        return null;
    }

    /** The plain name of a layout in the language of the reader. */
    public static function name(string $layout): string
    {
        return __(self::NAMES[$layout] ?? $layout);
    }

    /** The sentence for a layout that does not fit, with the layouts that do. */
    public static function tooLarge(string $layout, ?int $w, ?int $h): string
    {
        $fit = array_map(fn ($id) => self::name($id), self::fitting($w, $h));

        return __('The :names layout does not fit this screen. Each part would be too small to read.', ['names' => self::name($layout)]).' '.($fit === [] ? __('This screen is too small for any layout.') : __('This screen fits: :fit.', ['fit' => implode(', ', $fit)]));
    }

    /**
     * Puts a tile in place number $n (counted from 1). Returns a sentence when it cannot be done, else null.
     *
     * @param  array<string, mixed>  $tile
     */
    public function place(string $userId, string $displayKey, int $n, array $tile): ?string
    {
        if (! $this->ready()) {
            return __('This box needs a database update before it can keep screen layouts.');
        }
        $now = $this->state($userId, $displayKey);
        $count = count($now['tiles']);
        if ($n < 1 || $n > $count) {
            return self::outOfRange($count);
        }
        $tiles = $now['tiles'];
        $tiles[$n - 1] = self::cleanTile($tile);
        $this->change($userId, $displayKey, $now, ['layout' => $now['layout'], 'tiles' => $tiles, 'focus' => $n - 1]);

        return null;
    }

    /**
     * Closes tile number $n. The tiles after it move up and the layout becomes the one that holds the rest.
     * On a single screen the tile is emptied. Returns a sentence when it cannot be done, else null.
     */
    public function close(string $userId, string $displayKey, int $n): ?string
    {
        if (! $this->ready()) {
            return __('This box needs a database update before it can keep screen layouts.');
        }
        $now = $this->state($userId, $displayKey);
        $count = count($now['tiles']);
        if ($n < 1 || $n > $count) {
            return self::outOfRange($count);
        }
        $tiles = $now['tiles'];
        array_splice($tiles, $n - 1, 1);
        $left = max(1, $count - 1);
        // From top and bottom, one tile remains: one screen. Every other layout takes the smallest one that holds the rest.
        $layout = self::REFLOW[$left];
        $this->change($userId, $displayKey, $now, ['layout' => $layout, 'tiles' => self::fit($tiles, self::LAYOUTS[$layout]['tiles']), 'focus' => max(0, min($now['focus'] >= $n - 1 ? $now['focus'] - 1 : $now['focus'], self::LAYOUTS[$layout]['tiles'] - 1))]);

        return null;
    }

    /** Moves the focus to tile number $n. Not kept as a layout change. */
    public function focus(string $userId, string $displayKey, int $n): ?string
    {
        if (! $this->ready()) {
            return __('This box needs a database update before it can keep screen layouts.');
        }
        $now = $this->state($userId, $displayKey);
        $count = count($now['tiles']);
        if ($n < 1 || $n > $count) {
            return self::outOfRange($count);
        }
        $row = $this->row($userId, $displayKey);
        if ($row === null) {
            $this->write($userId, $displayKey, ['layout' => $now['layout'], 'tiles' => $now['tiles'], 'focus' => $n - 1], [], false);
        } else {
            DB::table('display_layouts')->where('id', $row->id)->update(['focus' => $n - 1, 'updated_at' => now()]);
        }

        return null;
    }

    /** Returns to the layout before the last change. Returns a sentence when there is none, else null. */
    public function back(string $userId, string $displayKey): ?string
    {
        $row = $this->ready() ? $this->row($userId, $displayKey) : null;
        $history = $row !== null ? (json_decode((string) $row->history, true) ?: []) : [];
        if ($history === []) {
            return __('There is no earlier layout on this display.');
        }
        $prior = array_pop($history);
        $layout = isset(self::LAYOUTS[$prior['layout'] ?? '']) ? (string) $prior['layout'] : 'single';
        $tiles = self::fit($prior['tiles'] ?? [], self::LAYOUTS[$layout]['tiles']);
        $this->write($userId, $displayKey, ['layout' => $layout, 'tiles' => $tiles, 'focus' => max(0, min((int) ($prior['focus'] ?? 0), count($tiles) - 1))], $history, true);

        return null;
    }

    /** Seconds since the last layout change on this display, or null when there was none. */
    public function sinceChange(string $userId, string $displayKey): ?int
    {
        $row = $this->ready() ? $this->row($userId, $displayKey) : null;
        if ($row === null || ! $row->changed_at || (json_decode((string) $row->history, true) ?: []) === []) {
            return null;
        }

        return max(0, now()->getTimestamp() - \Illuminate\Support\Carbon::parse((string) $row->changed_at)->getTimestamp());
    }

    /**
     * The tile for the words a person said: the assistant panel, a connected outside service by its
     * name, or a page of this node. Returns a sentence when nothing matches or the page is not open to them.
     *
     * @return array<string, mixed>|string
     */
    public function resolve(string $userId, string $words, bool $operator = false): array|string
    {
        $w = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9 ]+/', ' ', mb_strtolower($words))));
        $w = trim((string) preg_replace('/^(?:the|my|our) /', '', $w));
        if ($w === '') {
            return __('Tell me what to put on the screen. For example: put the calendar on screen 2.');
        }
        if (in_array($w, ['assistant', 'assistant panel', 'jarvis', 'chat', 'panel', 'the assistant'], true)) {
            return self::assistantTile();
        }
        $connection = $this->connection($userId, $w);
        if ($connection !== null) {
            return $connection;
        }
        $page = ScreenPages::find($w);
        if ($page === null) {
            foreach (app(Launcher::class)->pages() as $p) {
                if ($p['id'] === $w || $p['id'] === preg_replace('/ (page|tab|screen)$/', '', $w)) {
                    $page = ['href' => $p['href'], 'name' => ucfirst($p['id']), 'operator' => false, 'id' => $p['id']];
                    break;
                }
            }
        }
        if ($page === null) {
            return __('I do not know a page or a connected service called ":value".', ['value' => Str::limit($w, 60, '')]);
        }

        return $this->pageTile($page['href'], (string) $page['name'], (bool) ($page['operator'] ?? false), $operator);
    }

    /**
     * The tile for a page by its address, after the same checks the menu makes.
     *
     * @return array<string, mixed>|string
     */
    public function pageTile(string $href, string $label, bool $operatorPage = false, bool $operator = false): array|string
    {
        if (! ScreenPages::allowsAddress($href) || rtrim(strtok($href, '?') ?: '', '/') === self::PAGE) {
            return __('That page cannot open inside a screen tile.');
        }
        if ($this->kits->blocks($href) !== null) {
            return __('I cannot open :label. That part is switched off on this box.', ['label' => $label]);
        }
        if ($operatorPage && ! $operator) {
            return __('The :label page is for the operator of this box.', ['label' => $label]);
        }

        return ['kind' => 'page', 'label' => mb_substr($label, 0, 60), 'href' => $href];
    }

    /** @return array<string, mixed> */
    public static function assistantTile(): array
    {
        return ['kind' => 'assistant', 'label' => __('Assistant'), 'href' => self::ASSISTANT];
    }

    /**
     * What a tile can hold, for the picker on the screens page: the launcher pages, the person's
     * connected outside services, and the assistant panel.
     *
     * @return list<array{key: string, kind: string, label: string, page: ?string}>
     */
    public function choices(string $userId): array
    {
        $out = [['key' => 'assistant', 'kind' => 'assistant', 'label' => __('Assistant'), 'page' => 'assistant']];
        foreach (app(Launcher::class)->pages() as $p) {
            if ($p['href'] !== self::ASSISTANT && $p['href'] !== self::PAGE) {
                $out[] = ['key' => 'page:'.$p['href'], 'kind' => 'page', 'label' => ucfirst($p['id']), 'page' => $p['id']];
            }
        }
        foreach ($this->connections($userId) as $c) {
            $out[] = ['key' => 'connection:'.$c['provider'], 'kind' => 'connection', 'label' => $c['name'], 'page' => null];
        }

        return $out;
    }

    /**
     * The tile for a picker key, or a sentence when the key is not one the person may use.
     *
     * @return array<string, mixed>|string
     */
    public function fromChoice(string $userId, string $key): array|string
    {
        if ($key === 'assistant') {
            return self::assistantTile();
        }
        if (str_starts_with($key, 'page:')) {
            $href = substr($key, 5);
            foreach (app(Launcher::class)->pages() as $p) {
                if ($p['href'] === $href) {
                    return $this->pageTile($href, ucfirst($p['id']));
                }
            }

            return __('That page is not open on this box.');
        }
        if (str_starts_with($key, 'connection:')) {
            foreach ($this->connections($userId) as $c) {
                if ($c['provider'] === substr($key, 11)) {
                    return ['kind' => 'connection', 'label' => $c['name'], 'href' => $c['url']];
                }
            }

            return __('That service is not connected.');
        }
        if ($key === 'empty') {
            return ['kind' => 'empty', 'label' => '', 'href' => null];
        }

        return __('Pick a page, a connected service or the assistant.');
    }

    /** The plain sentence for a tile number outside the layout. */
    public static function outOfRange(int $count): string
    {
        return $count === 1 ? __('This layout has one screen. Say screen 1.') : __('This layout has :count screens. Pick a screen from 1 to :count.', ['count' => $count]);
    }

    /**
     * The tile of a connected outside service named by these words, or null.
     *
     * @return array<string, mixed>|null
     */
    private function connection(string $userId, string $words): ?array
    {
        foreach ($this->connections($userId) as $c) {
            if (in_array($words, $c['names'], true)) {
                return ['kind' => 'connection', 'label' => $c['name'], 'href' => $c['url']];
            }
        }

        return null;
    }

    /**
     * The person's connected outside services that have a web address of their own.
     * The rows are the person's own connections: a short list read by the person's id.
     *
     * @return list<array{provider: string, name: string, url: string, names: list<string>}>
     */
    private function connections(string $userId): array
    {
        $rows = rescue(fn () => DB::table('user_integrations')->where('user_id', $userId)->where('enabled', true)->orderBy('created_at')->limit(100)->get(['provider', 'config'])->all(), [], false);
        $out = [];
        foreach ($rows as $row) {
            $config = json_decode((string) $row->config, true) ?: [];
            $url = is_string($config['base_url'] ?? null) ? trim($config['base_url']) : '';
            if (! preg_match('#^https?://[^\s"<>]{1,300}$#i', $url)) {
                continue;
            }
            $provider = (string) $row->provider;
            $template = Integrations::provider($provider);
            $name = trim((string) ($config['_label'] ?? ($template['name'] ?? $provider)));
            $names = array_values(array_unique(array_filter([
                self::word($name), self::word((string) ($template['name'] ?? '')), self::word(str_replace('_', ' ', Integrations::base($provider))),
            ])));
            $out[] = ['provider' => $provider, 'name' => $name, 'url' => $url, 'names' => $names];
        }

        return $out;
    }

    private static function word(string $s): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9 ]+/', ' ', mb_strtolower($s))));
    }

    /**
     * Writes a new layout and keeps the one before it in the list "back" reads.
     *
     * @param  array<string, mixed>  $now
     * @param  array{layout: string, tiles: list<array<string, mixed>>, focus: int}  $next
     */
    private function change(string $userId, string $displayKey, array $now, array $next): void
    {
        $row = $this->row($userId, $displayKey);
        $history = $row !== null ? (json_decode((string) $row->history, true) ?: []) : [];
        $history[] = ['layout' => $now['layout'], 'tiles' => $now['tiles'], 'focus' => $now['focus']];
        $keep = max(1, min(50, (int) config('display.layout_history', 10)));
        $this->write($userId, $displayKey, $next, array_slice($history, -$keep), true);
    }

    /**
     * @param  array{layout: string, tiles: list<array<string, mixed>>, focus: int}  $state
     * @param  list<array<string, mixed>>  $history
     * @param  array<string, mixed>  $extra
     */
    private function write(string $userId, string $displayKey, array $state, array $history, bool $changed, array $extra = []): void
    {
        $set = [
            'layout' => $state['layout'], 'tiles' => json_encode(array_values($state['tiles'])), 'focus' => $state['focus'],
            'history' => json_encode(array_values($history)), 'updated_at' => now(),
        ] + ($changed ? ['changed_at' => now()] : []) + $extra;
        $row = $this->row($userId, $displayKey);
        if ($row === null) {
            DB::table('display_layouts')->insert($set + ['id' => (string) Str::uuid(), 'user_id' => $userId, 'display_key' => $displayKey, 'created_at' => now()]);
        } else {
            DB::table('display_layouts')->where('id', $row->id)->update($set);
        }
    }

    private function row(string $userId, string $displayKey): ?object
    {
        if (! $this->ready()) {
            return null;
        }

        return DB::table('display_layouts')->where('user_id', $userId)->where('display_key', $displayKey)->first();
    }

    /**
     * Exactly $count tiles: the given ones that are real, then empty tiles.
     *
     * @return list<array<string, mixed>>
     */
    private static function fit(mixed $tiles, int $count): array
    {
        $out = [];
        foreach (is_array($tiles) ? $tiles : [] as $tile) {
            if (count($out) >= $count) {
                break;
            }
            $out[] = self::cleanTile(is_array($tile) ? $tile : []);
        }
        while (count($out) < $count) {
            $out[] = ['kind' => 'empty', 'label' => '', 'href' => null];
        }

        return $out;
    }

    /**
     * A tile with only the fields a tile has. A page tile keeps a path on this node; an outside
     * service keeps a web address; anything else becomes an empty tile.
     *
     * @param  array<string, mixed>  $tile
     * @return array{kind: string, label: string, href: ?string}
     */
    private static function cleanTile(array $tile): array
    {
        $kind = (string) ($tile['kind'] ?? 'empty');
        $href = is_string($tile['href'] ?? null) ? $tile['href'] : '';
        $label = mb_substr(trim((string) ($tile['label'] ?? '')), 0, 60);
        $ok = match ($kind) {
            'page' => ScreenPages::allowsAddress($href),
            'assistant' => true,
            'connection' => preg_match('#^https?://[^\s"<>]{1,300}$#i', $href) === 1,
            default => false,
        };
        if (! $ok) {
            return ['kind' => 'empty', 'label' => '', 'href' => null];
        }

        return ['kind' => $kind, 'label' => $label, 'href' => $kind === 'assistant' ? self::ASSISTANT : $href];
    }

    /**
     * The display key of a request. Lane voice-join: DisplayKey is the one owner, so the voice loop,
     * the typed assistant and the kiosk browser name the same display the same way.
     */
    public static function keyFor(\Illuminate\Http\Request $request): string
    {
        return DisplayKey::of($request);
    }
}
