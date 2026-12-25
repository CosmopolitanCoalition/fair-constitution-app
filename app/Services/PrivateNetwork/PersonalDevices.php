<?php

namespace App\Services\PrivateNetwork;

use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Federation\NodeRecords;
use App\Services\Node\BundlePrograms;
use App\Services\Node\DirectPath;
use App\Services\Node\TlsSites;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1112 - the phones and computers of the household on the private network, and the way out to the internet.
 *
 * A person of the household adds a phone or a computer. The meeting point in use makes a code that works once and
 * ends after an hour. The person puts it in the Tailscale app, together with the address of the meeting point.
 * The code is in one answer to the person. It is in no table, no log and no guide run.
 *
 * A device reaches the web pages of its own box, and of a linked box whose owner lets the devices of this box in.
 * Nothing else. No box reaches a device. The internet traffic of the devices goes through a box only when
 * its owner switched that on.
 *
 * A device joins one meeting point by its name. When the role moves to another box, the device needs a new code.
 *
 * Methods that change something return null when they succeed, or one sentence that says why they did not.
 */
class PersonalDevices
{
    public const TABLE = 'node_network_devices';

    public const KINDS = ['android', 'iphone', 'windows', 'mac', 'linux'];

    /** The most devices of one box, and of one person who is not its owner. */
    public const MOST = 60;

    public const MOST_EACH = 10;

    /** The label in front of the name of the box, for the address devices use. */
    public const LABEL = 'my';

    /** Whether this box has the tables, kept for each application instance. Only a yes is kept. */
    private static ?\WeakMap $ready = null;

    public function __construct(
        private readonly NetworkStore $store,
        private readonly MeetingPoint $meeting,
        private readonly EntryNode $entry,
        private readonly BundlePrograms $programs,
        private readonly TlsSites $sites,
    ) {}

    public static function ready(): bool
    {
        $app = app();
        self::$ready ??= new \WeakMap;
        if (! isset(self::$ready[$app])) {
            try {
                // The table of the devices is the last thing the database update makes.
                $there = Schema::hasTable(self::TABLE) && Schema::hasColumn(NetworkStore::TABLE, 'exits');
            } catch (\Throwable) {
                $there = false;
            }
            if (! $there) {
                return false;
            }
            self::$ready[$app] = true;
        }

        return true;
    }

    // ── Who may have a device here ───────────────────────────────────────────────────────────

    /** An owner of the box, or a grown member of a household the owner is in. A guest and a child are not. */
    public function may(string $userId): bool
    {
        if (User::query()->whereKey($userId)->where('is_operator', true)->exists()) {
            return true;
        }

        return self::ready() && Schema::hasTable('household_members') && DB::table('household_members as m')
            ->join('households as h', 'h.id', '=', 'm.household_id')->whereNull('h.deleted_at')
            ->join('household_members as o', 'o.household_id', '=', 'm.household_id')
            ->join('users as u', 'u.id', '=', 'o.user_id')->whereNull('u.deleted_at')->where('u.is_operator', true)
            ->where('o.status', 'active')->where('o.role', '!=', 'guest')
            ->where('m.user_id', $userId)->where('m.status', 'active')->whereNotIn('m.role', ['guest', 'child'])->where('m.is_minor', false)->exists();
    }

    // ── What a person does ───────────────────────────────────────────────────────────────────

    /**
     * Adds a phone or computer and gives its first code.
     *
     * @return array{id: string, server: string, key: string, ends_at: string}|string the code, or one sentence that says why there is none
     */
    public function add(string $userId, string $name, string $kind): array|string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if (($no = $this->refusal($userId)) !== null) {
            return $no;
        }
        if ($name === '' || ! in_array($kind, self::KINDS, true)) {
            return __('Give the device a name and say what it is.');
        }
        $row = Cache::lock('private-network-devices', 20)->block(5, function () use ($userId, $name, $kind) {
            $owner = User::query()->whereKey($userId)->where('is_operator', true)->exists();
            if (DB::table(self::TABLE)->count() >= self::MOST || (! $owner && DB::table(self::TABLE)->where('user_id', $userId)->count() >= self::MOST_EACH)) {
                return null;
            }
            $row = ['id' => (string) Str::uuid(), 'user_id' => $userId, 'name' => mb_substr($name, 0, 80), 'kind' => $kind, 'created_at' => now(), 'updated_at' => now()];
            DB::table(self::TABLE)->insert($row);

            return $row;
        });
        if ($row === null) {
            return __('There are too many devices already. Remove one that is not used any more.');
        }
        $made = $this->code($row['id']);
        if (is_string($made)) {
            // Nothing was made, so nothing stays on the list.
            DB::table(self::TABLE)->where('id', $row['id'])->delete();

            return $made;
        }
        $this->serveNames($userId);

        return $made;
    }

    /** A new code for a device that is on the list. The code before it, and the place of the device, end. */
    public function again(string $userId, string $id): array|string
    {
        if (($no = $this->refusal($userId)) !== null) {
            return $no;
        }

        return $this->mine($userId, $id) === null ? __('That device is not on the list.') : $this->code(strtolower($id));
    }

    /** Takes a device off the network, for example a lost phone. The owner of the box can remove every device. */
    public function remove(string $userId, string $id): ?string
    {
        if (! self::ready()) {
            return __('This box needs a database update first.');
        }
        $row = $this->mine($userId, $id);
        if ($row === null) {
            return __('That device is not on the list.');
        }

        return $this->drop($row) ? null : __('The device is off the list. The meeting point does not answer now, so the device stays on the network until it does.');
    }

    /** The owner lets the devices of the household send their internet traffic through this box, or stops it. */
    public function exit(string $userId, bool $on): ?string
    {
        return $this->choose($userId, ['exits' => $on]);
    }

    /** The owner lets the devices of a linked box open this box, or stops it. */
    public function letIn(string $userId, string $serverId, bool $on): ?string
    {
        $serverId = strtolower($serverId);
        if (! self::ready()) {
            return __('This box needs a database update first.');
        }
        if ($on && ! isset($this->store->links()[$serverId])) {
            return __('That box is not linked with this box.');
        }
        $others = array_values(array_diff($this->store->row()->lets_in, [$serverId]));

        return $this->choose($userId, ['lets_in' => $on ? [...$others, $serverId] : $others]);
    }

    private function choose(string $userId, array $values): ?string
    {
        if (! self::ready()) {
            return __('This box needs a database update first.');
        }
        // The meeting point must hear of it, so the next minute says hello again.
        $this->store->write($values + ['hello_at' => null, 'updated_by' => $userId]);
        if ($this->leads()) {
            $this->tellMyself();
            $this->meeting->sync($this->store->links());
        }

        return null;
    }

    private function refusal(string $userId): ?string
    {
        return match (true) {
            ! self::ready() => __('This box needs a database update first.'),
            ! $this->may($userId) => __('Only the owner of this box and the grown members of the household add a device.'),
            $this->store->row()->address === null || $this->store->row()->primary_url === null => __('This box is not on the private network yet. The owner of the box joins it on the page Private network.'),
            default => null,
        };
    }

    private function mine(string $userId, string $id): ?object
    {
        $row = Str::isUuid($id) ? DB::table(self::TABLE)->where('id', strtolower($id))->first() : null;

        return $row !== null && ($row->user_id === $userId || User::query()->whereKey($userId)->where('is_operator', true)->exists()) ? $row : null;
    }

    /** Asks the meeting point in use for a code. */
    private function code(string $id): array|string
    {
        $row = $this->store->row();
        $links = $this->store->links();
        $primary = (string) $row->primary_server_id;
        $ends = now()->addSeconds((int) config('private_network.key_lifetime'));
        if ($this->leads()) {
            $this->tellMyself();
            $key = $this->meeting->deviceKey($primary, $id, $links);
        } else {
            $answer = isset($links[$primary]) ? $this->entry->tell($links[$primary], ['type' => 'device', 'network_id' => $row->network_id, 'device' => $id]) : null;
            $key = ($answer[1]['state'] ?? null) === 'full' ? false : (is_string($answer[1]['key'] ?? null) ? $this->meeting->openKey($answer[1]['key'], $primary, (string) $row->network_id, $id) : null);
        }
        if (! is_string($key)) {
            return $key === false ? __('There are too many devices already. Remove one that is not used any more.') : __('The meeting point gives no code now. Try again in some minutes.');
        }
        DB::table(self::TABLE)->where('id', $id)->update(['primary_server_id' => $primary, 'key_at' => now(), 'address' => null, 'online' => false, 'updated_at' => now()]);
        $this->store->write(['hello_at' => null]);

        return ['id' => $id, 'server' => (string) $row->primary_url, 'key' => $key, 'ends_at' => $ends->toIso8601String()];
    }

    /** Removes the row first, so that the list never names the device again. True when the meeting point ended it too. */
    private function drop(object $row): bool
    {
        DB::table(self::TABLE)->where('id', $row->id)->delete();
        $net = $this->store->row();
        $links = $this->store->links();
        $primary = (string) $net->primary_server_id;
        if ($this->leads()) {
            $done = $this->meeting->dropDevice($primary, (string) $row->id);
            $this->meeting->sync($links);
        } else {
            $done = $primary === '' || $row->primary_server_id !== $primary || (isset($links[$primary])
                && ($this->entry->tell($links[$primary], ['type' => 'device_end', 'device' => (string) $row->id])[1]['state'] ?? null) === 'gone');
            // Else the next hello does it: its list does not name the device any more.
            $this->store->write(['hello_at' => null]);
        }
        if (DB::table(self::TABLE)->count() === 0) {
            $this->serveNames(null);
        }

        return $done;
    }

    private function leads(): bool
    {
        return $this->store->row()->primary_server_id === $this->store->serverId();
    }

    /** The meeting point on this box hears of the devices and choices of this box at once. */
    private function tellMyself(): void
    {
        $row = $this->store->row();
        $this->meeting->member($this->store->serverId(), $this->store->name(), array_keys($this->store->links()), true, $this->meeting->url($row), $row->way_server_id, $this->word());
    }

    /** The port that takes the streams of devices opens with the first device and closes with the last one. */
    private function serveNames(?string $userId): void
    {
        try {
            $this->sites->write();
        } catch (\Throwable $e) {
            report($e);
        }
        if ($userId !== null && MeetingPoint::publicHostname() === null && $this->sites->covering($this->name()) !== null) {
            $this->programs->request(DirectPath::PROGRAM, 'start', $userId);
        }
    }

    // ── What the boxes tell each other ───────────────────────────────────────────────────────

    /**
     * What this box says in its hello.
     *
     * @return array{exits?: bool, lets_in?: list<string>, own_url?: ?string, devices?: list<string>}
     */
    public function word(): array
    {
        if (! self::ready()) {
            return [];
        }
        $row = $this->store->row();

        return ['exits' => $row->exits, 'lets_in' => $row->lets_in, 'own_url' => $this->url(), 'devices' => DB::table(self::TABLE)->orderBy('created_at')->limit(self::MOST)->pluck('id')->map(fn ($i) => (string) $i)->all()];
    }

    /** The same words from another box, cleaned. An older box says nothing about devices: then `devices` is null. */
    public static function clean(array $in): array
    {
        $ids = fn (mixed $list, int $most): array => array_values(array_unique(array_map('strtolower', array_filter(array_slice(is_array($list) ? $list : [], 0, $most), fn ($i) => is_string($i) && Str::isUuid($i)))));

        return ['exits' => ($in['exits'] ?? false) === true, 'lets_in' => $ids($in['lets_in'] ?? null, 200), 'own_url' => self::cleanUrl($in['own_url'] ?? null),
            'devices' => is_array($in['devices'] ?? null) ? $ids($in['devices'], self::MOST) : null];
    }

    /** "https://" and a plain name, or "http://" and an address of the private network. */
    private static function cleanUrl(mixed $url): ?string
    {
        if (! is_string($url) || preg_match('#^(https?)://([^/]+)$#D', $url, $m) !== 1) {
            return null;
        }

        return ($m[1] === 'https' ? MeetingPoint::name($m[2]) === $m[2] : PrivatePath::inRange($m[2])) ? $url : null;
    }

    /**
     * The side of the meeting point: a linked box asks for a code for one of its devices, or ends one.
     *
     * @param  array<string, FederationPeer>  $links
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function receive(FederationPeer $peer, array $links, array $body): array
    {
        $device = $body['device'] ?? null;
        if (! is_string($device) || ! Str::isUuid($device)) {
            return [422, ['state' => 'invalid']];
        }
        $row = $this->store->row();
        if (! self::ready() || ! $this->leads()) {
            return [200, ['state' => 'closed']];
        }
        $from = strtolower((string) $peer->server_id);
        if ($body['type'] === 'device_end') {
            $done = $this->meeting->dropDevice($from, strtolower($device));
            $this->meeting->sync($links);

            return [200, ['state' => $done ? 'gone' : 'later']];
        }
        if (($body['network_id'] ?? null) !== $row->network_id) {
            return [200, ['state' => 'closed']];
        }
        $key = $this->meeting->sealedKey($peer, $links, (string) $row->network_id, strtolower($device));

        return [200, is_string($key) ? ['state' => 'key', 'key' => $key] : ['state' => $key === false ? 'full' : 'later']];
    }

    /**
     * What the meeting point says about the devices of this box, and about the boxes that let them in.
     *
     * @param  array<mixed>  $states
     * @param  array<mixed>  $houses
     */
    public function take(array $states, array $houses, array $links): void
    {
        if (! self::ready()) {
            return;
        }
        $row = $this->store->row();
        foreach (DB::table(self::TABLE)->where('primary_server_id', $row->primary_server_id)->limit(self::MOST)->get() as $d) {
            $s = is_array($states[$d->id] ?? null) ? $states[$d->id] : [];
            $address = is_string($s['address'] ?? null) && PrivatePath::inRange($s['address']) ? $s['address'] : null;
            $online = $address !== null && ($s['online'] ?? false) === true;
            $values = ['address' => $address, 'online' => $online] + ($online ? ['last_seen_at' => now()] : []);
            if ($online || $d->address !== $address || (bool) $d->online !== $online) {
                DB::table(self::TABLE)->where('id', $d->id)->update($values);
            }
        }
        $clean = [];
        foreach (array_slice($houses, 0, 200, true) as $id => $h) {
            if (is_string($id) && isset($links[$id]) && is_array($h)) {
                $clean[$id] = ['exits' => ($h['exits'] ?? false) === true, 'url' => self::cleanUrl($h['url'] ?? null)];
            }
        }
        if ($clean !== $row->houses) {
            $this->store->write(['houses' => $clean]);
        }
    }

    // ── The work of each minute ──────────────────────────────────────────────────────────────

    /** Is a code out that no device used yet? Then this box asks the meeting point each minute. */
    public function waiting(): bool
    {
        return self::ready() && DB::table(self::TABLE)->whereNull('address')->where('primary_server_id', $this->store->row()->primary_server_id)
            ->where('key_at', '>', now()->subSeconds((int) config('private_network.key_lifetime')))->exists();
    }

    /** @param  array<string, FederationPeer>  $links */
    public function keep(array $links): void
    {
        if (! self::ready()) {
            return;
        }
        $row = $this->store->row();
        $lets = array_values(array_filter($row->lets_in, fn ($i) => isset($links[$i])));
        if ($lets !== $row->lets_in) {
            $this->store->write(['lets_in' => $lets, 'hello_at' => null]);
        }
        $all = DB::table(self::TABLE)->limit(self::MOST)->get();
        // A person who left the household takes no device along.
        foreach ($all->groupBy('user_id') as $userId => $theirs) {
            if (! $this->may((string) $userId)) {
                $theirs->each(fn ($d) => $this->drop($d));
            }
        }
        if ($all->isNotEmpty() && $row->address !== null && MeetingPoint::publicHostname() === null) {
            $this->keepName($row);
        }
    }

    /** The name devices use points at this box on the private network. This box writes the record when it may, else the page shows it to copy. */
    private function keepName(object $row): void
    {
        $name = $this->name();
        $same = $row->own_address === $row->address && $row->own_dns !== null;
        if ($name === null || ($same && ($row->own_dns === 'made' || ! Cache::add('private-network-own-name', 1, 3600)))) {
            return;
        }
        // A record that could not be written is tried again each hour.
        Cache::put('private-network-own-name', 1, 3600);
        try {
            $ok = app(NodeRecords::class)->publish([$this->record($name, (string) $row->address)])['ok'];
        } catch (\Throwable $e) {
            report($e);
            $ok = false;
        }
        $this->store->write(['own_address' => $row->address, 'own_dns' => $ok ? 'made' : 'copy', 'hello_at' => null]);
    }

    /** @return array{type: string, host: string, value: string} */
    private function record(string $name, string $address): array
    {
        return ['type' => 'A', 'host' => $name, 'value' => $address];
    }

    /** The name devices open this box at. */
    public function name(): ?string
    {
        $public = MeetingPoint::publicHostname();
        if ($public !== null) {
            return $public;
        }
        $own = app(DirectPath::class)->name();

        return $own === null ? null : MeetingPoint::name(self::LABEL.'.'.$own);
    }

    /** The address a device opens. By name when the record stands and a certificate covers it, else by number. */
    private function url(): ?string
    {
        $row = $this->store->row();
        if (MeetingPoint::publicHostname() !== null) {
            return 'https://'.MeetingPoint::publicHostname();
        }
        if ($row->address === null) {
            return null;
        }

        return $row->own_dns === 'made' && $row->own_address === $row->address && $this->sites->covering($this->name()) !== null ? 'https://'.$this->name() : 'http://'.$row->address;
    }

    /** The name of a box in the Tailscale app (PrivateNetwork::writeClientFiles). */
    public static function appName(string $serverId): string
    {
        return 'n-'.substr($serverId, 0, 8);
    }

    // ── What the page, the guide and the assistant show ──────────────────────────────────────

    /** @return array<string, mixed> */
    public function state(string $userId, bool $owner): array
    {
        $none = ['ready' => false, 'may' => false, 'on' => false, 'can_manage' => $owner, 'devices' => [], 'address' => null, 'record' => null, 'exits' => false, 'through' => [], 'houses' => [], 'links' => []];
        if (! self::ready()) {
            return $none;
        }
        $row = $this->store->row();
        $may = $owner || $this->may($userId);
        $here = ['ready' => true, 'may' => $may, 'on' => $row->address !== null && $row->primary_url !== null] + $none;
        if (! $may) {
            return $here;
        }
        $links = $this->store->links();
        $rows = DB::table(self::TABLE)->when(! $owner, fn ($q) => $q->where('user_id', $userId))->orderBy('created_at')->orderBy('id')->limit(self::MOST)->get();
        $people = $rows->isEmpty() ? collect() : DB::table('users')->whereIn('id', $rows->pluck('user_id')->unique())->get(['id', 'name', 'display_name'])->keyBy('id');
        $houses = array_intersect_key($row->houses, $links);
        $through = $row->exits ? [['name' => $this->store->name(), 'app' => self::appName($this->store->serverId())]] : [];
        foreach ($houses as $id => $h) {
            if ($h['exits']) {
                $through[] = ['name' => (string) $links[$id]->name, 'app' => self::appName((string) $id)];
            }
        }
        $name = $this->name();

        return ['server' => $row->primary_url, 'exits' => $row->exits, 'through' => $through, 'address' => $this->url(),
            // The record a person adds by hand, when this box may not write it.
            'record' => $row->own_dns === 'copy' && $name !== null && $row->address !== null && $this->sites->covering($name) !== null ? $this->record($name, (string) $row->address) : null,
            'devices' => $rows->map(fn ($d) => ['id' => (string) $d->id, 'name' => (string) $d->name, 'kind' => (string) $d->kind, 'state' => $this->standing($d, $row), 'mine' => $d->user_id === $userId,
                'person' => (string) (($p = $people->get($d->user_id)) === null ? '' : ($p->display_name ?: $p->name)), 'seen' => $d->last_seen_at === null ? null : Carbon::parse($d->last_seen_at)->toIso8601String()])->all(),
            'houses' => array_values(array_map(fn ($id, $h) => ['name' => (string) $links[$id]->name, 'url' => $h['url']], array_keys($houses), $houses)),
            'links' => $owner ? array_values(array_map(fn ($id, $p) => ['id' => $id, 'name' => (string) $p->name, 'on' => in_array($id, $row->lets_in, true)], array_keys($links), $links)) : [],
        ] + $here;
    }

    /** again: it needs a new code. waiting: its code was not used yet. on or off: it is on the network, connected or not. */
    private function standing(object $d, object $row): string
    {
        return match (true) {
            $d->primary_server_id !== $row->primary_server_id || $row->primary_server_id === null => 'again',
            $d->address !== null => (bool) $d->online ? 'on' : 'off',
            $d->key_at !== null && Carbon::parse($d->key_at)->greaterThan(now()->subSeconds((int) config('private_network.key_lifetime'))) => 'waiting',
            default => 'again',
        };
    }
}
