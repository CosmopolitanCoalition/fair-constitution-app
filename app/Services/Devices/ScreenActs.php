<?php

namespace App\Services\Devices;

use App\Http\Middleware\ScopeSharedDisplay;
use App\Services\Assistant\VoiceCommands;
use App\Services\Household\Households;
use App\Services\Node\NodeKits;
use App\Support\DisplaySession;
use App\Support\ReaderLanguage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0591 - send to screen. The assistant tool "show a page on a screen" files one next act for a
 * screen, and the screen reads it once.
 *
 * With no screen named, the screen that asked opens the page. The act is kept for that browser
 * session only. A request with no browser session (a voice device, a queued turn) goes to the
 * person's room display through the screen command the display already follows.
 *
 * With a screen named, the act goes to one paired screen. A person can name their own paired
 * screens and the paired screens of the members of their household. The screen must be online:
 * it was seen on its poll in the last minute and a half.
 *
 * What is kept: the person who asked, the screen, the id of a page of the page registry and its
 * address, for one minute. No words the person said are kept. The screen takes an act by deleting
 * its row, so an act runs once and leaves nothing behind.
 *
 * Privacy rules:
 *  - A private page opens on a screen only while the person who asked is signed in on that screen.
 *  - A screen in guest mode, or a locked screen, opens nothing.
 *  - A screen of another household cannot be named.
 *
 * W-0597 - the pages are the whole page registry, and the tool answers as the menu does:
 *  - A page of a kit that is off on this node is not opened. The tool says that part is switched off.
 *  - A page the menus show to a node operator only opens for a node operator only.
 *  - A role never hides a page. A page whose actions need a role the person does not hold still opens.
 *  - A guest on a shared display opens only the pages a guest may read (guestAnswer).
 */
class ScreenActs
{
    /** The id of the assistant tool. */
    public const TOOL = 'show_page';

    /** Seconds an act waits for its screen. */
    public const SECONDS = 60;

    /** A screen is online when its poll was seen within this many seconds. */
    public const ONLINE_SECONDS = 90;

    /** Work row W-0930: the id of the search page in the page registry. */
    public const SEARCH_PAGE = 'search';

    /** Work row W-0923: the kinds of act a phone sends as a remote. A page is opened by the kind "navigate". */
    public const REMOTE_KINDS = ['key', 'text'];

    /** Work row W-0923: the keys of the remote. The screen runs each through the TV input layer. */
    public const REMOTE_KEYS = ['up', 'down', 'left', 'right', 'enter', 'back', 'delete'];

    /** The most characters one text act holds. */
    public const REMOTE_TEXT_MAX = 200;

    /** The most remote acts that wait for one screen, and the seconds they wait. */
    public const REMOTE_QUEUE = 30;

    public const REMOTE_SECONDS = 20;

    /** The session value that names one browser session as a screen. It holds no personal data. */
    public const SESSION_KEY = 'sts_screen';

    /** Words that mean the screen the person asks from. */
    private const HERE = 'screen_here';

    /** Words that mean a kind of screen and not its name. The kind "any" means every paired screen. */
    private const KIND_WORDS = 'screen_kinds';

    /** Pages whose words a guest assistant answers by reading what the household shares. */
    private const GUEST_READ_ANSWERS = ['workspace-tasks', 'workspace-calendar', 'workspace-notes'];

    /** @var array<string, bool> whether a table exists, read once for each instance */
    private array $tables = [];

    public function __construct(private readonly Households $households, private readonly NodeKits $kits) {}

    /**
     * The tool: open a page on the asking screen, or on a named screen.
     * $args holds "page" and, for a named screen, "device". Both are plain words.
     *
     * @param  array<string, mixed>  $args
     * @return array{text: string, data: array<string, mixed>}
     */
    public function show(string $userId, array $args, ?Request $request = null): array
    {
        $said = is_scalar($args['page'] ?? null) ? trim((string) $args['page']) : '';
        if ($said === '') {
            return self::refuse(__('Tell me which page to open. For example: show my calendar.'), 'no-page');
        }
        $page = ScreenPages::find($said);
        // Work row W-0930: the search page opens with the words the person searches for.
        $query = is_scalar($args['query'] ?? null) ? mb_substr(trim((string) $args['query']), 0, 80) : '';
        if ($page !== null && $page['id'] === self::SEARCH_PAGE && $query !== '') {
            // The address fits the column of the act (200 characters). Long words are cut.
            while (strlen($page['href'].'?q='.rawurlencode($query)) > 190) {
                $query = mb_substr($query, 0, -1);
            }
            $page['href'] .= '?q='.rawurlencode($query);
            $page['name'] = __('the search for :query', ['query' => $query]);
            // The address holds the words of the person. Only the person signed in on a screen gets it, and the act ends in a minute.
            $page['private'] = true;
        }
        if ($page === null && ($item = NamedItems::find($said, $userId)) !== null) {
            // Work row W-0913: the words name an item of the public record (a bill, a case, an election, an organization, a community).
            if (isset($item['many'])) {
                return self::refuse(__('More than one fits: :many. Say the full name of one.', ['many' => Str::limit(ReaderLanguage::list($item['many']), 300, '')]), 'many-items');
            }
            if (! isset($item['page'])) {
                return self::refuse(__('I found no :none with that name.', ['none' => $item['none']]), 'unknown-item');
            }
            $page = $item['page'];
        }
        if ($page === null) {
            return self::refuse(__('I do not know a page called ":value". Try :value_2.', ['value' => Str::limit(ScreenPages::normalize($said) ?: $said, 60, ''), 'value_2' => ScreenPages::examples()]), 'unknown-page');
        }
        // The kit state is read the way the menu and the route check read it: by the address of the page.
        if ($this->kits->blocks($page['href']) !== null) {
            return self::refuse(__('I cannot open :name. That part is switched off on this box.', ['name' => $page['name']]), 'page-off');
        }
        $request ??= request();
        // A page for the node operator opens for the node operator. A role is not asked for any other page.
        if ($page['operator'] && ! $this->isOperator($userId, $request)) {
            return self::refuse(__('The :name page is for the operator of this box.', ['name' => $page['name']]), 'operator-only');
        }
        if (! $this->has('screen_acts')) {
            return self::refuse(__('This box needs a database update before a page can be sent to a screen.'), 'not-ready');
        }
        $device = is_scalar($args['device'] ?? null) ? self::deviceWord((string) $args['device']) : '';

        return $device === '' || \App\Services\Assistant\Voice\CommandWords::current()->isEither(self::HERE, $device)
            ? $this->here($userId, $page, $request)
            : $this->onDevice($userId, $page, $device);
    }

    /**
     * The answer for a guest on a shared display, or null when the words are not for this tool.
     * A guest has no account, so nothing is filed and nothing the guest said is kept.
     *
     * A page a guest may read opens: the answer carries the act and the display runs it.
     * The tasks, calendar and notes words keep the read answer the guest assistant gives.
     * Every other page is refused.
     *
     * @return array{text: string, mode: string, tool: string, denied: ?string, screen_act?: array{n: string, kind: string, href: string, page: string}}|null
     */
    public function guestAnswer(string $said): ?array
    {
        $norm = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[^\p{L}\p{M}\p{N}\s]/u', ' ', mb_strtolower($said))));
        $words = self::words($norm);
        $page = isset($words['page']) && ! isset($words['device']) ? ScreenPages::find($words['page']) : null;
        if ($page === null || in_array($page['id'], self::GUEST_READ_ANSWERS, true)) {
            return null;
        }
        if (! ScopeSharedDisplay::guestReads($page['href'])) {
            return ['text' => __('Guest mode shows only what the household shares. A guest cannot open the :name page.', ['name' => $page['name']]), 'mode' => 'router', 'tool' => self::TOOL, 'denied' => 'guest-page'];
        }

        return ['text' => __('Opening :name.', ['name' => $page['name']]), 'mode' => 'router', 'tool' => self::TOOL, 'denied' => null,
            'screen_act' => ['n' => (string) Str::uuid(), 'kind' => 'navigate', 'href' => $page['href'], 'page' => $page['id']]];
    }

    /**
     * The tool arguments in what a person typed, for the phrase router. The words are already in
     * lower case with no punctuation. "show my calendar on the tv" gives the page and the screen.
     *
     * @return array{page?: string, device?: string}
     */
    public static function words(string $norm): array
    {
        // Work row W-0930: "search for housing" opens the search page of the frame with those words.
        if (($query = self::searchWords($norm)) !== null) {
            return ['page' => self::SEARCH_PAGE, 'query' => $query];
        }
        $lex = \App\Services\Assistant\Voice\CommandWords::current();
        $rest = $lex->match('page_open', $norm, anywhere: true)['name'] ?? null;
        if ($rest === null) {
            return [];
        }
        $s = $lex->match('page_on_device', $rest);

        return $s === null ? ['page' => $rest] : ['page' => $s['name'], 'device' => $s['device']];
    }

    /**
     * Work row W-0930: the words a person searches for, or null when the words are not "search for ...".
     * The words are already in lower case with no punctuation.
     */
    public static function searchWords(string $norm): ?string
    {
        $query = mb_substr(\App\Services\Assistant\Voice\CommandWords::current()->match('page_search', trim($norm))['name'] ?? '', 0, 80);

        return mb_strlen($query) >= 2 ? $query : null;
    }

    /**
     * The next act for the screen that makes this request, or null. The act is taken: it is given
     * once. The same call marks a paired screen as online.
     *
     * @return array{n: string, kind: string, href: string, page: string}|null
     */
    public function next(Request $request): ?array
    {
        if (! $request->hasSession() || $request->user() === null) {
            return null;
        }
        $userId = (string) $request->user()->getAuthIdentifier();
        $mode = DisplaySession::mode($request);
        $deviceId = $this->deviceOf($request);
        if ($deviceId !== null) {
            // Nobody is signed in on a screen that a guest uses or a lock holds.
            Cache::put('sts:seen:'.$deviceId, ['at' => now()->getTimestamp(), 'who' => $mode === null ? self::who($userId) : ''], 120);
        }
        if ($mode !== null) {
            return null;
        }
        $screenKey = (string) $request->session()->get(self::SESSION_KEY, '');
        $screenKey = self::validKey($screenKey) ? $screenKey : '';
        // A mark in the cache says an act waits. With no mark the database is not asked.
        $waiting = ($deviceId !== null && Cache::has('sts:flag:d:'.$deviceId)) || ($screenKey !== '' && Cache::has('sts:flag:s:'.$screenKey));
        if (! $waiting || ! $this->has('screen_acts')) {
            return null;
        }
        $rows = DB::table('screen_acts')->where('expires_at', '>', now())
            ->where(function ($w) use ($deviceId, $screenKey, $userId) {
                if ($deviceId !== null) {
                    $w->where('device_id', $deviceId);
                }
                if ($screenKey !== '') {
                    $w->orWhere(fn ($o) => $o->whereNull('device_id')->where('user_id', $userId)->where('screen_key', $screenKey));
                }
            })->orderBy('created_at')->limit(5)->get(['id', 'user_id', 'device_id', 'page_id', 'href', 'private']);
        foreach ($rows as $row) {
            if ($row->device_id !== null && (string) $row->user_id !== $userId) {
                // Another member of the household asked. A private page waits for that person's own sign-in.
                if ((bool) $row->private) {
                    continue;
                }
                // The person who asked must still be allowed to name this screen.
                if (! in_array($deviceId, array_column($this->screens((string) $row->user_id), 'id'), true)) {
                    DB::table('screen_acts')->where('id', $row->id)->delete();

                    continue;
                }
            }
            // Deleting the row is the take. Only one request deletes it, so the act runs once.
            if (ScreenPages::allowsAddress((string) $row->href) && DB::table('screen_acts')->where('id', $row->id)->where('expires_at', '>', now())->delete() === 1) {
                return ['n' => (string) $row->id, 'kind' => 'navigate', 'href' => (string) $row->href, 'page' => (string) $row->page_id];
            }
        }

        return null;
    }

    /**
     * Work row W-0923: the phone as a remote and a keyboard for a television. One act is a key or
     * typed text for ONE paired screen of the person who sends it. The checks:
     *  - the screen is the person's own paired screen (a screen of another member of the household is refused);
     *  - the screen is online;
     *  - the same person is signed in on it. A screen in guest mode, or a locked screen, takes nothing.
     *
     * The acts wait in the cache, in order, for REMOTE_SECONDS at most. Typed text is never written
     * to the database or to a log. The screen takes them on the poll of its overlay and runs them
     * through the TV input layer (lib/tvInput.js).
     *
     * @return array{text: string, data: array<string, mixed>}
     */
    public function remote(string $userId, string $deviceId, string $kind, string $value): array
    {
        if (! in_array($kind, self::REMOTE_KINDS, true)) {
            return self::refuse(__('A remote sends a key or text.'), 'unknown-kind');
        }
        if ($kind === 'key' && ! in_array($value, self::REMOTE_KEYS, true)) {
            return self::refuse(__('The screen does not know that key.'), 'unknown-key');
        }
        if ($kind === 'text' && ($value === '' || mb_strlen($value) > self::REMOTE_TEXT_MAX || preg_match('/[\x00-\x08\x0B-\x1F\x7F]/', $value) === 1)) {
            return self::refuse(trans_choice('{1} Type up to :remote_text_max character.|[2,*] Type up to :remote_text_max characters.', self::REMOTE_TEXT_MAX, ['remote_text_max' => self::REMOTE_TEXT_MAX]), 'bad-text');
        }
        $screen = null;
        foreach ($this->screens($userId) as $s) {
            if ($s['id'] === $deviceId && $s['own']) {
                $screen = $s;
            }
        }
        if ($screen === null) {
            return self::refuse(__('That screen is not one of yours.'), 'unknown-device');
        }
        $seen = Cache::get('sts:seen:'.$deviceId);
        if (! self::fresh($seen)) {
            return self::refuse(__(':name is not online. Turn it on and try again.', ['name' => $screen['name']]), 'device-offline');
        }
        if ((string) ($seen['who'] ?? '') !== self::who($userId)) {
            return self::refuse(__('Sign in on :name first. The remote works on a screen where you are signed in.', ['name' => $screen['name']]), 'needs-sign-in');
        }
        $act = ['n' => (string) Str::uuid(), 'kind' => $kind, 'who' => self::who($userId), 'at' => now()->getTimestamp()] + ($kind === 'key' ? ['key' => $value] : ['text' => $value]);
        Cache::lock('sts:remote-lock:'.$deviceId, 5)->block(3, function () use ($deviceId, $act) {
            $queue = self::waitingRemote(Cache::get('sts:remote:'.$deviceId));
            $queue[] = $act;
            // A screen that takes nothing does not grow the list: the oldest acts go.
            Cache::put('sts:remote:'.$deviceId, array_slice($queue, -self::REMOTE_QUEUE), self::REMOTE_SECONDS);
        });

        return ['text' => __('Sent to :name.', ['name' => $screen['name']]), 'data' => ['where' => $deviceId, 'device' => $screen['name'], 'kind' => $kind]];
    }

    /**
     * Work row W-0923: the remote acts that wait for the paired screen behind this request, in the
     * order they were sent. They are taken: each is given once. An act is given only while the
     * person who sent it is the person signed in on the screen.
     *
     * @return list<array{n: string, kind: string, key?: string, text?: string}>
     */
    public function remoteNext(Request $request): array
    {
        if (! $request->hasSession() || $request->user() === null || DisplaySession::mode($request) !== null) {
            return [];
        }
        $deviceId = $this->deviceOf($request);
        if ($deviceId === null || ! Cache::has('sts:remote:'.$deviceId)) {
            return [];
        }
        $taken = Cache::lock('sts:remote-lock:'.$deviceId, 5)->block(3, fn () => self::waitingRemote(Cache::pull('sts:remote:'.$deviceId)));
        $who = self::who((string) $request->user()->getAuthIdentifier());
        $out = [];
        foreach ($taken as $act) {
            if ($act['who'] === $who) {
                $out[] = ['n' => $act['n'], 'kind' => $act['kind']] + ($act['kind'] === 'key' ? ['key' => $act['key']] : ['text' => $act['text']]);
            }
        }

        return $out;
    }

    /**
     * The remote acts of a cache value that are still in time.
     *
     * @return list<array<string, mixed>>
     */
    private static function waitingRemote(mixed $queue): array
    {
        $from = now()->getTimestamp() - self::REMOTE_SECONDS;

        return array_values(array_filter(is_array($queue) ? $queue : [], fn ($a) => is_array($a) && (int) ($a['at'] ?? 0) >= $from
            && in_array($a['kind'] ?? null, self::REMOTE_KINDS, true) && is_string($a['who'] ?? null) && is_string($a['n'] ?? null)));
    }

    /** Removes every waiting act a person filed. For an account that closes. */
    public function forget(string $userId): void
    {
        if ($this->has('screen_acts')) {
            DB::table('screen_acts')->where('user_id', $userId)->delete();
        }
    }

    /**
     * The paired screens a person can name: their own and those of the members of their
     * households. A screen whose key was revoked is left out.
     *
     * @return list<array{id: string, name: string, kind: string, own: bool}>
     */
    public function screens(string $userId): array
    {
        if (! $this->has('device_pairings')) {
            return [];
        }
        $owners = [$userId];
        if ($this->kits->on('household') && $this->has('households')) {
            // A member with the guest role does not send pages to the household's screens.
            $homes = $this->households->ids($userId, true);
            if ($homes !== []) {
                $members = DB::table('household_members')->whereIn('household_id', $homes)->where('status', 'active')->where('role', '!=', 'guest')
                    ->limit(200)->pluck('user_id')->map(fn ($v) => (string) $v)->all();
                $owners = array_values(array_unique(array_merge($owners, $members)));
            }
        }
        $rows = DB::table('device_pairings')->whereIn('user_id', $owners)->where('status', 'paired')->whereIn('allowed', ['display', 'both'])
            ->orderBy('name')->limit(200)->get(['id', 'user_id', 'name', 'kind', 'api_key_id']);
        if ($rows->isEmpty()) {
            return [];
        }
        $live = DB::table('api_keys')->whereIn('id', $rows->pluck('api_key_id')->filter()->values()->all())->whereNull('revoked_at')
            ->pluck('id')->map(fn ($v) => (string) $v)->all();
        $out = [];
        foreach ($rows as $d) {
            if ($d->api_key_id && in_array((string) $d->api_key_id, $live, true)) {
                $out[] = ['id' => (string) $d->id, 'name' => (string) $d->name, 'kind' => (string) $d->kind, 'own' => (string) $d->user_id === $userId];
            }
        }

        return $out;
    }

    /** True when the screen was seen on its poll a short time ago. */
    public function online(string $deviceId): bool
    {
        return self::fresh(Cache::get('sts:seen:'.$deviceId));
    }

    /** The name of this browser session as a screen. It is made on first use and kept in the session. */
    public static function screenKey(Request $request): string
    {
        $key = (string) $request->session()->get(self::SESSION_KEY, '');
        if (! self::validKey($key)) {
            $key = Str::random(40);
            $request->session()->put(self::SESSION_KEY, $key);
        }

        return $key;
    }

    /**
     * The asking screen opens the page.
     *
     * @param  array{id: string, href: string, name: string, private: bool}  $page
     * @return array{text: string, data: array<string, mixed>}
     */
    private function here(string $userId, array $page, Request $request): array
    {
        $act = ['kind' => 'navigate', 'href' => $page['href'], 'page' => $page['id']];
        if (! $request->hasSession()) {
            // A voice device or a queued turn has no screen of its own. The person's room display opens the page.
            VoiceCommands::sendToScreen($userId, 'nav', $page['href']);

            return ['text' => __('Opening :name on your display.', ['name' => $page['name']]), 'data' => ['act' => $act, 'where' => 'display']];
        }
        $id = $this->file($userId, null, self::screenKey($request), $page);

        return ['text' => __('Opening :name.', ['name' => $page['name']]), 'data' => ['act' => ['n' => $id] + $act, 'where' => 'here']];
    }

    /**
     * A named screen opens the page.
     *
     * @param  array{id: string, href: string, name: string, private: bool}  $page
     * @return array{text: string, data: array<string, mixed>}
     */
    private function onDevice(string $userId, array $page, string $said): array
    {
        $screens = $this->screens($userId);
        if ($screens === []) {
            return self::refuse(__('You have no paired screen. Pair one under Settings, Interfaces.'), 'no-screens');
        }
        $found = self::match($screens, $said);
        if ($found === []) {
            return self::refuse(__('I do not know a screen called ":said". Your screens are: :screens.', ['said' => Str::limit($said, 60, ''), 'screens' => self::names($screens)]), 'unknown-device');
        }
        if (count($found) > 1) {
            $online = array_values(array_filter($found, fn ($d) => $this->online($d['id'])));
            if (count($online) !== 1) {
                return self::refuse(__('More than one screen fits: :found. Say the full name of one.', ['found' => self::names($found)]), 'many-devices');
            }
            $found = $online;
        }

        return $this->sendTo($userId, $page, $found[0]);
    }

    /**
     * Lane pair-surfaces (W-0532): display routing to ONE screen picked by its id, from the device
     * list on the node or by a paired device. The screen must be one the person can name. The same
     * checks as a named screen apply, and a screen below level S3 opens no private page.
     *
     * @return array{text: string, data: array<string, mixed>}
     */
    public function showOnDevice(string $userId, string $deviceId, string $pageSaid, ?Request $request = null): array
    {
        $page = ScreenPages::find(trim($pageSaid));
        if ($page === null) {
            return self::refuse(__('I do not know a page called ":page_said". Try :value.', ['page_said' => Str::limit(trim($pageSaid), 60, ''), 'value' => ScreenPages::examples()]), 'unknown-page');
        }
        if ($this->kits->blocks($page['href']) !== null) {
            return self::refuse(__('I cannot open :name. That part is switched off on this box.', ['name' => $page['name']]), 'page-off');
        }
        if ($page['operator'] && ! $this->isOperator($userId, $request ?? request())) {
            return self::refuse(__('The :name page is for the operator of this box.', ['name' => $page['name']]), 'operator-only');
        }
        if (! $this->has('screen_acts')) {
            return self::refuse(__('This box needs a database update before a page can be sent to a screen.'), 'not-ready');
        }
        foreach ($this->screens($userId) as $screen) {
            if ($screen['id'] === $deviceId) {
                return $this->sendTo($userId, $page, $screen);
            }
        }

        return self::refuse(__('That screen is not one of yours.'), 'unknown-device');
    }

    /**
     * Lane F29-W4: a guided flow by voice opens its run on the screen in the room of the box the
     * person speaks to. The address is a flow page of the person, so it is private: the screen must
     * be one the person can name, online, and the person must be signed in on it. Returns true when
     * the act was filed.
     */
    public function openAddress(string $userId, string $deviceId, string $href): bool
    {
        if (! ScreenPages::allowsAddress($href) || ! $this->has('screen_acts')) {
            return false;
        }
        if (! in_array($deviceId, array_column($this->screens($userId), 'id'), true)) {
            return false;
        }
        $seen = Cache::get('sts:seen:'.$deviceId);
        if (! self::fresh($seen) || (string) ($seen['who'] ?? '') !== self::who($userId)) {
            return false;
        }
        $this->file($userId, $deviceId, null, ['id' => 'flows', 'href' => $href, 'name' => 'flows', 'private' => true]);

        return true;
    }

    /**
     * Files the act for one chosen screen after the checks: the level of the screen, that it is
     * online, and who is signed in on it.
     *
     * @param  array{id: string, href: string, name: string, private: bool}  $page
     * @param  array{id: string, name: string, kind: string, own: bool}  $screen
     * @return array{text: string, data: array<string, mixed>}
     */
    private function sendTo(string $userId, array $page, array $screen): array
    {
        // Lane pair-surfaces (W-0532): a screen below S3 shows only shared things, so a private page never opens on it.
        if ($page['private'] && app(DeviceIdentity::class)->levelOf($screen['id']) !== 'S3') {
            return self::refuse(__('The :name page shows private things. :name_2 shows only shared things.', ['name' => $page['name'], 'name_2' => $screen['name']]), 'level');
        }
        $seen = Cache::get('sts:seen:'.$screen['id']);
        if (! self::fresh($seen)) {
            return self::refuse(__(':name is not online. Turn it on and try again.', ['name' => $screen['name']]), 'device-offline');
        }
        $who = (string) ($seen['who'] ?? '');
        if ($who === '') {
            return self::refuse(__('Nobody is signed in on :name. Pick a person on it first, then ask again.', ['name' => $screen['name']]), 'nobody-signed-in');
        }
        if ($page['private'] && $who !== self::who($userId)) {
            return self::refuse(__('The :name page shows private things. Sign in on :name_2 first, then ask again.', ['name' => $page['name'], 'name_2' => $screen['name']]), 'needs-sign-in');
        }
        $this->file($userId, $screen['id'], null, $page);

        return ['text' => __('Opening :name on :name_2.', ['name' => $page['name'], 'name_2' => $screen['name']]), 'data' => ['where' => $screen['id'], 'device' => $screen['name'], 'page' => $page['id']]];
    }

    /**
     * Files the one next act of a screen. An older act for the same screen is replaced.
     *
     * @param  array{id: string, href: string, name: string, private: bool}  $page
     */
    private function file(string $userId, ?string $deviceId, ?string $screenKey, array $page): string
    {
        // Acts that ran out are dropped. The index on expires_at bounds this.
        DB::table('screen_acts')->where('expires_at', '<', now())->delete();
        if ($deviceId !== null) {
            DB::table('screen_acts')->where('device_id', $deviceId)->delete();
        } else {
            DB::table('screen_acts')->where('user_id', $userId)->whereNull('device_id')->where('screen_key', $screenKey)->delete();
        }
        $id = (string) Str::uuid();
        DB::table('screen_acts')->insert([
            'id' => $id, 'user_id' => $userId, 'device_id' => $deviceId, 'screen_key' => $deviceId === null ? $screenKey : null,
            'page_id' => $page['id'], 'href' => $page['href'], 'private' => $page['private'],
            'expires_at' => now()->addSeconds(self::SECONDS), 'created_at' => now(),
        ]);
        Cache::put($deviceId !== null ? 'sts:flag:d:'.$deviceId : 'sts:flag:s:'.$screenKey, 1, self::SECONDS);

        return $id;
    }

    /**
     * The paired screen behind this request, or null. A paired screen is a display session that
     * its device key opened. The session keeps the id of that key through every change of person.
     */
    private function deviceOf(Request $request): ?string
    {
        if (! DisplaySession::isKiosk($request)) {
            return null;
        }
        $keyId = (string) ($request->session()->get('display.device') ?: $request->session()->get('kiosk_key', ''));
        if (preg_match('/^[A-Za-z0-9\-]{1,60}$/', $keyId) !== 1) {
            return null;
        }
        // The device of a key does not change, so one read is kept for a few minutes.
        // A node before its database update has no pairing table. No screen is paired there.
        $id = Cache::remember('sts:dev:'.$keyId, 300, fn () => (string) rescue(fn () => DB::table('device_pairings')->where('api_key_id', $keyId)->where('status', 'paired')->value('id'), '', false));

        return $id !== '' ? (string) $id : null;
    }

    /**
     * The screens a person means by a word: an exact name first, then a part of a name, then a
     * kind of screen. The person's own screens come before the household's.
     *
     * @param  list<array{id: string, name: string, kind: string, own: bool}>  $screens
     * @return list<array{id: string, name: string, kind: string, own: bool}>
     */
    private static function match(array $screens, string $said): array
    {
        $exact = array_values(array_filter($screens, fn ($d) => self::deviceWord($d['name']) === $said));
        $part = array_values(array_filter($screens, function ($d) use ($said) {
            $name = self::deviceWord($d['name']);

            return $name !== '' && (str_contains($name, $said) || str_contains($said, $name));
        }));
        $kind = [];
        $of = \App\Services\Assistant\Voice\CommandWords::current()->value(self::KIND_WORDS, $said) ?? \App\Services\Assistant\Voice\CommandWords::for('en')->value(self::KIND_WORDS, $said);
        if ($of !== null) {
            $kind = array_values(array_filter($screens, fn ($d) => $of === 'any' || $d['kind'] === $of));
        }
        foreach ([$exact, $part, $kind] as $found) {
            if ($found !== []) {
                $own = array_values(array_filter($found, fn ($d) => $d['own']));

                return $own !== [] ? $own : $found;
            }
        }

        return [];
    }

    /**
     * True when the person who asks is a node operator now. On a screen, the check is the one the
     * operator pages use: a display that a PIN opened, a guest uses or a lock holds is never an
     * operator session. A request with no session (a voice device) reads the one row of the person.
     */
    private function isOperator(string $userId, Request $request): bool
    {
        $user = $request->user();
        if ($request->hasSession() && $user !== null && (string) $user->getAuthIdentifier() === $userId) {
            return DisplaySession::operator($request);
        }

        return (bool) rescue(fn () => DB::table('users')->where('id', $userId)->value('is_operator'), false, false);
    }

    /** The name of a screen as a person says it: lower case, no "the" or "my" in front. */
    private static function deviceWord(string $said): string
    {
        $s = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^\p{L}\p{M}\p{N} ]+/u', ' ', mb_strtolower($said))));

        return \App\Services\Assistant\Voice\CommandWords::current()->withoutLead('the_my_our', $s);
    }

    /** @param list<array{id: string, name: string, kind: string, own: bool}> $screens */
    private static function names(array $screens): string
    {
        return ReaderLanguage::list(array_slice(array_values(array_unique(array_column($screens, 'name'))), 0, 8));
    }

    /** The person on a screen, as a value that does not name them. */
    private static function who(string $userId): string
    {
        return hash('sha256', 'screen-act-person:'.$userId);
    }

    private static function fresh(mixed $seen): bool
    {
        return is_array($seen) && (now()->getTimestamp() - (int) ($seen['at'] ?? 0)) <= self::ONLINE_SECONDS;
    }

    private static function validKey(string $key): bool
    {
        return preg_match('/^[A-Za-z0-9\-]{8,64}$/', $key) === 1;
    }

    /** @return array{text: string, data: array<string, mixed>} */
    private static function refuse(string $text, string $reason): array
    {
        return ['text' => $text, 'data' => ['refused' => $reason]];
    }

    /** A node before its database update has no table. Each answer is read once for each instance. */
    private function has(string $table): bool
    {
        return $this->tables[$table] ??= Schema::hasTable($table);
    }
}
