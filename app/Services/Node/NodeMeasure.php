<?php

namespace App\Services\Node;

use App\Jobs\Node\MeasureSelfJob;
use App\Services\Node\Measure\MeasureReader;
use App\Support\BindMountCheck;
use App\Support\ReaderLanguage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0514 - measures what each running service of this node uses, and reports the need of each kit
 * next to what the host has.
 *
 * A container reads only its own memory and process count. So each PHP container (app, horizon,
 * scheduler) measures itself and stores a row. The database and Redis are asked for their own
 * numbers. Every other container is read by a small script on the host, which writes one file
 * that the next run stores. The report takes the newest row of each service.
 *
 * The work is a list of small steps. Each step stores its own rows, so a stopped run loses one step.
 * No size is fixed in this class: every number comes from the box.
 */
class NodeMeasure
{
    public const TABLE = 'node_measure_samples';

    /** Services every node runs, whatever kits are on. */
    public const BASE = ['nginx', 'app', 'postgres', 'redis', 'scheduler', 'horizon'];

    /** Services a kit adds to the base, besides the ones NodeKits names for it. */
    public const KIT_EXTRA = [
        'individual' => [],
        'household' => [],
        'organization' => [],
        'community' => ['mas', 'etl'],
    ];

    /** Services outside every kit. They are listed only when a measurement of them exists. */
    public const OTHER = ['vite', 'mediamtx', 'phone_stream', 'tlsproxy'];

    /** Folders of the app container that can sit on their own disk, with a short id for the page. */
    private const FOLDERS = [
        '/var/www/html' => 'app',
        '/archive' => 'archive',
        '/data' => 'map_data',
        '/var/www/html/public/media/Subjects' => 'media',
        '/media-source' => 'media_source',
        '/var/www/html/public/maps/protomaps' => 'map_tiles',
    ];

    /** How many of the newest rows of one service the report reads. */
    private const NEWEST_ROWS = 8;

    /** How many of the oldest rows of one service form its earlier process count. */
    private const EARLIER_ROWS = 10;

    /** The most lines read from the host file. */
    private const HOST_FILE_LINES = 200;

    /** @var array<string, int> the sizes of the databases read so far in this run */
    private array $databases = [];

    public function __construct(private readonly MeasureReader $reader, private readonly NodeKits $kits) {}

    /** True when the table of samples exists on this box. */
    public function ready(): bool
    {
        try {
            return Schema::hasTable(self::TABLE);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The steps of one run, in order. Each step is small and returns one plain line about what it did.
     * With $selfOnly the run measures this container and nothing else.
     *
     * @return list<array{label: string, run: \Closure(): string}>
     */
    public function plan(bool $selfOnly = false): array
    {
        $steps = [['label' => __('This container'), 'run' => fn () => $this->describe($this->sampleSelf())]];
        if ($selfOnly) {
            return $steps;
        }

        if ($this->reader->databaseIsPostgres()) {
            $this->databases = [];
            foreach ($this->reader->databaseNames() as $name) {
                $steps[] = ['label' => __('Database :name', ['name' => $name]), 'run' => function () use ($name) {
                    $bytes = $this->reader->databaseBytes($name);
                    if ($bytes === null) {
                        return __('The size could not be read.');
                    }
                    $this->databases[$name] = $bytes;

                    return __(':bytes on disk.', ['bytes' => self::size($bytes)]);
                }];
            }
            $steps[] = ['label' => __('Database server'), 'run' => fn () => $this->describe($this->sampleDatabase())];
        }

        foreach ($this->redisServices() as $service => $connection) {
            $steps[] = ['label' => __('Redis (:service)', ['service' => $service]), 'run' => function () use ($service, $connection) {
                $row = $this->sampleRedis($service, $connection);

                return $row === null ? __('It did not answer.') : $this->describe($row);
            }];
        }

        $steps[] = ['label' => __('Other containers (file from the host script)'), 'run' => fn () => $this->takeHostFile()];
        $steps[] = ['label' => __('Ask the queue workers to measure their container'), 'run' => function () {
            try {
                MeasureSelfJob::dispatch();
            } catch (\Throwable $e) {
                return __('The request could not be sent: :error', ['error' => $e->getMessage()]);
            }

            return __('Sent. Each background process stores its own row.');
        }];
        $steps[] = ['label' => __('Remove old samples'), 'run' => function () {
            $days = max(1, (int) config('node_measure.keep_days', 60));
            $gone = DB::table(self::TABLE)->where('sampled_at', '<', now()->subDays($days))->delete();

            return trans_choice('{1} :gone removed. Samples are kept for :days day.|[2,*] :gone removed. Samples are kept for :days days.', (int) $days, ['gone' => $gone, 'days' => $days]);
        }];

        return $steps;
    }

    /**
     * Measures the container this process runs in: memory and process count from its own cgroup files.
     *
     * @return array<string, mixed> the stored row
     */
    public function sampleSelf(): array
    {
        $memory = $this->cgroupMemory();

        return $this->store([
            'service' => $this->serviceName(),
            'source' => 'cgroup',
            'memory_bytes' => $memory['used'],
            'memory_kind' => $memory['used'] === null ? null : 'measured',
            'memory_limit_bytes' => $memory['limit'],
            'processes' => $this->cgroupProcesses(),
        ]);
    }

    /**
     * The name of the service this process runs in. The main program of the container tells it:
     * the queue manager, the scheduler, or the web application.
     */
    public function serviceName(): string
    {
        $set = trim((string) config('node_measure.service', ''));
        if ($set !== '' && preg_match('/^[a-z0-9_-]{1,40}$/', $set)) {
            return $set;
        }
        $main = str_replace("\0", ' ', (string) $this->reader->file('/proc/1/cmdline'));
        if (str_contains($main, 'horizon')) {
            return 'horizon';
        }
        if (str_contains($main, 'schedule:') || str_contains($main, 'clock:work')) {
            return 'scheduler';
        }

        return 'app';
    }

    /**
     * Memory in use and the memory limit of this container. The file cache the kernel can give back
     * at once is taken off, so the number is what the programs hold.
     *
     * @return array{used: int|null, limit: int|null}
     */
    private function cgroupMemory(): array
    {
        // Newer hosts keep one folder for all numbers. Older hosts keep one folder per kind.
        $layouts = [
            ['/sys/fs/cgroup/memory.current', '/sys/fs/cgroup/memory.stat', 'inactive_file', '/sys/fs/cgroup/memory.max'],
            ['/sys/fs/cgroup/memory/memory.usage_in_bytes', '/sys/fs/cgroup/memory/memory.stat', 'total_inactive_file', '/sys/fs/cgroup/memory/memory.limit_in_bytes'],
        ];
        foreach ($layouts as [$usedFile, $statFile, $cacheKey, $limitFile]) {
            $used = $this->number($this->reader->file($usedFile));
            if ($used === null) {
                continue;
            }
            $cache = 0;
            foreach (explode("\n", (string) $this->reader->file($statFile)) as $line) {
                $parts = explode(' ', trim($line));
                if ($parts[0] === $cacheKey && isset($parts[1]) && ctype_digit($parts[1])) {
                    $cache = (int) $parts[1];
                }
            }
            $limit = $this->number($this->reader->file($limitFile));
            // A limit above the host's own memory means "no limit".
            $host = $this->hostMemory();
            if ($limit !== null && $host > 0 && $limit > $host) {
                $limit = null;
            }

            return ['used' => max(0, $used - $cache), 'limit' => $limit];
        }

        return ['used' => null, 'limit' => null];
    }

    /** The number of processes in this container, ended ones that nobody collected included. */
    private function cgroupProcesses(): ?int
    {
        foreach (['/sys/fs/cgroup/pids.current', '/sys/fs/cgroup/pids/pids.current'] as $file) {
            $n = $this->number($this->reader->file($file));
            if ($n !== null) {
                return $n;
            }
        }

        return $this->reader->processEntries();
    }

    /**
     * Stores the database server's row: the disk its databases use, its process count, and the memory
     * its settings set aside. The memory it really holds cannot be read from this container.
     *
     * @return array<string, mixed> the stored row
     */
    private function sampleDatabase(): array
    {
        $shared = $this->reader->databaseSharedBytes();

        return $this->store([
            'service' => 'postgres',
            'source' => 'database',
            'memory_bytes' => $shared,
            'memory_kind' => $shared === null ? null : 'configured',
            'processes' => $this->reader->databaseProcesses(),
            'disk_bytes' => $this->databases === [] ? null : array_sum($this->databases),
            'detail' => ['databases' => $this->databases],
        ]);
    }

    /**
     * The Redis services this application uses, each with its connection name. The queue instance is
     * listed only when it is a second server.
     *
     * @return array<string, string>
     */
    public function redisServices(): array
    {
        $cache = $this->reader->redisHost('cache');
        $queue = $this->reader->redisHost('default');
        $out = [];
        if ($cache !== '') {
            $out['redis'] = 'cache';
        }
        if ($queue !== '' && $queue !== $cache) {
            $out['redis_queue'] = 'default';
        }

        return $out;
    }

    /** @return array<string, mixed>|null the stored row, or null when Redis did not answer */
    private function sampleRedis(string $service, string $connection): ?array
    {
        $info = $this->reader->redisInfo($connection);
        if ($info === null) {
            return null;
        }
        $used = (int) ($info['used_memory_rss'] ?? $info['used_memory'] ?? 0);
        $limit = (int) ($info['maxmemory'] ?? 0);

        return $this->store([
            'service' => $service,
            'source' => 'redis',
            'memory_bytes' => $used > 0 ? $used : null,
            'memory_kind' => $used > 0 ? 'measured' : null,
            'memory_limit_bytes' => $limit > 0 ? $limit : null,
            'detail' => ['clients' => (int) ($info['connected_clients'] ?? 0)],
        ]);
    }

    /**
     * Stores the rows of the file the host script wrote. One line is: service, memory use, process count,
     * separated by tabs. A file that was stored before is left alone.
     */
    public function takeHostFile(): string
    {
        $path = (string) config('node_measure.host_file');
        $written = $path === '' ? null : $this->reader->modified($path);
        $text = $written === null ? null : $this->reader->file($path);
        if ($text === null) {
            return __('No file. Run scripts/node-measure-host.sh on the host to add the other containers.');
        }
        // The application's own time zone is named, so the stored time is the same on every Carbon version.
        $at = Carbon::createFromTimestamp($written, (string) config('app.timezone', 'UTC'));
        $newest = DB::table(self::TABLE)->where('source', 'host')->max('sampled_at');
        if ($newest !== null && Carbon::parse($newest)->greaterThanOrEqualTo($at)) {
            return __('The file was stored before. Nothing new.');
        }

        $stored = 0;
        foreach (array_slice(preg_split('/\r\n|\r|\n/', $text) ?: [], 0, self::HOST_FILE_LINES) as $line) {
            $cells = explode("\t", $line);
            $service = strtolower(trim($cells[0] ?? ''));
            if (! preg_match('/^[a-z0-9_-]{1,40}$/', $service)) {
                continue;
            }
            $memory = explode('/', (string) ($cells[1] ?? ''));
            $used = self::bytes($memory[0] ?? '');
            $limit = self::bytes($memory[1] ?? '');
            $processes = trim((string) ($cells[2] ?? ''));
            $this->store([
                'service' => $service,
                'source' => 'host',
                'memory_bytes' => $used,
                'memory_kind' => $used === null ? null : 'measured',
                'memory_limit_bytes' => $limit ?: null,
                'processes' => ctype_digit($processes) ? (int) $processes : null,
            ], $at);
            $stored++;
        }

        return trans_choice('{1} :stored container stored from the file.|[2,*] :stored containers stored from the file.', (int) $stored, ['stored' => $stored]);
    }

    /**
     * The newest measurement of every service, the need of each kit and what the host has.
     * Reads a few rows per service. Null when nothing was measured yet.
     *
     * @return array<string, mixed>|null
     */
    public function report(): ?array
    {
        if (! $this->ready()) {
            return null;
        }
        $kitServices = [];
        foreach (NodeProfileService::KITS as $kit) {
            $kitServices[$kit] = $this->servicesFor($kit);
        }
        $names = array_values(array_unique(array_merge(...array_values($kitServices), ...[self::OTHER])));

        $services = [];
        $newest = null;
        foreach ($names as $name) {
            $row = $this->newest($name);
            if ($row === null) {
                continue;
            }
            $services[$name] = $row;
            if ($newest === null || $row['sampled_at'] > $newest) {
                $newest = $row['sampled_at'];
            }
        }
        if ($services === []) {
            return null;
        }

        $hostMemory = $this->hostMemory();
        $kits = [];
        foreach ($kitServices as $kit => $list) {
            $memory = 0;
            $disk = 0;
            $missing = [];
            $configured = false;
            foreach ($list as $name) {
                $row = $services[$name] ?? null;
                if ($row === null || $row['memory_bytes'] === null) {
                    $missing[] = $name;
                } else {
                    $memory += $row['memory_bytes'];
                    $configured = $configured || $row['memory_kind'] === 'configured';
                }
                $disk += (int) ($row['disk_bytes'] ?? 0);
            }
            $kits[] = [
                'id' => $kit,
                'on' => $this->kits->on($kit),
                'services' => $list,
                'memory_bytes' => $memory,
                'disk_bytes' => $disk,
                'not_measured' => $missing,
                'has_configured' => $configured,
                'host_pct' => $hostMemory > 0 ? round($memory / $hostMemory * 100, 1) : null,
                'fits' => $hostMemory > 0 ? $memory <= $hostMemory : null,
            ];
        }

        $warnings = [];
        foreach ($services as $name => $row) {
            if ($row['process_warning'] !== null) {
                $warnings[] = ['service' => $name] + $row['process_warning'];
            }
        }

        return [
            'measured_at' => $newest,
            'host' => ['memory_bytes' => $hostMemory, 'disks' => $this->disks()],
            'services' => array_map(fn ($name) => ['id' => $name] + $services[$name], array_keys($services)),
            'kits' => $kits,
            'warnings' => $warnings,
        ];
    }

    /**
     * The services a kit needs: the base every node runs, the queue's own Redis when there is one,
     * the services NodeKits names for the kit, and the extras listed above.
     *
     * @return list<string>
     */
    public function servicesFor(string $kit): array
    {
        $list = self::BASE;
        if (isset($this->redisServices()['redis_queue'])) {
            $list[] = 'redis_queue';
        }
        foreach ($this->kits->services($kit) as $service) {
            $list[] = $service['id'];
        }

        return array_values(array_unique(array_merge($list, self::KIT_EXTRA[$kit] ?? [])));
    }

    /**
     * The newest numbers of one service. Memory read from the running service is preferred over a
     * configured share. The process count is compared with the service's own earlier counts.
     *
     * @return array<string, mixed>|null
     */
    private function newest(string $service): ?array
    {
        $rows = DB::table(self::TABLE)->where('service', $service)->orderByDesc('sampled_at')->limit(self::NEWEST_ROWS)->get()->all();
        if ($rows === []) {
            return null;
        }
        $memory = null;
        $processes = null;
        $disk = null;
        foreach ($rows as $row) {
            if ($row->memory_bytes !== null && ($memory === null || ($memory->memory_kind !== 'measured' && $row->memory_kind === 'measured'))) {
                $memory = $row;
            }
            // A count from the container itself is preferred over the count the database reports.
            if ($row->processes !== null && ($processes === null || ($processes->source === 'database' && $row->source !== 'database'))) {
                $processes = $row;
            }
            if ($disk === null && $row->disk_bytes !== null) {
                $disk = $row;
            }
        }

        return [
            'sampled_at' => Carbon::parse($rows[0]->sampled_at)->toIso8601String(),
            'memory_bytes' => $memory === null ? null : (int) $memory->memory_bytes,
            'memory_kind' => $memory?->memory_kind,
            'memory_limit_bytes' => $memory === null || $memory->memory_limit_bytes === null ? null : (int) $memory->memory_limit_bytes,
            'processes' => $processes === null ? null : (int) $processes->processes,
            'disk_bytes' => $disk === null ? null : (int) $disk->disk_bytes,
            'process_warning' => $processes === null ? null : $this->processWarning($service, $processes),
        ];
    }

    /**
     * Compares a process count with the oldest stored counts of the same service from the same source.
     * Returns the two numbers when the count is far above them, else null.
     *
     * @return array{processes: int, before: int}|null
     */
    private function processWarning(string $service, object $current): ?array
    {
        $earlier = DB::table(self::TABLE)
            ->where('service', $service)->where('source', $current->source)
            ->whereNotNull('processes')->where('sampled_at', '<', $current->sampled_at)
            ->orderBy('sampled_at')->limit(self::EARLIER_ROWS)->pluck('processes')
            ->map(fn ($n) => (int) $n)->sort()->values()->all();
        if (count($earlier) < 3) {
            return null;
        }
        $before = $earlier[intdiv(count($earlier), 2)];
        $now = (int) $current->processes;
        $factor = max(1.5, (float) config('node_measure.process_factor', 3));
        $slack = max(0, (int) config('node_measure.process_slack', 20));

        return $now > $before * $factor && $now - $before >= $slack ? ['processes' => $now, 'before' => $before] : null;
    }

    /** The memory of the host in bytes, from the kernel's own report. Zero when it cannot be read. */
    public function hostMemory(): int
    {
        if (preg_match('/^MemTotal:\s+(\d+) kB/m', (string) $this->reader->file('/proc/meminfo'), $m)) {
            return (int) $m[1] * 1024;
        }

        return 0;
    }

    /**
     * The disks under the folders of the app container. Folders on one disk share one entry.
     *
     * @return list<array{uses: list<string>, total: int, free: int, pct: float}>
     */
    public function disks(): array
    {
        $mounts = $this->reader->mounts();
        $byDevice = [];
        foreach (self::FOLDERS as $path => $use) {
            $mount = BindMountCheck::find($mounts, $path);
            if ($mount === null && $path !== '/var/www/html') {
                continue;
            }
            // With no mount table the application folder is still read, under its own key.
            $device = $mount['device'] ?? 'app';
            $byDevice[$device]['uses'][] = $use;
            $byDevice[$device]['path'] ??= $mount === null ? base_path() : $path;
        }
        $out = [];
        foreach ($byDevice as $entry) {
            $disk = $this->reader->disk($entry['path']);
            if ($disk === null) {
                continue;
            }
            $out[] = [
                'uses' => $entry['uses'],
                'total' => $disk['total'],
                'free' => $disk['free'],
                'pct' => round(($disk['total'] - $disk['free']) / $disk['total'] * 100, 1),
            ];
        }

        return $out;
    }

    /**
     * Writes one sample row and returns it.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function store(array $row, ?Carbon $at = null): array
    {
        $row += ['memory_bytes' => null, 'memory_kind' => null, 'memory_limit_bytes' => null, 'processes' => null, 'disk_bytes' => null, 'detail' => null];
        $row['id'] = (string) Str::uuid();
        $row['sampled_at'] = $at ?? now();
        DB::table(self::TABLE)->insert(array_merge($row, ['detail' => $row['detail'] === null ? null : json_encode($row['detail'])]));

        return $row;
    }

    /** One plain line about a stored row. */
    private function describe(array $row): string
    {
        $parts = [];
        if ($row['memory_bytes'] !== null) {
            $parts[] = $row['memory_kind'] === 'configured'
                ? __(':size memory set aside in its settings', ['size' => self::size((int) $row['memory_bytes'])])
                : __(':size memory in use', ['size' => self::size((int) $row['memory_bytes'])]);
        }
        if ($row['processes'] !== null) {
            $parts[] = trans_choice('{1} :count process|[0,*] :count processes', (int) $row['processes']);
        }
        if ($row['disk_bytes'] !== null) {
            $parts[] = __(':size on disk', ['size' => self::size((int) $row['disk_bytes'])]);
        }

        return $row['service'].': '.($parts === [] ? __('nothing could be read') : ReaderLanguage::list($parts)).'.';
    }

    /** A whole number from a one-line system file, or null. */
    private function number(?string $text): ?int
    {
        $text = trim((string) $text);

        return $text !== '' && ctype_digit($text) ? (int) $text : null;
    }

    /** Bytes from a size text such as "512MiB" or "1.2GB". Null when the text is no size. */
    public static function bytes(string $text): ?int
    {
        if (! preg_match('/^\s*([\d.]+)\s*([kmgt]?)(i?)b\s*$/i', $text, $m)) {
            return null;
        }
        $step = $m[3] === '' ? 1000 : 1024;
        $power = ['' => 0, 'k' => 1, 'm' => 2, 'g' => 3, 't' => 4][strtolower($m[2])];

        return (int) round((float) $m[1] * $step ** $power);
    }

    /** A size in plain units for the command's lines. */
    public static function size(int $bytes): string
    {
        foreach (['GB' => 1073741824, 'MB' => 1048576, 'KB' => 1024] as $unit => $step) {
            if ($bytes >= $step) {
                return round($bytes / $step, 1).' '.$unit;
            }
        }

        return trans_choice('{1} :count byte|[2,*] :count bytes', (int) $bytes, ['count' => $bytes]);
    }
}
