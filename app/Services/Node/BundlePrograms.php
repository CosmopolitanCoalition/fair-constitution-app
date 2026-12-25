<?php

namespace App\Services\Node;

use App\Services\Matrix\Bridges\BoxBridges;
use App\Services\Matrix\Bridges\BridgeCatalog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0526 - the programs that some bundles run on the box beside this app, each from one compose
 * profile in docker-compose.yml. This class is the one owner of their requests, their health and
 * their memory and disk figures.
 *
 * The web process never runs docker. A request is a row in node_bundle_requests. A step on the
 * host takes the row through `php artisan node:bundle-host claim`, starts or stops the containers,
 * and writes the result back through `php artisan node:bundle-host report`.
 * scripts/ops/bundle_supervisor.py is that host step. The node operator runs it, or a timer does.
 *
 * Stopping a program stops its containers only. The containers, their data folders and their
 * settings stay, so starting it again brings back the same data.
 *
 * Memory and disk come from measurement: the newest sample of each container in
 * node_measure_samples, written by `node:measure` or by a host report. Only when a container was
 * never measured is the estimate below shown, and it is marked as an estimate. No fixed limit
 * refuses a start: the page shows the figures next to what the host has.
 */
class BundlePrograms
{
    public const TABLE = 'node_bundle_requests';

    public const ACTIONS = ['start', 'stop', 'check'];

    /** What the host may report as the health of one container. "none" means the container has no health check of its own. */
    public const HEALTH = ['healthy', 'unhealthy', 'starting', 'none', 'missing'];

    /**
     * Every program. "profile" is the compose profile and "services" the compose services it starts.
     * "folders" are its data folders, relative to the application folder; they are never deleted.
     * "probe" is the address inside the box network where this app can ask whether it answers, or
     * null when the program only connects outward. "bundles" are ids in Bundles::CATALOG that use it.
     * "estimate_mb" is shown only while no measurement exists.
     * "prepare" (optional) names a fixed step the host runs before a start. The host step maps the
     * name to fixed words (scripts/ops/bundle_supervisor.py, PREPARE) and refuses any other name.
     */
    public const PROGRAMS = [
        'stream_server' => [
            'name' => 'Stream server',
            'note' => 'Sends a live room out to a streaming service.',
            'profile' => 'broadcast',
            'services' => ['mediamtx'],
            'folders' => ['storage/app/broadcast'],
            'probe' => ['host' => 'mediamtx', 'port' => 1935],
            'bundles' => ['streaming'],
            'estimate_mb' => 300,
        ],
        // Setup flow W-0771: chat and calls. The chat server (matrix) and its sign-in service (mas).
        // A start first runs `php artisan matrix:setup`, which keeps every secret the box already has
        // and fills only the missing ones, then starts the two services. Wave V2 (W-0781): each
        // compose service has one owner program. The call server (livekit) belongs to call_server;
        // a start of chat_calls asks for a start of call_server too ("with"), and a stop of
        // chat_calls leaves the call server running. matrix and mas carry the voice profile in
        // docker-compose.yml, so a plain `docker compose up -d` of a later installer run does not
        // start them again after a stop.
        'chat_calls' => [
            'name' => 'Chat and calls',
            'note' => 'Carries the chat rooms and the sign-in to them. It starts the call server with it.',
            'profile' => 'voice',
            'services' => ['matrix', 'mas'],
            'folders' => [],
            'probe' => ['host' => 'matrix', 'port' => 8008],
            'bundles' => [],
            'estimate_mb' => 300,
            'prepare' => 'matrix_setup',
            'with' => ['call_server'],
        ],
        'call_server' => [
            'name' => 'Calls and video rooms',
            'note' => 'Carries the sound and video of calls and rooms.',
            'profile' => 'voice',
            'services' => ['livekit'],
            'folders' => [],
            'probe' => ['host' => 'livekit', 'port' => 7880],
            'bundles' => [],
            'estimate_mb' => 128,
        ],
        'tunnel' => [
            'name' => 'Tunnel',
            'note' => 'Makes this box reachable from outside your home without an open port.',
            'profile' => 'tunnel',
            'services' => ['tunnel'],
            'folders' => ['storage/app/tunnel'],
            'probe' => null,
            'bundles' => ['node_care'],
            'estimate_mb' => 50,
            // W-0616: a start first writes the token the owner saved into the file the tunnel reads.
            'prepare' => 'tunnel_token',
        ],
        // W-1118: a caller on a telephone joins a call of the box with a code (App\Services\Rooms\PhoneRooms). A start writes
        // the settings (`php artisan node:phone-calls`) and then asks for the call server, which starts again with them.
        'phone_calls' => [
            'name' => 'Calls by telephone',
            'note' => 'People join a call of this box from any telephone, with a code. It needs a Twilio number and an outside address.',
            'profile' => 'phone',
            'services' => ['phone_stream', 'livekit_sip'],
            'folders' => [],
            'probe' => ['host' => 'phone_stream', 'port' => 8766],
            'bundles' => [],
            'estimate_mb' => 150,
            'prepare' => 'phone_calls',
            'with' => ['call_server'],
        ],
        'relay' => [
            'name' => 'Relay to another box',
            'note' => 'A private tunnel between this box and a box that relays for it.',
            'profile' => 'relay',
            'services' => ['relay'],
            'folders' => ['storage/app/relay'],
            'probe' => null,
            'bundles' => [],
            'estimate_mb' => 40,
        ],
        // W-0673: port 443 on the home network. The TLS service serves each name that has a certificate on this box.
        'direct_path' => [
            'name' => 'Secure address at home',
            'note' => 'Answers on port 443 with the certificates of this box, so phones and computers at home reach it directly.',
            'profile' => 'tls',
            'services' => ['tlsproxy'],
            'folders' => [],
            'probe' => ['host' => 'tlsproxy', 'port' => 443],
            'bundles' => [],
            'estimate_mb' => 20,
        ],
        // Lane node-mail (W-0501): Postfix in its own container. It takes mail for the node's domains only and hands it to the app.
        'mail_server' => [
            'name' => 'Mail server',
            'note' => 'Takes mail for the domains of this box and sends the mail people approved.',
            'profile' => 'mail',
            'services' => ['mail'],
            'folders' => ['storage/app/mail'],
            'probe' => ['host' => 'mail', 'port' => 25],
            'bundles' => ['node_mail'],
            'estimate_mb' => 60,
        ],
        // Lane home-shares (W-0729): the home file share. The server runs beside the app; this app cannot reach its port.
        'file_share' => [
            'name' => 'Home file share',
            'note' => 'Lets the computers and phones of your home open your own folder and your household folder.',
            'profile' => 'folders',
            'services' => ['folders'],
            'folders' => ['storage/app/folders-config'],
            'probe' => null,
            'bundles' => ['folders'],
            'estimate_mb' => 60,
        ],
        // W-1112: the meeting point of the private network (Headscale). A start first writes its settings; the host step then makes the key the app directs it with.
        'meeting_point' => [
            'name' => 'Meeting point',
            'note' => 'Helps the linked boxes find each other on the private network, and carries their traffic when there is no direct way.',
            'profile' => 'meeting',
            'services' => ['meeting'],
            'folders' => ['storage/app/meeting'],
            'probe' => ['host' => 'meeting', 'port' => 8080],
            'bundles' => [],
            'estimate_mb' => 100,
            'prepare' => 'meeting_files',
        ],
        // W-1112: the client of the private network and the guard behind it, which lets signed messages of linked boxes in and nothing else.
        'private_net' => [
            'name' => 'Private network',
            'note' => 'Brings this box onto the private network of the boxes it is linked with. It opens no port.',
            'profile' => 'private-net',
            'services' => ['private-net', 'private-net-pass'],
            'folders' => ['storage/app/private-net'],
            'probe' => null,
            'bundles' => [],
            'estimate_mb' => 60,
            'prepare' => 'private_net_files',
        ],
        // W-1112: linked boxes that nobody can reach from outside come in through this box. The two parts pass encrypted streams on and hold no key.
        'entry' => [
            'name' => 'Way in for linked boxes',
            'note' => 'Visitors reach a linked box through this box. This box passes the encrypted traffic on and cannot open it.',
            'profile' => 'entry',
            'services' => ['entry-way', 'entry-pass'],
            'folders' => ['storage/app/entry'],
            'probe' => null,
            'bundles' => [],
            'estimate_mb' => 60,
            'prepare' => 'private_net_files',
        ],
        // Row W-1115: DocuSeal. It publishes no port. The page /node/signing connects it (Signing\SigningProgram).
        'signing' => [
            'name' => 'Signing program',
            'note' => 'Lets people sign an agreement on their phone and keeps the signed PDF with its audit trail.',
            'profile' => 'signing',
            'services' => ['signing'],
            'folders' => ['storage/app/signing'],
            'probe' => ['host' => 'signing', 'port' => 3000],
            'bundles' => ['signing'],
            'estimate_mb' => 400,
        ],
        // W-1118: the bridges to outside chats (App\Services\Matrix\Bridges\BridgeCatalog holds their facts). Each is the
        // unchanged container of its makers, under the licence AGPL-3.0. A start first runs `php artisan matrix:setup
        // --bridge=<service>`, which makes its registration, its settings and its database, and asks for the chat server too.
        'bridge_whatsapp' => [
            'name' => 'WhatsApp bridge',
            'note' => 'Brings the WhatsApp chats of a person into the chats of this box.',
            'profile' => 'bridges',
            'services' => ['bridge-whatsapp'],
            'folders' => ['storage/app/bridge-whatsapp'],
            'probe' => ['host' => 'bridge-whatsapp', 'port' => 29318],
            'bundles' => [],
            'estimate_mb' => 120,
            'prepare' => 'bridge_whatsapp',
            'with' => ['chat_calls'],
        ],
        'bridge_signal' => [
            'name' => 'Signal bridge',
            'note' => 'Brings the Signal chats of a person into the chats of this box.',
            'profile' => 'bridges',
            'services' => ['bridge-signal'],
            'folders' => ['storage/app/bridge-signal'],
            'probe' => ['host' => 'bridge-signal', 'port' => 29328],
            'bundles' => [],
            'estimate_mb' => 120,
            'prepare' => 'bridge_signal',
            'with' => ['chat_calls'],
        ],
        'bridge_telegram' => [
            'name' => 'Telegram bridge',
            'note' => 'Brings the Telegram chats of a person into the chats of this box.',
            'profile' => 'bridges',
            'services' => ['bridge-telegram'],
            'folders' => ['storage/app/bridge-telegram'],
            'probe' => ['host' => 'bridge-telegram', 'port' => 29317],
            'bundles' => [],
            'estimate_mb' => 120,
            'prepare' => 'bridge_telegram',
            'with' => ['chat_calls'],
        ],
        'bridge_discord' => [
            'name' => 'Discord bridge',
            'note' => 'Brings a Discord server or the Discord chats of a person into the chats of this box.',
            'profile' => 'bridges',
            'services' => ['bridge-discord'],
            'folders' => ['storage/app/bridge-discord'],
            'probe' => ['host' => 'bridge-discord', 'port' => 29334],
            'bundles' => [],
            'estimate_mb' => 120,
            'prepare' => 'bridge_discord',
            'with' => ['chat_calls'],
        ],
        // Work row W-1119: a stream of OBS, a camera or another box as a tile in a call. A start also gives the call server
        // its queue (LIVEKIT_REDIS_HOST in .env), so the call server starts anew and the calls of that moment end.
        'streams_in' => [
            'name' => 'Streams into calls',
            'note' => 'Shows a stream of OBS, a camera or another box in a call. The first start ends the calls that run at that moment.',
            'profile' => 'streams-in',
            'services' => ['stream_ingress'],
            'folders' => [],
            'probe' => null,
            'bundles' => [],
            'estimate_mb' => 300,
            'with' => ['stream_server', 'call_server'],
        ],
    ];

    /** How many past requests of one program the page shows. */
    private const HISTORY_ROWS = 5;

    /** How long the probe waits for an answer, in seconds. */
    private const PROBE_SECONDS = 1.5;

    private ?bool $hasTable = null;

    private ?bool $hasSamples = null;

    /** @return array<string, mixed>|null one program with its id, or null when it does not exist */
    public static function find(string $id): ?array
    {
        return isset(self::PROGRAMS[$id]) ? ['id' => $id] + \App\Support\Words::of(self::PROGRAMS[$id], ['name', 'note']) : null;
    }

    /**
     * Each compose service and the one program that owns it. A service named by two programs
     * would let a stop of one program stop the other one's service.
     *
     * @return array<string, list<string>> service => the programs that name it
     */
    public static function owners(): array
    {
        $out = [];
        foreach (self::PROGRAMS as $id => $program) {
            foreach ($program['services'] as $service) {
                $out[$service][] = $id;
            }
        }

        return $out;
    }

    /** @return list<string> the programs a start of this program starts too */
    public static function with(string $programId): array
    {
        return array_values(array_filter((array) (self::PROGRAMS[$programId]['with'] ?? []), fn ($id) => isset(self::PROGRAMS[$id]) && $id !== $programId));
    }

    /** @return list<string> the ids of the programs a bundle uses */
    public static function forBundle(string $bundleId): array
    {
        $out = [];
        foreach (self::PROGRAMS as $id => $program) {
            if (in_array($bundleId, $program['bundles'], true)) {
                $out[] = $id;
            }
        }

        return $out;
    }

    /** True when this node has the table for the requests. */
    public function ready(): bool
    {
        // Only a yes is kept, so a box updated while this object lives sees the table.
        if ($this->hasTable === true) {
            return true;
        }

        return Schema::hasTable(self::TABLE) ? ($this->hasTable = true) : false;
    }

    /**
     * Records a request for the host step. A request that still waits for the same program is
     * replaced, so the latest wish counts and the host does not start and stop in a row.
     * Returns a sentence when it cannot be recorded, else null.
     */
    public function request(string $programId, string $action, ?string $byUserId, string $via = 'page', ?\DateTimeInterface $at = null): ?string
    {
        if (self::find($programId) === null) {
            return __('That program does not exist.');
        }
        if (! in_array($action, self::ACTIONS, true)) {
            return __('That choice does not exist.');
        }
        if (! $this->ready()) {
            return __('This box needs a database update before that can be saved.');
        }
        // W-1118: a bridge that lacks a value its makers ask for is not started; the sentence says what to do.
        $bridge = $action === 'start' ? BridgeCatalog::ofProgram($programId) : null;
        if ($bridge !== null && ($lacks = app(BoxBridges::class)->missing($bridge)) !== null) {
            return $lacks;
        }
        $now = $at === null ? now() : \Illuminate\Support\Carbon::instance($at);
        $waiting = DB::table(self::TABLE)->where('program', $programId)->where('status', 'pending')->orderByDesc('requested_at')->first(['id', 'action']);
        if ($waiting !== null) {
            // A check changes nothing on the host, so it never replaces a waiting start or stop.
            // The host reports what it sees after that start or stop anyway.
            if ($action === 'check' && $waiting->action !== 'check') {
                return null;
            }
            DB::table(self::TABLE)->where('id', $waiting->id)->update([
                'action' => $action, 'via' => $via, 'requested_by' => $byUserId, 'requested_at' => $now, 'updated_at' => $now,
            ]);
            $this->startWith($programId, $action, $byUserId, $via, $now);

            return null;
        }
        DB::table(self::TABLE)->insert([
            'id' => (string) Str::uuid(), 'program' => $programId, 'action' => $action, 'status' => 'pending', 'via' => $via,
            'requested_by' => $byUserId, 'requested_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->startWith($programId, $action, $byUserId, $via, $now);

        return null;
    }

    /**
     * A start of a program asks for a start of the programs it needs. A stop never stops them.
     * Each such request is one second later, so the host takes the asked program first.
     */
    private function startWith(string $programId, string $action, ?string $byUserId, string $via, \DateTimeInterface $at): void
    {
        if ($action !== 'start') {
            return;
        }
        $next = \Illuminate\Support\Carbon::instance($at);
        foreach (self::with($programId) as $other) {
            $next = $next->copy()->addSecond();
            $this->request($other, 'start', $byUserId, $via, $next);
        }
    }

    /**
     * The host step takes the oldest waiting request. It is marked as being carried out.
     * Returns the plan the host needs, or null when nothing waits.
     *
     * @return array<string, mixed>|null
     */
    public function claim(?int $leaseSeconds = null): ?array
    {
        if (! $this->ready()) {
            return null;
        }
        $lease = $leaseSeconds !== null && $leaseSeconds > 0 && $this->hasLease() ? $leaseSeconds : null;

        return DB::transaction(function () use ($lease) {
            $now = now();
            $row = null;
            // Programs whose request another host step holds now. Their waiting rows stay waiting.
            $held = $this->hasLease()
                ? DB::table(self::TABLE)->where('status', 'running')->where('lease_until', '>', $now)->distinct()->pluck('program')->all()
                : [];
            // A waiting row of a program this version does not know is closed, so it never holds up the rows behind it.
            for ($i = 0; $i < 50; $i++) {
                $row = DB::table(self::TABLE)->where('status', 'pending')->whereNotIn('program', $held)->orderBy('requested_at')->lockForUpdate()->first();
                if ($row === null || self::find((string) $row->program) !== null) {
                    break;
                }
                DB::table(self::TABLE)->where('id', $row->id)->update(['status' => 'failed', 'message' => __('That program does not exist.'), 'finished_at' => $now, 'updated_at' => $now]);
                $row = null;
            }
            if ($row === null) {
                return null;
            }
            // One host step works on a program at a time. A request of this program that a host step
            // took and no longer holds (its time ran out, or it named no time) is closed here, so the
            // page does not show it as being carried out for ever. A request held now is never closed.
            DB::table(self::TABLE)->where('program', $row->program)->where('status', 'running')
                ->when($this->hasLease(), fn ($q) => $q->where(fn ($w) => $w->whereNull('lease_until')->orWhere('lease_until', '<=', $now)))
                ->update([
                    'status' => 'failed', 'message' => __('The host step took this request and did not report back.'), 'finished_at' => $now, 'updated_at' => $now,
                ]);
            $take = ['status' => 'running', 'picked_at' => $now, 'updated_at' => $now];
            if ($lease !== null) {
                $take['lease_until'] = $now->copy()->addSeconds($lease);
            }
            $taken = DB::table(self::TABLE)->where('id', $row->id)->where('status', 'pending')->update($take);
            if ($taken !== 1) {
                return null;
            }

            return ['id' => (string) $row->id, 'action' => (string) $row->action] + self::plan((string) $row->program);
        });
    }

    private ?bool $hasLeaseColumn = null;

    /** True when the requests table has the lease column. Only a yes is kept. */
    private function hasLease(): bool
    {
        if ($this->hasLeaseColumn === true) {
            return true;
        }
        $has = $this->ready() && Schema::hasColumn(self::TABLE, 'lease_until');

        return $has ? ($this->hasLeaseColumn = true) : false;
    }

    /** The names of the fixed steps a host may run before a start. The host step holds the same list. */
    public const PREPARE = ['matrix_setup', 'tunnel_token', 'meeting_files', 'private_net_files', 'bridge_whatsapp', 'bridge_signal', 'bridge_telegram', 'bridge_discord', 'phone_calls'];

    /**
     * What the host needs for one program: the compose profile, the services and the data folders,
     * and the name of the fixed step to run before a start, when the program has one.
     *
     * @return array{program: string, profile: string, services: list<string>, folders: list<string>, prepare?: string}
     */
    public static function plan(string $programId): array
    {
        $program = self::PROGRAMS[$programId];
        $plan = ['program' => $programId, 'profile' => $program['profile'], 'services' => $program['services'], 'folders' => $program['folders']];
        if (isset($program['prepare']) && in_array($program['prepare'], self::PREPARE, true)) {
            $plan['prepare'] = $program['prepare'];
        }

        return $plan;
    }

    /** @return list<array{program: string, profile: string, services: list<string>, folders: list<string>, prepare?: string}> every program's plan */
    public static function plans(): array
    {
        return array_map(fn ($id) => self::plan($id), array_keys(self::PROGRAMS));
    }

    /**
     * Stores what the host step did and saw. With a request id the request is closed. With no id
     * the host reports on its own timer, and a done "check" row is written.
     * The memory of each container and the size of the data folders are stored as measurements.
     * Returns a sentence when the report cannot be stored, else null.
     *
     * @param  array<string, mixed>  $state  what the host saw, see clean()
     */
    public function report(?string $requestId, ?string $programId, bool $ok, string $message, array $state): ?string
    {
        if (! $this->ready()) {
            return __('This box needs a database update before that can be saved.');
        }
        $now = now();
        $message = mb_substr(trim($message), 0, 300);
        if ($requestId !== null) {
            $row = DB::table(self::TABLE)->where('id', $requestId)->first();
            if ($row === null) {
                return __('That request does not exist.');
            }
            if (! in_array($row->status, ['pending', 'running'], true)) {
                return __('That request is already closed.');
            }
            $programId = (string) $row->program;
            $clean = $this->clean($programId, $state);
            DB::table(self::TABLE)->where('id', $requestId)->update([
                'status' => $ok ? 'done' : 'failed', 'message' => $message === '' ? null : $message,
                'state' => json_encode($clean), 'picked_at' => $row->picked_at ?? $now, 'finished_at' => $now, 'updated_at' => $now,
            ]);
        } else {
            if ($programId === null || self::find($programId) === null) {
                return __('That program does not exist.');
            }
            $clean = $this->clean($programId, $state);
            // Only the newest timer report of a program is kept. A row a person asked for is never removed here.
            DB::table(self::TABLE)->where('program', $programId)->where('via', 'host')->delete();
            DB::table(self::TABLE)->insert([
                'id' => (string) Str::uuid(), 'program' => $programId, 'action' => 'check', 'status' => $ok ? 'done' : 'failed', 'via' => 'host',
                'requested_by' => null, 'message' => $message === '' ? null : $message, 'state' => json_encode($clean),
                'requested_at' => $now, 'picked_at' => $now, 'finished_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $this->storeSamples($programId, $clean, $now);

        return null;
    }

    /**
     * Keeps only what belongs to the program: its own services and folders, with values of a known shape.
     *
     * @param  array<string, mixed>  $state
     * @return array{services: array<string, array{running: bool, health: string, memory: ?string, processes: ?int}>, folders: array<string, int>}
     */
    public function clean(string $programId, array $state): array
    {
        $program = self::PROGRAMS[$programId];
        $services = [];
        foreach ($program['services'] as $service) {
            $seen = $state['services'][$service] ?? null;
            if (! is_array($seen)) {
                $services[$service] = ['running' => false, 'health' => 'missing', 'memory' => null, 'processes' => null];

                continue;
            }
            $health = (string) ($seen['health'] ?? 'none');
            $memory = isset($seen['memory']) && is_string($seen['memory']) ? mb_substr(trim($seen['memory']), 0, 40) : null;
            $processes = $seen['processes'] ?? null;
            $services[$service] = [
                'running' => (bool) ($seen['running'] ?? false),
                'health' => in_array($health, self::HEALTH, true) ? $health : 'none',
                'memory' => $memory === '' ? null : $memory,
                'processes' => is_numeric($processes) && (int) $processes >= 0 ? (int) $processes : null,
            ];
        }
        $folders = [];
        foreach ($program['folders'] as $folder) {
            $bytes = $state['folders'][$folder] ?? null;
            if (is_numeric($bytes) && (int) $bytes >= 0) {
                $folders[$folder] = (int) $bytes;
            }
        }

        return ['services' => $services, 'folders' => $folders];
    }

    /**
     * Stores the memory of each running container and the size of the data folders in the table of
     * the node measurement, so the page and the node health page read one source.
     *
     * @param  array{services: array<string, array<string, mixed>>, folders: array<string, int>}  $clean
     */
    private function storeSamples(string $programId, array $clean, Carbon $at): void
    {
        $this->hasSamples ??= Schema::hasTable(NodeMeasure::TABLE);
        if (! $this->hasSamples) {
            return;
        }
        $rows = [];
        foreach ($clean['services'] as $service => $seen) {
            if (! $seen['running'] || $seen['memory'] === null) {
                continue;
            }
            $parts = explode('/', $seen['memory']);
            $used = NodeMeasure::bytes($parts[0] ?? '');
            if ($used === null) {
                continue;
            }
            $limit = NodeMeasure::bytes($parts[1] ?? '');
            $rows[] = ['service' => $service, 'memory_bytes' => $used, 'memory_kind' => 'measured', 'memory_limit_bytes' => $limit ?: null, 'processes' => $seen['processes'], 'disk_bytes' => null];
        }
        if ($clean['folders'] !== []) {
            // The data folders belong to the program. Their size is stored on the row of its first service.
            $rows[] = ['service' => self::PROGRAMS[$programId]['services'][0], 'memory_bytes' => null, 'memory_kind' => null, 'memory_limit_bytes' => null, 'processes' => null,
                'disk_bytes' => array_sum($clean['folders'])];
        }
        foreach ($rows as $row) {
            DB::table(NodeMeasure::TABLE)->insert($row + ['id' => (string) Str::uuid(), 'source' => 'bundle', 'detail' => null, 'sampled_at' => $at]);
        }
    }

    /**
     * The memory and disk of one program. Memory is the sum of the newest measured memory of each of
     * its containers. When one container was never measured the estimate is shown instead, marked
     * "estimate". Disk is the newest measured size of its data folders, or null when never measured.
     *
     * @return array{memory_bytes: ?int, memory_kind: string, memory_at: ?string, disk_bytes: ?int, disk_kind: string, disk_at: ?string}
     */
    public function figures(string $programId): array
    {
        $program = self::PROGRAMS[$programId];
        $estimate = ['memory_bytes' => (int) $program['estimate_mb'] * 1048576, 'memory_kind' => 'estimate', 'memory_at' => null];
        $disk = ['disk_bytes' => null, 'disk_kind' => 'none', 'disk_at' => null];
        $this->hasSamples ??= Schema::hasTable(NodeMeasure::TABLE);
        if (! $this->hasSamples) {
            return $estimate + $disk;
        }

        $memory = 0;
        $oldest = null;
        $measured = true;
        foreach ($program['services'] as $service) {
            // One indexed read per container: the newest measured memory row.
            $row = DB::table(NodeMeasure::TABLE)->where('service', $service)->where('memory_kind', 'measured')->whereNotNull('memory_bytes')
                ->orderByDesc('sampled_at')->first(['memory_bytes', 'sampled_at']);
            if ($row === null) {
                $measured = false;
                break;
            }
            $memory += (int) $row->memory_bytes;
            $at = Carbon::parse($row->sampled_at);
            $oldest = $oldest === null || $at->lessThan($oldest) ? $at : $oldest;
        }
        $out = $measured ? ['memory_bytes' => $memory, 'memory_kind' => 'measured', 'memory_at' => $oldest?->toIso8601String()] : $estimate;

        if ($program['folders'] !== []) {
            $row = DB::table(NodeMeasure::TABLE)->where('service', $program['services'][0])->where('source', 'bundle')->whereNotNull('disk_bytes')
                ->orderByDesc('sampled_at')->first(['disk_bytes', 'sampled_at']);
            if ($row !== null) {
                $disk = ['disk_bytes' => (int) $row->disk_bytes, 'disk_kind' => 'measured', 'disk_at' => Carbon::parse($row->sampled_at)->toIso8601String()];
            }
        }

        return $out + $disk;
    }

    /**
     * The health of one program in plain sentences. It reads the newest host report and any request
     * that still waits. With $probe set, this app also asks the program on its port now.
     * "ok" is true when the host reports it running and it answers, false when something is wrong,
     * and null when a request still waits or nothing was reported yet.
     *
     * @return array{id: string, state: string, ok: ?bool, lines: list<string>, reported_at: ?string, answers: ?bool, waiting: ?array<string, mixed>}
     */
    public function health(string $programId, bool $probe = false): array
    {
        $program = self::PROGRAMS[$programId];
        $lines = [];
        $state = 'unknown';
        $reportedAt = null;
        $waiting = null;

        $last = $this->ready() ? DB::table(self::TABLE)->where('program', $programId)->whereIn('status', ['done', 'failed'])->whereNotNull('state')
            ->orderByDesc('finished_at')->first(['status', 'action', 'message', 'state', 'finished_at']) : null;
        $open = $this->ready() ? DB::table(self::TABLE)->where('program', $programId)->whereIn('status', ['pending', 'running'])
            ->orderByDesc('requested_at')->first(['id', 'status', 'action', 'requested_at', 'picked_at']) : null;

        if ($last === null) {
            $lines[] = __('The host has not reported on this program yet.');
        } else {
            $reportedAt = Carbon::parse($last->finished_at)->toIso8601String();
            $seen = json_decode((string) $last->state, true)['services'] ?? [];
            $running = array_filter($seen, fn ($s) => ! empty($s['running']));
            $unhealthy = array_filter($running, fn ($s) => ($s['health'] ?? '') === 'unhealthy');
            if ($seen !== [] && count($running) === count($seen) && $unhealthy === []) {
                $state = 'running';
                $lines[] = __('The host reports it running.');
            } elseif ($unhealthy !== []) {
                $state = 'unhealthy';
                $lines[] = __('The host reports it running, but its own health check fails.');
            } elseif ($running !== []) {
                $state = 'unhealthy';
                $lines[] = __('The host reports that some of its parts are stopped.');
            } else {
                $state = 'stopped';
                $lines[] = __('The host reports it stopped. Its data is kept.');
            }
            if ($last->status === 'failed') {
                $lines[] = __('The last request to :action it did not succeed.:value', ['action' => $last->action, 'value' => $last->message ? ' '.$last->message : '']);
            }
        }

        if ($open !== null) {
            $waiting = ['id' => (string) $open->id, 'action' => (string) $open->action, 'status' => (string) $open->status,
                'requested_at' => Carbon::parse($open->requested_at)->toIso8601String()];
            $lines[] = $open->status === 'running'
                ? __('The host is carrying out a request to :action it now.', ['action' => $open->action])
                : __('A request to :action it waits for the host step. The host step runs on the box itself.', ['action' => $open->action]);
        }

        $answers = null;
        if ($probe && $program['probe'] !== null) {
            $answers = $this->reachable((string) $program['probe']['host'], (int) $program['probe']['port']);
            $lines[] = $answers
                ? __('It answers on port :port.', ['port' => $program['probe']['port']])
                : __('It does not answer on port :port.', ['port' => $program['probe']['port']]);
        }

        $ok = match (true) {
            $open !== null, $state === 'unknown' => null,
            $state === 'running' => $answers !== false,
            default => false,
        };

        return ['id' => $programId, 'state' => $state, 'ok' => $ok, 'lines' => $lines, 'reported_at' => $reportedAt, 'answers' => $answers, 'waiting' => $waiting];
    }

    /**
     * Every program for the page: what it is, the bundles that use it, its health from the last
     * report, its figures and its last requests.
     *
     * @return list<array<string, mixed>>
     */
    public function listing(): array
    {
        $out = [];
        foreach (self::PROGRAMS as $id => $program) {
            $bundles = [];
            foreach ($program['bundles'] as $bundleId) {
                $bundle = Bundles::find($bundleId);
                if ($bundle !== null) {
                    $bundles[] = ['id' => $bundleId, 'name' => $bundle['name']];
                }
            }
            $out[] = [
                'id' => $id, 'name' => $program['name'], 'note' => $program['note'], 'profile' => $program['profile'],
                'services' => $program['services'], 'folders' => $program['folders'], 'bundles' => $bundles,
                'can_probe' => $program['probe'] !== null,
                // W-1118: a program of other makers under a licence that asks for a link to its source.
                'origin' => ($bridge = BridgeCatalog::ofProgram($id)) === null ? null
                    : ['licence' => BridgeCatalog::LICENCE, 'source' => BridgeCatalog::SERVICES[$bridge]['source'], 'version' => BridgeCatalog::SERVICES[$bridge]['version']],
                'health' => $this->health($id),
                'figures' => $this->figures($id),
                'requests' => $this->history($id),
            ];
        }

        return $out;
    }

    /** The programs of the server tools part of the setup flow (S7.4), in the order the page shows them. */
    public const SERVER_TOOLS = ['file_share', 'stream_server', 'chat_calls', 'call_server'];

    /**
     * Setup flow S7.4 (W-0781): one row per server tool. "state" is 'running' when the last host
     * report says so, 'waiting' while a request waits for the host step, else 'ready' (ready to
     * start). The chat and calls row also says whether calls can open now ("calls_ready", which
     * the flow reads to offer S7.4a).
     *
     * @return list<array{id: string, name: string, note: string, state: string, figures: array<string, mixed>, with: list<string>, waiting: ?array<string, mixed>}>
     */
    public function serverTools(): array
    {
        $out = [];
        foreach (self::SERVER_TOOLS as $id) {
            $health = $this->health($id);
            $state = $health['waiting'] !== null ? 'waiting' : ($health['state'] === 'running' ? 'running' : 'ready');
            $out[] = ['id' => $id, 'name' => \App\Support\Words::of(self::PROGRAMS[$id]['name']), 'note' => __(self::PROGRAMS[$id]['note']), 'state' => $state,
                'figures' => $this->figures($id), 'with' => self::with($id), 'waiting' => $health['waiting'], 'lines' => $health['lines']];
        }

        return $out;
    }

    /** True when the last host reports say the chat server and the call server both run. */
    public function callsReady(): bool
    {
        return $this->health('chat_calls')['state'] === 'running' && $this->health('call_server')['state'] === 'running';
    }

    /** @return list<array<string, mixed>> the last requests of one program, newest first */
    private function history(string $programId): array
    {
        if (! $this->ready()) {
            return [];
        }

        return DB::table(self::TABLE)->where('program', $programId)->orderByDesc('requested_at')->limit(self::HISTORY_ROWS)
            ->get(['id', 'action', 'status', 'via', 'message', 'requested_at', 'finished_at'])
            ->map(fn ($r) => [
                'id' => (string) $r->id, 'action' => (string) $r->action, 'status' => (string) $r->status, 'via' => (string) $r->via,
                'message' => $r->message, 'requested_at' => Carbon::parse($r->requested_at)->toIso8601String(),
                'finished_at' => $r->finished_at === null ? null : Carbon::parse($r->finished_at)->toIso8601String(),
            ])->all();
    }

    /** Does something answer on this address inside the box network? A test replaces this method. */
    protected function reachable(string $host, int $port): bool
    {
        $socket = @fsockopen($host, $port, $errno, $error, self::PROBE_SECONDS);
        if ($socket === false) {
            return false;
        }
        fclose($socket);

        return true;
    }
}
