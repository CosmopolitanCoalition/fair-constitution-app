<?php

namespace App\Services\NodeMail;

use App\Models\FederationPeer;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Node\PublicAccess;
use App\Services\Node\ZoneData;
use App\Services\Reach\NetworkCheck;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0501: mail for a box whose line has port 25 closed, through a linked box that has it open.
 *
 * The box that can be reached carries the mail. Mail from the world arrives there on port 25 and goes on to
 * the box it is for; mail of that box goes out there. Between the two boxes the mail goes over TLS on the
 * path port (2465), in one of two ways:
 *   tls      straight over the internet, as stunnel does. The path port of both boxes is open at the router.
 *   tunnel   inside the relay tunnel the two boxes already have (RelayPlan, WireGuard). No port is opened
 *            on the box behind the router.
 *
 * Each box makes its own certificate for the path and tells the other its fingerprint over the signed peer
 * channel. The mail server takes the path only from that certificate and sends only to it. The private key
 * stays on the box it was made on.
 *
 * The carrying box takes a domain only with a proof signed by the mail key of the domain, read against the
 * public DNS (MailDomainClaims). So no box can take the mail of another holder, and a box may send through
 * the path only from the domains it proved. A box that uses a path carries no mail for others.
 */
class MailPath
{
    public const WIRE_PATH = '/api/federation/mail-path';

    public const WAYS = ['tls', 'tunnel'];

    /** The name of the tunnel service inside the box network. Its stream passer hands the mail on. */
    private const TUNNEL_HOST = 'relay';

    /** The path port inside the box network and inside the tunnel. MAIL_PATH_PORT changes only the port outside. */
    private const INNER_PORT = 2465;

    private const FIRST_LOCAL_PORT = 2600;

    private const LIVE = ['offered', 'asked', 'active'];

    private const MAX_DOMAINS = 100;

    public function __construct(
        private readonly NodeMailSettings $settings,
        private readonly NodeMailDomains $domains,
        private readonly MailWay $way,
        private readonly MailDomainClaims $claims,
        private readonly FederationClient $client,
        private readonly InstanceIdentityService $identity,
        private readonly ZoneData $zone,
    ) {}

    public static function port(): int
    {
        $p = (int) config('nodemail.path_port', 2465);

        return $p >= 1 && $p <= 65535 ? $p : 2465;
    }

    // ── The box that carries ─────────────────────────────────────────────────────────────────

    /** The owner permits one linked box to send its mail through this box. */
    public function offer(string $userId, string $serverId): ?string
    {
        if (($no = $this->notReady()) !== null) {
            return $no;
        }
        $peer = $this->peer($serverId);
        if ($peer === null) {
            return __('This box does not know that box. Link the two boxes first.');
        }
        if ($this->live('client')->exists()) {
            return __('Another box carries the mail of this box. A box in that place cannot carry mail for others.');
        }
        if ($this->domains->mailHost() === null) {
            return __('This box has no mail name yet. Give the box a name first.');
        }
        $old = $this->row('carrier', $serverId);
        if ($old !== null && in_array($old->status, self::LIVE, true)) {
            return null;
        }
        $this->keep('carrier', $serverId, ['peer_name' => $peer->name, 'status' => 'offered', 'domains' => null, 'created_by' => $userId,
            'owed' => false, 'ended_at' => null, 'note' => null, 'local_port' => $old->local_port ?? $this->freePort()]);

        return null;
    }

    // ── The box behind the closed line ───────────────────────────────────────────────────────

    /**
     * The owner asks a linked box to carry the mail of this one. $host is where that box finds this one on
     * the path port; it is not needed for the tunnel. Returns a sentence when the path does not work yet.
     */
    public function ask(string $userId, string $serverId, string $way, string $host = ''): ?string
    {
        if (($no = $this->notReady()) !== null) {
            return $no;
        }
        if (! in_array($way, self::WAYS, true)) {
            return __('Choose the tunnel or the direct way.');
        }
        $peer = $this->peer($serverId);
        if ($peer === null) {
            return __('This box does not know that box. Link the two boxes first.');
        }
        if ($this->live('carrier')->exists()) {
            return __('This box carries mail for other boxes. End that first.');
        }
        if ($this->live('client')->where('peer_server_id', '!=', $serverId)->exists()) {
            return __('Another box carries the mail of this box now. End that first.');
        }
        if ($way === 'tunnel' && $this->tunnelRow('client', $serverId) === null) {
            return __('There is no relay tunnel to that box yet. Set it up on the page Names of this box, or choose the direct way.');
        }
        if ($way === 'tls') {
            $given = trim($host) === '' ? $this->ownHost() : PublicAccess::host($host);
            if ($given === null) {
                return __('Give the address where the other box finds this one, for example home.example.org.');
            }
            $this->settings->keep($userId, ['path_host' => $given]);
        }
        $old = $this->row('client', $serverId);
        $this->keep('client', $serverId, ['peer_name' => $peer->name, 'way' => $way, 'created_by' => $userId, 'owed' => false, 'ended_at' => null,
            'status' => $old !== null && $old->status === 'active' ? 'active' : 'asked', 'local_port' => $old->local_port ?? $this->freePort()]);
        $before = $this->way->mxHosts();
        $said = $this->send($this->row('client', $serverId));
        $this->follow($before);

        return $said;
    }

    /** Sends the request of this box again. Null when the path is active after it. */
    private function send(object $row): ?string
    {
        $own = self::certificate($this->dir());
        $entries = [];
        foreach ($this->domains->all() as $domain) {
            $entry = $this->claims->entryFor($domain, $this->identity->serverId());
            if ($entry !== null) {
                $entries[] = $entry;
            }
        }
        if ($own === null) {
            return __('This box cannot make the certificate of the path.');
        }
        if ($entries === []) {
            return $this->note($row, 'no_key');
        }
        $payload = ['type' => 'ask', 'way' => $row->way, 'fingerprint' => $own['fingerprint'], 'port' => self::port(),
            'host' => $row->way === 'tls' ? (string) $this->ownHost() : '', 'domains' => array_slice($entries, 0, self::MAX_DOMAINS),
            // Names of households and organizations under a proved name.
            'names' => array_slice($this->domains->all(), 0, self::MAX_DOMAINS)];
        $answer = $this->tell((string) $row->peer_server_id, $payload);
        if ($answer === null) {
            return $this->note($row, 'silent', false);
        }
        [$status, $body] = $answer;
        $state = is_string($body['state'] ?? null) ? $body['state'] : '';
        if ($status !== 200 || $state !== 'active') {
            return $this->note($row, in_array($state, ['not_offered', 'not_proven', 'no_tunnel', 'bad_address'], true) ? $state : 'refused');
        }
        $host = PublicAccess::host(is_string($body['host'] ?? null) ? $body['host'] : '');
        $mailHost = PublicAccess::host(is_string($body['mail_host'] ?? null) ? $body['mail_host'] : '');
        $port = (int) ($body['port'] ?? 0);
        $fingerprint = self::fingerprint($body['fingerprint'] ?? null);
        $taken = array_values(array_intersect($this->domains->all(), is_array($body['domains'] ?? null) ? array_filter($body['domains'], 'is_string') : []));
        if ($host === null || $mailHost === null || $fingerprint === null || $port < 1 || $port > 65535 || $taken === []) {
            return $this->note($row, 'refused');
        }
        $this->keep('client', (string) $row->peer_server_id, ['status' => 'active', 'note' => null, 'domains' => json_encode($taken), 'peer_host' => $host, 'peer_port' => $port,
            'peer_fingerprint' => $fingerprint, 'peer_mail_host' => $mailHost, 'sent_hash' => $this->sentHash($payload), 'checked_at' => now()]);

        return null;
    }

    /**
     * The mail records follow the way of the mail. When the server that takes the mail of this box is another
     * one than before (a path became active, ended, or stopped), the records are written again where this box
     * may write them. So the world does not send mail to a box that carries it no more.
     *
     * @param  list<string>|null  $before  MailWay::mxHosts() before the act
     */
    private function follow(?array $before): void
    {
        if ($before !== $this->way->mxHosts()) {
            rescue(fn () => app(MailPublish::class)->all());
        }
    }

    /** The words for why a path is not active yet. */
    public static function noteWords(?string $note): ?string
    {
        return match ($note) {
            null => null,
            'no_key' => __('Make the signing key of the mail domain first, and put its record in the DNS. It proves that the domain is yours.'),
            'silent' => __('The other box did not answer. This box asks again by itself every five minutes.'),
            'not_offered' => __('The other box does not permit this yet. Its owner opens Mail on this box there, and permits this box.'),
            'not_proven' => __('The other box does not see the signing key of the mail domain in the DNS yet. This box asks again by itself every five minutes.'),
            'no_tunnel' => __('The other box has no relay tunnel to this box.'),
            'bad_address' => __('The other box cannot use the address of this box. Give an address that works from outside.'),
            default => __('The other box did not take the request. Ask again later.'),
        };
    }

    // ── Ending ───────────────────────────────────────────────────────────────────────────────

    /** The owner of either box ends a path. The other box is told; a message it did not get is sent again. */
    public function end(string $id): ?string
    {
        $row = $this->way->ready() && Str::isUuid($id) ? DB::table('node_mail_paths')->where('id', $id)->first() : null;
        if ($row === null || ! in_array($row->status, self::LIVE, true)) {
            return __('This path has already ended.');
        }
        $before = $this->way->mxHosts();
        $this->close($row, $row->status !== 'offered');
        $this->follow($before);
        $this->deliverEnds();

        return null;
    }

    private function close(object $row, bool $owed): void
    {
        DB::table('node_mail_paths')->where('id', $row->id)->update(['status' => 'ended', 'owed' => $owed, 'domains' => null, 'peer_fingerprint' => null,
            'sent_hash' => null, 'note' => null, 'ended_at' => now(), 'updated_at' => now()]);
    }

    private function deliverEnds(): void
    {
        foreach (DB::table('node_mail_paths')->where('status', 'ended')->where('owed', true)->orderBy('updated_at')->limit(20)->get() as $row) {
            if ($this->tell((string) $row->peer_server_id, ['type' => 'end']) !== null) {
                DB::table('node_mail_paths')->where('id', $row->id)->where('status', 'ended')->update(['owed' => false, 'updated_at' => now()]);
            }
        }
    }

    // ── Messages from the other box ──────────────────────────────────────────────────────────

    /**
     * Takes one message. The signature is checked before; the sender is the box the signature names.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function receive(FederationPeer $peer, array $body): array
    {
        if (! $this->way->ready()) {
            return [503, ['state' => 'not_ready']];
        }
        $server = (string) $peer->server_id;
        if (($body['type'] ?? null) === 'end') {
            $before = $this->way->mxHosts();
            foreach (DB::table('node_mail_paths')->where('peer_server_id', $server)->whereIn('status', self::LIVE)->get() as $row) {
                $this->close($row, false);
            }
            $this->follow($before);

            return [200, ['state' => 'ended']];
        }
        if (($body['type'] ?? null) !== 'ask') {
            return [422, ['state' => 'invalid']];
        }
        $row = $this->row('carrier', $server);
        $mailHost = $this->domains->mailHost();
        if ($row === null || ! in_array($row->status, ['offered', 'active'], true) || $mailHost === null || ! $this->settings->enabled()) {
            return [409, ['state' => 'not_offered']];
        }
        $way = in_array($body['way'] ?? null, self::WAYS, true) ? $body['way'] : null;
        $fingerprint = self::fingerprint($body['fingerprint'] ?? null);
        $port = (int) ($body['port'] ?? 0);
        $own = self::certificate($this->dir());
        if ($way === null || $fingerprint === null || $own === null || $port < 1 || $port > 65535) {
            return [422, ['state' => 'invalid']];
        }
        $host = null;
        if ($way === 'tunnel') {
            $tunnel = $this->tunnelRow('relay', $server);
            if ($tunnel === null) {
                return [409, ['state' => 'no_tunnel']];
            }
            $host = (string) $tunnel->peer_address;
        } else {
            $host = PublicAccess::host(is_string($body['host'] ?? null) ? $body['host'] : '');
            // This box connects to the address on its own. An address inside a home or this box is not taken.
            if ($host === null || ! self::outside($host)) {
                return [422, ['state' => 'bad_address']];
            }
        }
        $entries = MailDomainClaims::clean(array_slice((array) ($body['domains'] ?? []), 0, 16));
        // A DNS that does not answer now takes nothing away from a domain this box already carries.
        $known = array_column(MailDomainClaims::clean((json_decode((string) $row->domains, true) ?: [])['entries'] ?? []), 'domain');
        $entries = array_values(array_filter($entries, fn ($e) => ! $this->isTaken($e['domain'], $server)
            && (($seen = $this->claims->verdict($e, $server)) === true || ($seen === null && in_array($e['domain'], $known, true)))));
        if ($entries === []) {
            return [409, ['state' => 'not_proven', 'mail_host' => $mailHost]];
        }
        $names = $this->names($entries, is_array($body['names'] ?? null) ? $body['names'] : [], $server);
        $this->keep('carrier', $server, ['status' => 'active', 'way' => $way, 'domains' => json_encode(['names' => $names, 'entries' => $entries]), 'peer_host' => $host,
            'peer_port' => $way === 'tunnel' ? self::INNER_PORT : $port, 'peer_fingerprint' => $fingerprint, 'peer_mail_host' => null, 'note' => null, 'checked_at' => now()]);

        return [200, ['state' => 'active', 'host' => $mailHost, 'mail_host' => $mailHost, 'port' => self::port(), 'fingerprint' => $own['fingerprint'], 'domains' => $names]];
    }

    /** The proved domains, and the asked names under them. @return list<string> */
    private function names(array $entries, array $asked, string $server): array
    {
        $proved = array_column($entries, 'domain');
        foreach (array_slice($asked, 0, self::MAX_DOMAINS) as $name) {
            $name = is_string($name) ? PublicAccess::host($name) : null;
            if ($name !== null && filter_var($name, FILTER_VALIDATE_IP) === false && ! $this->isTaken($name, $server)
                && array_filter(array_column($entries, 'domain'), fn ($d) => str_ends_with($name, '.'.$d)) !== []) {
                $proved[] = $name;
            }
        }

        return array_values(array_unique($proved));
    }

    /** Is this a mail domain of this box, or one that another path carries? */
    private function isTaken(string $domain, string $server): bool
    {
        if (in_array($domain, $this->domains->all(), true)) {
            return true;
        }
        foreach ($this->live('carrier')->where('peer_server_id', '!=', $server)->get(['domains']) as $row) {
            if (in_array($domain, self::carried($row), true)) {
                return true;
            }
        }

        return false;
    }

    // ── Upkeep ───────────────────────────────────────────────────────────────────────────────

    /** Runs before each write of the mail settings files: sends what is owed, asks again when something changed, checks proofs each day. */
    public function refresh(): void
    {
        if (! $this->way->ready()) {
            return;
        }
        $this->deliverEnds();
        $before = $this->way->mxHosts();
        foreach ($this->live('client')->get() as $row) {
            if ($this->peer((string) $row->peer_server_id) === null) {
                $this->close($row, false);

                continue;
            }
            $day = $row->checked_at === null || now()->subDay()->greaterThan($row->checked_at);
            if ($row->status === 'asked' || $day || $row->sent_hash !== $this->sentHash($this->hashable($row))) {
                $this->send($row);
            }
        }
        $this->follow($before);
        foreach ($this->live('carrier')->where('status', 'active')->get() as $row) {
            if ($this->peer((string) $row->peer_server_id) === null) {
                $this->close($row, false);

                continue;
            }
            if ($row->checked_at !== null && now()->subDay()->lessThan($row->checked_at)) {
                continue;
            }
            $kept = json_decode((string) $row->domains, true) ?: [];
            // A DNS that does not answer changes nothing. A key that is gone ends the right of that domain.
            $entries = array_values(array_filter(MailDomainClaims::clean($kept['entries'] ?? []), fn ($e) => $this->claims->verdict($e, (string) $row->peer_server_id) !== false));
            if ($entries === []) {
                $this->close($row, true);
            } else {
                DB::table('node_mail_paths')->where('id', $row->id)->update(['checked_at' => now(), 'updated_at' => now(),
                    'domains' => json_encode(['names' => $this->names($entries, $kept['names'] ?? [], (string) $row->peer_server_id), 'entries' => $entries])]);
            }
        }
    }

    // ── What the mail server and the tunnel need ─────────────────────────────────────────────

    /**
     * The settings files of the path, for NodeMailConfig. A file with no text is removed.
     *
     * @return array<string, ?string>
     */
    public function files(): array
    {
        $files = ['path.env' => null, 'path_certs' => null, 'path_policy' => null, 'path_domains' => null, 'path_transport' => null, 'path_recipients' => null, 'path_senders' => null];
        if (! $this->way->ready() || ! $this->settings->enabled() || self::certificate($this->dir()) === null) {
            return $files;
        }
        $certs = $policy = $domains = $transport = $recipients = $senders = [];
        $classes = [];
        $next = '';
        foreach ($this->live('client')->where('status', 'active')->get() as $row) {
            $next = self::nextHop($row);
            $certs[] = $row->peer_fingerprint.' path_in';
            $policy[] = $next.' fingerprint match='.$row->peer_fingerprint;
        }
        foreach ($next === '' ? $this->live('carrier')->where('status', 'active')->orderBy('local_port')->limit(500)->get() : [] as $row) {
            $class = 'path_'.(int) $row->local_port;
            $hop = self::nextHop($row);
            $classes[] = $class;
            $certs[] = $row->peer_fingerprint.' '.$class;
            $policy[] = $hop.' fingerprint match='.$row->peer_fingerprint;
            foreach (self::carried($row) as $name) {
                $domains[] = $name;
                $transport[] = $name.' cga-path:'.$hop;
                $recipients[] = $name.' path_rcpt';
                // One file for all boxes: the class of a box, and the domain it may send from.
                $senders[] = $class.' '.$name;
            }
        }
        if ($certs === []) {
            return $files;
        }
        $text = fn (array $lines) => $lines === [] ? null : implode("\n", $lines)."\n";

        return ['path.env' => "PATH_NEXT='".$next."'\nPATH_CLASSES='".implode(' ', $classes)."'\n", 'path_certs' => $text($certs), 'path_policy' => $text($policy),
            'path_domains' => $text($domains), 'path_transport' => $text($transport), 'path_recipients' => $text($recipients), 'path_senders' => $text($senders)];
    }

    /**
     * The streams the relay tunnel hands on for the mail paths that use it (RelayPlan writes them): mail that
     * comes out of the tunnel goes to the mail server of this box; mail the mail server sends to the local
     * port goes through the tunnel to the other box.
     *
     * @return list<array{name: string, bind: string, to: string}>
     */
    public function tunnelStreams(): array
    {
        if (! $this->way->ready() || ! $this->settings->enabled()) {
            return [];
        }
        $out = [];
        foreach ($this->live('client')->orWhere(fn ($q) => $q->where('role', 'carrier')->where('status', 'active'))->orderBy('local_port')->limit(500)->get() as $row) {
            $tunnel = $row->status === 'active' && $row->way === 'tunnel' ? $this->tunnelRow($row->role === 'client' ? 'client' : 'relay', (string) $row->peer_server_id) : null;
            if ($tunnel === null) {
                continue;
            }
            $out['in'] = ['name' => 'mail_in', 'bind' => $tunnel->my_address.':'.self::INNER_PORT, 'to' => (string) config('nodemail.host', 'mail').':'.self::INNER_PORT];
            $out[] = ['name' => 'mail_'.(int) $row->local_port, 'bind' => ':'.(int) $row->local_port, 'to' => $tunnel->peer_address.':'.self::INNER_PORT];
        }

        return array_values($out);
    }

    /** Where the mail server connects for the other box, in the form the mail server reads. */
    private static function nextHop(object $row): string
    {
        return $row->way === 'tunnel' ? '['.self::TUNNEL_HOST.']:'.(int) $row->local_port : '['.$row->peer_host.']:'.(int) $row->peer_port;
    }

    /**
     * The certificate this box shows on the path, made one time. Its key is a file only this box reads.
     *
     * @return array{certificate: string, fingerprint: string}|null
     */
    public static function certificate(string $dir): ?array
    {
        $crt = $dir.DIRECTORY_SEPARATOR.'path.crt';
        $key = $dir.DIRECTORY_SEPARATOR.'path.key';
        if (! is_file($crt) || ! is_file($key)) {
            if ((! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) || ! function_exists('openssl_csr_new')) {
                return null;
            }
            $pair = @openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            $csr = $pair === false ? false : @openssl_csr_new(['commonName' => 'mail-path'], $pair, ['digest_alg' => 'sha256']);
            $x509 = $csr === false ? false : @openssl_csr_sign($csr, null, $pair, 7300, ['digest_alg' => 'sha256'], random_int(1, PHP_INT_MAX));
            $certText = $keyText = '';
            if ($x509 === false || ! openssl_x509_export($x509, $certText) || ! openssl_pkey_export($pair, $keyText)) {
                return null;
            }
            @touch($key);
            @chmod($key, 0640);
            if (@file_put_contents($key, $keyText) === false || @file_put_contents($crt, $certText) === false) {
                return null;
            }
        }
        $text = (string) @file_get_contents($crt);
        $hex = @openssl_x509_fingerprint($text, 'sha256');

        return is_string($hex) && strlen($hex) === 64 ? ['certificate' => $text, 'fingerprint' => strtoupper(implode(':', str_split($hex, 2)))] : null;
    }

    // ── What the page shows ──────────────────────────────────────────────────────────────────

    /** @return array{paths: list<array<string, mixed>>, boxes: list<array{id: string, name: string, tunnel: bool}>, host: ?string} */
    public function state(): array
    {
        if (! $this->way->ready()) {
            return ['paths' => [], 'boxes' => [], 'host' => null];
        }
        $paths = DB::table('node_mail_paths')->whereIn('status', self::LIVE)->orderBy('created_at')->limit(200)->get()->map(fn ($r) => [
            'id' => (string) $r->id, 'role' => $r->role, 'box' => (string) ($r->peer_name ?: $r->peer_server_id), 'status' => $r->status, 'way' => $r->way,
            'domains' => self::carried($r), 'mail_host' => $r->peer_mail_host, 'note' => self::noteWords($r->note),
        ])->all();

        return ['paths' => $paths, 'boxes' => $this->boxes(), 'host' => $this->ownHost()];
    }

    /** @return list<array{id: string, name: string, tunnel: bool}> the linked boxes, and which have a relay tunnel with this one */
    public function boxes(): array
    {
        if (! Schema::hasTable('federation_peers')) {
            return [];
        }
        $tunnels = Schema::hasTable('node_relays') ? DB::table('node_relays')->where('status', 'active')->pluck('peer_server_id')->map(fn ($v) => (string) $v)->all() : [];

        return FederationPeer::query()->orderBy('name')->limit(200)->get()->filter(fn ($p) => $p->isTrusted() && trim((string) $p->url) !== '')
            ->map(fn ($p) => ['id' => (string) $p->server_id, 'name' => (string) ($p->name ?: $p->server_id), 'tunnel' => in_array((string) $p->server_id, $tunnels, true)])->values()->all();
    }

    // ── Small helpers ────────────────────────────────────────────────────────────────────────

    /** @return list<string> */
    public static function carried(object $row): array
    {
        $kept = json_decode((string) $row->domains, true);
        $names = is_array($kept) ? ($kept['names'] ?? $kept) : [];

        return array_values(array_filter((array) $names, 'is_string'));
    }

    private function notReady(): ?string
    {
        return match (true) {
            ! $this->way->ready() => __('This box needs its database update first.'),
            ! $this->settings->enabled() => __('Switch the mail server of this box on first.'),
            default => null,
        };
    }

    private function ownHost(): ?string
    {
        $saved = PublicAccess::host((string) ($this->settings->row()->path_host ?? ''));
        if ($saved !== null) {
            return $saved;
        }
        $row = app(PublicAccess::class)->row();

        // A tunnel name of a provider carries web pages only, so it is no address for mail.
        return ($row !== null && $row->method === 'address' ? PublicAccess::host((string) $row->public_host) : null) ?? $this->zone->ipv4();
    }

    private function dir(): string
    {
        return storage_path((string) config('nodemail.dir', 'app/mail'));
    }

    private function live(string $role): \Illuminate\Database\Query\Builder
    {
        return DB::table('node_mail_paths')->where('role', $role)->whereIn('status', self::LIVE);
    }

    private function row(string $role, string $serverId): ?object
    {
        return DB::table('node_mail_paths')->where('role', $role)->where('peer_server_id', $serverId)->first();
    }

    private function keep(string $role, string $serverId, array $values): void
    {
        $row = $this->row($role, $serverId);
        $values += ['updated_at' => now()];
        if ($row !== null) {
            DB::table('node_mail_paths')->where('id', $row->id)->update($values);
        } else {
            DB::table('node_mail_paths')->insert($values + ['id' => (string) Str::uuid(), 'role' => $role, 'peer_server_id' => $serverId, 'created_at' => now()]);
        }
    }

    /** Keeps why the path is not active. A box that did not answer leaves an active path as it is. */
    private function note(object $row, string $note, bool $stop = true): string
    {
        DB::table('node_mail_paths')->where('id', $row->id)->update(['note' => $note, 'updated_at' => now()] + ($stop ? ['status' => 'asked'] : []));

        return (string) self::noteWords($note);
    }

    private function freePort(): int
    {
        return max(self::FIRST_LOCAL_PORT, (int) DB::table('node_mail_paths')->max('local_port') + 1);
    }

    private function peer(string $serverId): ?FederationPeer
    {
        $peer = Str::isUuid($serverId) ? FederationPeer::query()->where('server_id', $serverId)->first() : null;

        return $peer !== null && $peer->isTrusted() && trim((string) $peer->url) !== '' ? $peer : null;
    }

    private function tunnelRow(string $role, string $serverId): ?object
    {
        $row = Schema::hasTable('node_relays') ? DB::table('node_relays')->where('role', $role)->where('peer_server_id', $serverId)->where('status', 'active')->first() : null;
        $ip = fn ($v) => filter_var($v, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;

        return $row !== null && $ip($row->my_address) && $ip($row->peer_address) ? $row : null;
    }

    private function hashable(object $row): array
    {
        return ['way' => $row->way, 'fingerprint' => self::certificate($this->dir())['fingerprint'] ?? '', 'port' => self::port(), 'host' => $row->way === 'tls' ? (string) $this->ownHost() : '',
            'names' => array_slice($this->domains->all(), 0, self::MAX_DOMAINS)];
    }

    private function sentHash(array $p): string
    {
        return hash('sha256', (string) json_encode([$p['way'], $p['fingerprint'], $p['port'], $p['host'], $p['names']]));
    }

    private static function fingerprint(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^(?:[0-9A-F]{2}:){31}[0-9A-F]{2}$/D', $v) === 1 ? $v : null;
    }

    /** Does this address lead outside the home? A name counts only when each address it gives does. */
    private static function outside(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return NetworkCheck::isPublic($host);
        }
        $found = app()->bound('nodemail.resolve') ? app('nodemail.resolve')($host) : (@gethostbynamel($host) ?: []);

        return $found !== [] && array_filter($found, fn ($ip) => ! NetworkCheck::isPublic($ip)) === [];
    }

    /** @return array{0: int, 1: array<string, mixed>}|null null when the box did not answer */
    private function tell(string $serverId, array $payload): ?array
    {
        $peer = $this->peer($serverId);
        if ($peer === null) {
            return null;
        }
        try {
            $r = $this->client->post((string) $peer->url, self::WIRE_PATH, $payload);

            return [$r->status(), (array) $r->json()];
        } catch (\Throwable) {
            return null;
        }
    }
}
