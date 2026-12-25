<?php

namespace App\Services\PrivateNetwork;

use App\Models\FederationPeer;
use App\Services\Credentials\PersonalSecrets;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Node\DirectPath;
use App\Services\Node\PublicAccess;
use App\Services\Node\TlsSites;
use App\Support\CredentialVault;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * W-1112 - the meeting point of the private network on this box: the program Headscale (compose service
 * "meeting"), its settings, its rules, its one-time keys and the copy of its data.
 *
 * It answers on a public name of its own on port 443, behind the TLS service of the box or the front of a
 * public box, with no Cloudflare in between. It carries the traffic of boxes that find no direct way
 * itself: no relay and no server of the Tailscale company is used.
 *
 * A device gets a key only after the rules are in force, because Headscale with no rules lets everything pass.
 */
class MeetingPoint
{
    public const PROGRAM = 'meeting_point';

    public const PROVIDER = 'meeting_point';

    /** The phones and computers on the network through this meeting point. */
    public const GUESTS = 'node_network_guests';

    /** The label in front of the name of the box, when the owner chose no other name. */
    public const LABEL = 'net';

    /** The admin key of the program is made new when it ends within this many days. */
    private const RENEW_DAYS = 30;

    /** A box that was not on the network for this many days is taken off. It asks again by itself when it returns. */
    private const FORGET_DAYS = 60;

    public function __construct(
        private readonly NetworkStore $store,
        private readonly HeadscaleApi $api,
        private readonly TlsSites $sites,
        private readonly InstanceIdentityService $identity,
    ) {}

    // ── Its name ─────────────────────────────────────────────────────────────────────────────

    /** The public name of a public box, whose own front (Caddy) makes the certificates. Null for a box at home. */
    public static function publicHostname(): ?string
    {
        $host = PublicAccess::host((string) config('private_network.public_hostname'));

        return $host !== null && filter_var($host, FILTER_VALIDATE_IP) === false ? $host : null;
    }

    /** The name other boxes reach the meeting point on. A public box has one fixed name. */
    public function host(?object $row = null): ?string
    {
        $public = self::publicHostname();
        if ($public !== null) {
            return self::LABEL.'.'.$public;
        }
        $saved = self::name((string) (($row ?? $this->store->row())->host ?? ''));
        if ($saved !== null) {
            return $saved;
        }
        $own = app(DirectPath::class)->name();

        return $own === null ? null : self::name(self::LABEL.'.'.$own);
    }

    /** A name of letters with a dot. No number address: the certificate is for a name. */
    public static function name(string $text): ?string
    {
        $host = PublicAccess::host($text);

        return $host !== null && filter_var($host, FILTER_VALIDATE_IP) === false && TlsSites::isName($host) ? $host : null;
    }

    public function url(?object $row = null): ?string
    {
        $host = $this->host($row);

        return $host === null ? null : 'https://'.$host;
    }

    /** True when port 443 of this box answers the name with a certificate for it. */
    public function certificate(?object $row = null): bool
    {
        return self::publicHostname() !== null || $this->sites->covering($this->host($row)) !== null;
    }

    /** The question of the front of a public box before it makes the certificate (TlsAskController). */
    public function certificateAllowed(string $domain): bool
    {
        $public = self::publicHostname();

        return $public !== null && $this->store->ready() && $this->store->row()->serving && strtolower(trim($domain, '. ')) === self::LABEL.'.'.$public;
    }

    // ── Its files ────────────────────────────────────────────────────────────────────────────

    private function dir(string $inside = ''): string
    {
        return rtrim((string) config('private_network.meeting_dir'), '/\\').($inside === '' ? '' : '/'.$inside);
    }

    /** Writes the settings of the program. True when they changed. The host step starts it again after that. */
    public function writeFiles(?object $row = null): bool
    {
        foreach (['etc', 'data'] as $folder) {
            self::folder($this->dir($folder), $folder === 'data' ? 0700 : 0755);
        }
        $host = $this->host($row);
        if ($host === null) {
            return false;
        }
        $path = $this->dir('etc/config.yaml');
        $text = self::config($host);
        if (is_file($path) && (string) @file_get_contents($path) === $text) {
            return false;
        }
        self::put($path, $text, 0644);

        return true;
    }

    /** The settings file of Headscale 0.29. It holds no secret. */
    public static function config(string $host): string
    {
        return <<<YAML
            # The meeting point of the private network (W-1112). This file is generated. It holds no secret.
            server_url: https://{$host}
            listen_addr: 0.0.0.0:8080
            metrics_listen_addr: 127.0.0.1:9090
            grpc_listen_addr: 127.0.0.1:50443
            grpc_allow_insecure: false
            noise:
              private_key_path: /var/lib/headscale/noise_private.key
            prefixes:
              v4: 100.64.0.0/10
              v6: fd7a:115c:a1e0::/48
              allocation: sequential
            # Its own relay, on the same name and port. The public relays of the Tailscale company are not used.
            derp:
              server:
                enabled: true
                region_id: 999
                region_code: home
                region_name: Meeting point
                verify_clients: true
                stun_listen_addr: 0.0.0.0:3478
                private_key_path: /var/lib/headscale/derp_server_private.key
                automatically_add_embedded_derp_region: true
              urls: []
              paths: []
              auto_update_enabled: false
            disable_check_updates: true
            database:
              type: sqlite
              sqlite:
                path: /var/lib/headscale/db.sqlite
                write_ahead_log: true
            # The app writes the rules. With no rules everything would pass, so no key is given out before them.
            policy:
              mode: database
            dns:
              magic_dns: false
              base_domain: ""
              override_local_dns: false
              nameservers:
                global: []
            unix_socket: /tmp/headscale.sock
            unix_socket_permission: "0770"
            logtail:
              enabled: false
            taildrop:
              enabled: false
            log:
              level: info
              format: text

            YAML;
    }

    public static function folder(string $path, int $mode = 0755): void
    {
        if (is_dir($path)) {
            return;
        }
        $above = dirname($path);
        if ($above !== $path && ! is_dir($above)) {
            self::folder($above);
        }
        if (! @mkdir($path, $mode) && ! is_dir($path)) {
            throw new \RuntimeException(__('A folder of the private network cannot be made.'));
        }
        // The timer runs as root and the pages do not. Both write here, so the folder gets the owner of the folder above it.
        if (function_exists('posix_geteuid') && posix_geteuid() === 0 && ($owner = @fileowner($above)) !== false) {
            @chown($path, $owner);
            @chgrp($path, (int) @filegroup($above));
        }
    }

    /** Writes a file in one step, with its mode from the first moment. */
    public static function put(string $path, string $text, int $mode): void
    {
        $tmp = dirname($path).'/.'.basename($path).'.'.bin2hex(random_bytes(4));
        $old = umask(0077);
        try {
            if (@file_put_contents($tmp, $text) === false || ! @chmod($tmp, $mode) || ! @rename($tmp, $path)) {
                @unlink($tmp);
                throw new \RuntimeException(__('A file of the private network cannot be written.'));
            }
        } finally {
            umask($old);
        }
    }

    /**
     * Copies the data of the program into the private files of the app, once a day. The sealed backup of the
     * files takes the copy with it. The database is copied by SQLite itself, so the copy is whole.
     */
    public function copyData(): bool
    {
        $from = $this->dir('data');
        $to = rtrim((string) config('private_network.copy_dir'), '/\\');
        if (! is_file($from.'/db.sqlite') || (is_file($to.'/db.sqlite') && filemtime($to.'/db.sqlite') > now()->getTimestamp() - 86400)) {
            return false;
        }
        self::folder($to, 0700);
        $tmp = $to.'/.db.sqlite.new';
        @unlink($tmp);
        $old = umask(0077);
        try {
            $db = new \PDO('sqlite:'.$from.'/db.sqlite', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_TIMEOUT => 10]);
            $db->exec('VACUUM INTO '.$db->quote($tmp));
            unset($db);
            if (! @rename($tmp, $to.'/db.sqlite')) {
                return false;
            }
            touch($to.'/db.sqlite', now()->getTimestamp());
            foreach (['noise_private.key', 'derp_server_private.key'] as $file) {
                if (is_file($from.'/'.$file)) {
                    @copy($from.'/'.$file, $to.'/'.$file);
                }
            }
        } catch (\PDOException) {
            @unlink($tmp);

            return false;
        } finally {
            umask($old);
        }

        return true;
    }

    // ── Its admin key ────────────────────────────────────────────────────────────────────────

    /** True when the app has no key for the program, or one that ends soon. */
    public function keyNeeded(?object $row = null): bool
    {
        $row ??= $this->store->row();

        return $row->serving && ($this->key($row) === null || $row->api_ends_at === null || Carbon::parse($row->api_ends_at)->lessThan(now()->addDays(self::RENEW_DAYS)));
    }

    /** Keeps the key the host step made with the program. False when the text is not a key or nobody owns the row yet. */
    public function keepKey(string $plain, int $days = 365): bool
    {
        $plain = trim($plain);
        $row = $this->store->row();
        if ($row->updated_by === null || preg_match('/^[A-Za-z0-9._-]{16,300}$/D', $plain) !== 1) {
            return false;
        }
        $id = PersonalSecrets::keep((string) $row->updated_by, __('Meeting point key'), self::PROVIDER, $plain);
        if ($row->api_secret_id !== null && $row->api_secret_id !== $id) {
            DB::table('user_secrets')->where('id', $row->api_secret_id)->where('provider', self::PROVIDER)->delete();
        }
        // The vault keeps the last characters of a secret as a reminder. No part of this key is kept in the open.
        DB::table('user_secrets')->where('id', $id)->update(['hint' => '']);
        $this->store->write(['api_secret_id' => $id, 'api_ends_at' => now()->addDays($days)]);

        return true;
    }

    private function key(object $row): ?string
    {
        $secret = $row->api_secret_id === null ? null : DB::table('user_secrets')->where('id', $row->api_secret_id)->where('provider', self::PROVIDER)->first();

        return $secret === null ? null : CredentialVault::open($secret);
    }

    /** True when the program answers and the app can direct it. */
    public function works(?object $row = null): bool
    {
        $row ??= $this->store->row();

        return $row->serving && $this->key($row) !== null && $this->api->healthy();
    }

    // ── The boxes on the network ─────────────────────────────────────────────────────────────

    /** Writes down what a box said about itself. $word is PersonalDevices::word() of that box. */
    public function member(string $serverId, ?string $name, array $links, bool $canServe, ?string $url, ?string $wayIn = null, array $word = []): void
    {
        $values = ['name' => mb_substr((string) $name, 0, 200), 'links' => json_encode(array_values($links)), 'can_serve' => $canServe && $url !== null, 'url' => $url,
            'last_seen_at' => now(), 'updated_at' => now()] + (PrivatePath::ready() ? ['way_in' => $wayIn] : []) + (PersonalDevices::ready() ? ['exits' => $word['exits'] ?? false, 'lets_in' => json_encode($word['lets_in'] ?? []), 'own_url' => $word['own_url'] ?? null] : []);
        if (DB::table(NetworkStore::MEMBERS)->where('server_id', $serverId)->update($values) === 0) {
            DB::table(NetworkStore::MEMBERS)->insertOrIgnore($values + ['id' => (string) Str::uuid(), 'server_id' => $serverId, 'status' => 'asked', 'created_at' => now()]);
        }
    }

    /** @return \Illuminate\Support\Collection<int, object> */
    public function members(): \Illuminate\Support\Collection
    {
        return DB::table(NetworkStore::MEMBERS)->orderBy('created_at')->orderBy('server_id')->limit(2000)->get();
    }

    /**
     * The addresses a box may know: of each box on the network that it is linked with, when both say so.
     *
     * @return array<string, string> box => address
     */
    public function places(string $for): array
    {
        $members = $this->members()->keyBy('server_id');
        $links = fn (string $id): array => array_map('strval', (array) json_decode((string) ($members[$id]->links ?? '[]'), true));
        $mine = $links($for);
        $out = [];
        foreach ($members as $id => $m) {
            if ($id !== $for && $m->status === 'joined' && $m->address !== null && in_array($id, $mine, true) && in_array($for, $links((string) $id), true)) {
                $out[(string) $id] = (string) $m->address;
            }
        }

        return $out;
    }

    /** The boxes that are on the network now through this meeting point, without this box. */
    public function followers(): int
    {
        return DB::table(NetworkStore::MEMBERS)->where('status', 'joined')->where('server_id', '!=', $this->store->serverId())->where('last_seen_at', '>', now()->subMinutes(30))->count();
    }

    /** Does another box than this one and $but still ask here for its place? A box on the network says hello every few minutes. */
    public function stillAsked(string $but): bool
    {
        return DB::table(NetworkStore::MEMBERS)->where('status', 'joined')->whereNotIn('server_id', [$this->store->serverId(), $but])
            ->where('last_seen_at', '>', now()->subSeconds((int) config('private_network.hello_every') + 90))->exists();
    }

    /**
     * The boxes that can take the role, in their order.
     *
     * @return list<string>
     */
    public function successors(): array
    {
        return DB::table(NetworkStore::MEMBERS)->where('can_serve', true)->whereNotNull('url')->where('server_id', '!=', $this->store->serverId())
            ->where('last_seen_at', '>', now()->subDays(7))->orderBy('created_at')->orderBy('server_id')->limit(20)->pluck('server_id')->map(fn ($s) => (string) $s)->all();
    }

    /** Takes a box off the network: its key ends, its device is removed and no rule names it any more. */
    public function remove(string $serverId): void
    {
        $member = DB::table(NetworkStore::MEMBERS)->where('server_id', $serverId)->first();
        if ($member === null) {
            return;
        }
        DB::table(NetworkStore::MEMBERS)->where('id', $member->id)->delete();
        $key = $this->key($this->store->row());
        if ($key !== null && $member->key_id !== null) {
            $this->api->endKey($key, (string) $member->key_id);
        }
        // The phones and computers of that box go with it.
        $this->keepDevices($serverId, []);
        // The device itself goes with the next sync, also when the program does not answer now.
    }

    /**
     * Brings the program in step with the links. A box whose link ended or that is blocked loses its row, its
     * device and its rules. False when the rules could not be set: no key may be given out then.
     *
     * @param  array<string, FederationPeer>  $links  the boxes this box is linked with now
     */
    public function sync(array $links): bool
    {
        $row = $this->store->row();
        $key = $row->serving ? $this->key($row) : null;
        $self = $this->store->serverId();
        foreach ($this->members() as $m) {
            if ($m->server_id !== $self && (! isset($links[$m->server_id]) || Carbon::parse($m->last_seen_at)->lessThan(now()->subDays(self::FORGET_DAYS)))) {
                $this->remove((string) $m->server_id);
            }
        }
        if ($key === null) {
            return false;
        }

        // Two requests at one moment must not write an older list of rules over a newer one.
        try {
            return (bool) Cache::lock('private-network-rules', 30)->block(8, fn () => $this->setRules($key, $self, $links));
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            // Another request sets the rules now. No key is given out on the word of that one.
            return false;
        }
    }

    /** @param  array<string, FederationPeer>  $links */
    private function setRules(string $key, string $self, array $links): bool
    {
        $all = $ways = [];
        foreach ($this->members() as $m) {
            $all[(string) $m->server_id] = $m->server_id === $self ? array_keys($links) : (array) json_decode((string) $m->links, true);
            if (($m->way_in ?? null) !== null) {
                $ways[(string) $m->server_id] = (string) $m->way_in;
            }
        }
        if (! $this->api->setPolicy($key, NetworkPolicy::text(NetworkPolicy::build($all, $this->devices($all), $ways, $this->exits())))) {
            return false;
        }
        $this->devicesInStep($key);

        return true;
    }

    // ── The phones and computers of the boxes ────────────────────────────────────────────────

    /** @return \Illuminate\Support\Collection<int, object> */
    private function guests(?string $serverId = null): \Illuminate\Support\Collection
    {
        return PersonalDevices::ready() ? DB::table(self::GUESTS)->when($serverId !== null, fn ($q) => $q->where('server_id', $serverId))->orderBy('created_at')->orderBy('device_id')->limit(20000)->get() : collect();
    }

    /**
     * Each phone or computer with the boxes it may open: its own box, and each box that is linked with that box
     * and says that it lets its devices in.
     *
     * @param  array<string, list<string>>  $links  box => the boxes it says it is linked with
     * @return array<string, list<string>>
     */
    private function devices(array $links): array
    {
        $guests = $this->guests();
        $open = $guests->isEmpty() ? [] : $this->open($links);
        $out = [];
        foreach ($guests as $g) {
            $out[(string) $g->device_id] = [(string) $g->server_id, ...array_keys($open[(string) $g->server_id] ?? [])];
        }

        return $out;
    }

    /**
     * Which boxes let the devices of which box in. The owner of the box that is opened says it, and both boxes
     * say that they are linked.
     *
     * @param  array<string, list<string>>  $links
     * @return array<string, array<string, array{exits: bool, url: ?string}>> box of the devices => the boxes they may open
     */
    private function open(array $links): array
    {
        $out = [];
        foreach ($this->members() as $m) {
            $id = (string) $m->server_id;
            foreach ((array) json_decode((string) ($m->lets_in ?? ''), true) as $home) {
                if (is_string($home) && $home !== $id && in_array($home, $links[$id] ?? [], true) && in_array($id, $links[$home] ?? [], true)) {
                    $out[$home][$id] = ['exits' => (bool) $m->exits, 'url' => $m->own_url];
                }
            }
        }

        return $out;
    }

    /** The boxes that let the devices of this box in, for the answer to its hello. @return array<string, array{exits: bool, url: ?string}> */
    public function houses(string $serverId): array
    {
        if (! PersonalDevices::ready()) {
            return [];
        }
        $links = [];
        foreach ($this->members() as $m) {
            $links[(string) $m->server_id] = array_map('strval', (array) json_decode((string) $m->links, true));
        }

        return $this->open($links)[$serverId] ?? [];
    }

    /** @return list<string> the boxes whose owners let devices send their internet traffic through them */
    private function exits(): array
    {
        return PersonalDevices::ready() ? DB::table(NetworkStore::MEMBERS)->where('exits', true)->orderBy('server_id')->pluck('server_id')->map(fn ($s) => (string) $s)->all() : [];
    }

    /**
     * A key one phone or computer uses once. The rules that name the device are set first. An earlier key and an
     * earlier place of the same device end, so a new code also shuts a lost one out. False when the box has no
     * room for one more, null when no key can be made now.
     *
     * @param  array<string, FederationPeer>  $links
     */
    public function deviceKey(string $serverId, string $deviceId, array $links): string|false|null
    {
        $member = DB::table(NetworkStore::MEMBERS)->where('server_id', $serverId)->first();
        $guest = PersonalDevices::ready() ? DB::table(self::GUESTS)->where('device_id', $deviceId)->first() : null;
        if ($member === null || ! PersonalDevices::ready() || ($guest !== null && $guest->server_id !== $serverId)) {
            return null;
        }
        if ($guest === null) {
            if (DB::table(self::GUESTS)->where('server_id', $serverId)->count() >= PersonalDevices::MOST) {
                return false;
            }
            DB::table(self::GUESTS)->insertOrIgnore(['id' => (string) Str::uuid(), 'server_id' => $serverId, 'device_id' => $deviceId, 'key_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            $guest = DB::table(self::GUESTS)->where('device_id', $deviceId)->where('server_id', $serverId)->first();
        }
        $key = $this->key($this->store->row());
        if ($guest === null || $key === null || ! $this->sync($links)) {
            return null;
        }
        $guest = DB::table(self::GUESTS)->where('id', $guest->id)->first() ?? $guest;
        if ($guest->key_id !== null) {
            $this->api->endKey($key, (string) $guest->key_id);
        }
        if ($guest->node_id !== null && ! $this->api->removeNode($key, (string) $guest->node_id)) {
            return null;
        }
        $made = $this->api->oneTimeKey($key, NetworkPolicy::deviceTag($deviceId), now()->addSeconds((int) config('private_network.key_lifetime')));
        DB::table(self::GUESTS)->where('id', $guest->id)->update(['key_id' => $made === null ? null : mb_substr($made['id'], 0, 40), 'key_at' => now(), 'node_id' => null, 'address' => null, 'online' => false, 'updated_at' => now()]);

        return $made['key'] ?? null;
    }

    /**
     * Keeps the devices of a box that the box still names, and takes the others off. A device that was added a
     * moment ago stays: the list of the box can be older than it.
     *
     * @param  list<string>  $ids
     */
    public function keepDevices(string $serverId, array $ids): void
    {
        foreach ($this->guests($serverId) as $g) {
            if ($ids === [] ? ! DB::table(NetworkStore::MEMBERS)->where('server_id', $serverId)->exists() || $this->old($g) : ! in_array((string) $g->device_id, $ids, true) && $this->old($g)) {
                $this->dropDevice($serverId, (string) $g->device_id);
            }
        }
    }

    private function old(object $guest): bool
    {
        return $guest->key_at === null || Carbon::parse($guest->key_at)->lessThan(now()->subSeconds(120));
    }

    /**
     * Takes one phone or computer off the network at once. False when the program did not do it: then the row is
     * gone too, and the next minute removes the device, because no row names it any more.
     */
    public function dropDevice(string $serverId, string $deviceId): bool
    {
        $guest = PersonalDevices::ready() ? DB::table(self::GUESTS)->where('server_id', $serverId)->where('device_id', $deviceId)->first() : null;
        if ($guest === null) {
            return true;
        }
        DB::table(self::GUESTS)->where('id', $guest->id)->delete();
        $key = $this->key($this->store->row());
        if ($key === null) {
            return false;
        }
        $ended = $guest->key_id === null || $this->api->endKey($key, (string) $guest->key_id);
        // The device may have joined since the last look, so the program is asked, not the row.
        $nodes = $this->api->nodes($key);
        foreach ($nodes ?? [] as $node) {
            if (in_array(NetworkPolicy::deviceTag($deviceId), (array) ($node['tags'] ?? []), true)) {
                $ended = $this->api->removeNode($key, (string) $node['id']) && $ended;
            }
        }

        return $nodes !== null && $ended;
    }

    /** @return array<string, array{address: ?string, online: bool, seen: ?string}> how the devices of a box stand */
    public function deviceStates(string $serverId): array
    {
        $out = [];
        foreach ($this->guests($serverId) as $g) {
            $out[(string) $g->device_id] = ['address' => $g->node_id === null ? null : $g->address, 'online' => (bool) $g->online, 'seen' => $g->last_seen_at === null ? null : Carbon::parse($g->last_seen_at)->toIso8601String()];
        }

        return $out;
    }

    /** Removes the devices of boxes that are gone, and notes which box is on the network and with which address. */
    private function devicesInStep(string $key): void
    {
        $nodes = $this->api->nodes($key);
        if ($nodes === null) {
            return;
        }
        $of = $phones = [];
        foreach ($nodes as $node) {
            foreach ((array) ($node['tags'] ?? []) as $tag) {
                $server = is_string($tag) ? NetworkPolicy::serverOf($tag) : null;
                $device = is_string($tag) ? NetworkPolicy::deviceOf($tag) : null;
                if ($server !== null) {
                    $of[$server][] = $node;
                } elseif ($device !== null) {
                    $phones[$device][] = $node;
                }
            }
        }
        $this->inStep($key, $of, $this->members()->keyBy('server_id'), NetworkStore::MEMBERS, ['status' => 'joined'], ['status' => 'asked']);
        if (PersonalDevices::ready()) {
            $this->inStep($key, $phones, $this->guests()->keyBy('device_id'), self::GUESTS, [], []);
        }
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $of  whom a tag names => what the program holds for it
     * @param  \Illuminate\Support\Collection<string, object>  $rows  the rows by the same name
     */
    private function inStep(string $key, array $of, \Illuminate\Support\Collection $rows, string $table, array $here, array $away): void
    {
        foreach ($of as $name => $mine) {
            // One that joined again with a new key can leave its old device behind. The newest one counts.
            usort($mine, fn ($a, $b) => (int) $b['id'] <=> (int) $a['id']);
            $row = $rows->get($name);
            foreach ($row !== null ? array_slice($mine, 1) : $mine as $old) {
                $this->api->removeNode($key, (string) $old['id']);
            }
            if ($row !== null) {
                $online = (bool) ($mine[0]['online'] ?? false);
                DB::table($table)->where('id', $row->id)->update($here + ['node_id' => (string) $mine[0]['id'], 'online' => $online,
                    'address' => is_string($mine[0]['ipAddresses'][0] ?? null) ? mb_substr($mine[0]['ipAddresses'][0], 0, 64) : null] + ($online ? ['last_seen_at' => now()] : []));
            }
        }
        foreach ($rows as $name => $row) {
            if (! isset($of[$name]) && $row->node_id !== null) {
                DB::table($table)->where('id', $row->id)->update($away + ['node_id' => null, 'address' => null, 'online' => false]);
            }
        }
    }

    /**
     * A key a box uses once to come onto the network, or null. The rules are set first. An earlier key of the
     * box that is still open ends. Only the number of the key is kept here, never the key.
     *
     * @param  array<string, FederationPeer>  $links
     */
    public function oneTimeKey(string $serverId, array $links): ?string
    {
        $member = DB::table(NetworkStore::MEMBERS)->where('server_id', $serverId)->first();
        if ($member === null || ($member->key_at !== null && Carbon::parse($member->key_at)->greaterThan(now()->subSeconds(50))) || ! $this->sync($links)) {
            return null;
        }
        $key = $this->key($this->store->row());
        if ($key === null) {
            return null;
        }
        if ($member->key_id !== null) {
            $this->api->endKey($key, (string) $member->key_id);
        }
        $made = $this->api->oneTimeKey($key, NetworkPolicy::tag($serverId), now()->addSeconds((int) config('private_network.key_lifetime')));
        if ($made === null) {
            return null;
        }
        DB::table(NetworkStore::MEMBERS)->where('id', $member->id)->update(['key_id' => mb_substr($made['id'], 0, 40), 'key_at' => now()]);

        return $made['key'];
    }

    /** The key for one box, closed so that only that box can open it. With a device it is the key for a phone or computer of that box. */
    public function sealedKey(FederationPeer $peer, array $links, string $networkId, ?string $deviceId = null): string|false|null
    {
        $to = strtolower((string) $peer->server_id);
        $key = $deviceId === null ? $this->oneTimeKey($to, $links) : $this->deviceKey($to, $deviceId, $links);

        return ! is_string($key) ? $key : InstanceIdentityService::sealTo((string) $peer->public_key, (string) json_encode([
            'schema' => 'private-network-key', 'key' => $key, 'from' => $this->store->serverId(), 'to' => $to, 'network_id' => $networkId,
        ] + ($deviceId === null ? [] : ['device' => $deviceId])));
    }

    /** Opens a key another box sent. Null when it is not for this box, not from that box, or not for this network. */
    public function openKey(string $sealed, string $from, string $networkId, ?string $deviceId = null): ?string
    {
        try {
            $in = json_decode($this->identity->openSealed($sealed), true);
        } catch (\Throwable) {
            return null;
        }
        $right = is_array($in) && ($in['schema'] ?? null) === 'private-network-key' && ($in['from'] ?? null) === $from && ($in['to'] ?? null) === $this->store->serverId() && ($in['network_id'] ?? null) === $networkId && ($in['device'] ?? null) === $deviceId;

        return $right && is_string($in['key'] ?? null) && preg_match('/^[A-Za-z0-9._-]{8,300}$/D', $in['key']) === 1 ? $in['key'] : null;
    }

    /** Nobody is on the network through this box any more. */
    public function forgetMembers(): void
    {
        $key = $this->key($this->store->row());
        if ($key !== null) {
            foreach ($this->api->nodes($key) ?? [] as $node) {
                $this->api->removeNode($key, (string) ($node['id'] ?? ''));
            }
        }
        DB::table(NetworkStore::MEMBERS)->delete();
        if (PersonalDevices::ready()) {
            DB::table(self::GUESTS)->delete();
        }
    }
}
