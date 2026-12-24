<?php

/*
 * Measures the read cost of the districts map page (work row W-0670). About one minute.
 *
 * WHAT IT DOES
 *   It asks the application for the districts map page of the planet, of India and of Brazil,
 *   the same way a browser does, and prints for each page: the time, the number of database
 *   statements, the time spent in the database, the blocks Postgres had to read from outside
 *   its own memory, the slowest statements, and a print (sha256) of the page data. Run it
 *   before and after a change: equal prints mean equal page data.
 *
 * IT CHANGES NOTHING
 *   - Every page is asked inside a database transaction that is rolled back.
 *   - The cache is read but never written. No job is queued. No mail or broadcast is sent.
 *   - It needs no sign-in and no key.
 *   It is one file and uses only the framework, so it also runs on an older checkout: copy
 *   this file there to measure "before".
 *
 * HOW TO RUN (inside the application container, from the application folder)
 *   php scripts/ops/measure_districts_page.php
 *   php scripts/ops/measure_districts_page.php --mode=compute --dump=/tmp/districts-before.json
 *
 * OPTIONS
 *   --mode=served    (default) the page as a reader gets it now: stored page data is used
 *                    when it is there.
 *   --mode=compute   the first read after a district change: the stored page data of the
 *                    legislature is put aside for the measurement (inside the transaction,
 *                    so it is back afterwards) and the page computes everything.
 *   --place=NAME     a place below the planet to measure. Give it more than once. Default:
 *                    India and Brazil. The planet itself is always measured.
 *   --page=PATH      measure this address and nothing else, for example
 *                    --page=/legislatures/earth/districts?scope=india . Give it more than once.
 *   --no-shapes      do not ask for the child shapes of each page.
 *   --disk-ms=N      print an estimate for a cold disk: blocks read times N milliseconds
 *                    (a spinning disk reads one block in about 9 ms).
 *   --dump=FILE      write the page data of every page to FILE as JSON, to compare two runs.
 *   --json           print the result as JSON and nothing else.
 *
 * A COLD CACHE
 *   The script cannot empty the memory of Postgres or of the operating system. For a cold
 *   measurement the person at the box restarts the database and drops the file cache first,
 *   then runs the script for one page (--page=... --no-shapes). A page warms the memory for the
 *   next one, so each page needs its own cold start. The "blocks read" figure shows how cold the run was: a warm
 *   run reads almost no blocks.
 */

if (! function_exists('measure_parse_args')) {
    /**
     * @param  list<string>  $argv  the arguments after the script name
     * @return array{mode:string, places:list<string>, pages:list<string>, shapes:bool, disk_ms:?float, dump:?string, json:bool, help:bool}
     */
    function measure_parse_args(array $argv): array
    {
        $o = ['mode' => 'served', 'places' => [], 'pages' => [], 'shapes' => true, 'disk_ms' => null, 'dump' => null, 'json' => false, 'help' => false];
        foreach ($argv as $arg) {
            if ($arg === '--help' || $arg === '-h') {
                $o['help'] = true;
            } elseif ($arg === '--no-shapes') {
                $o['shapes'] = false;
            } elseif ($arg === '--json') {
                $o['json'] = true;
            } elseif (preg_match('/^--mode=(served|compute)$/', $arg, $m)) {
                $o['mode'] = $m[1];
            } elseif (preg_match('/^--place=(.+)$/', $arg, $m)) {
                $o['places'][] = $m[1];
            } elseif (preg_match('/^--page=(\/.*)$/', $arg, $m)) {
                $o['pages'][] = $m[1];
            } elseif (preg_match('/^--disk-ms=([0-9]+(?:\.[0-9]+)?)$/', $arg, $m)) {
                $o['disk_ms'] = (float) $m[1];
            } elseif (preg_match('/^--dump=(.+)$/', $arg, $m)) {
                $o['dump'] = $m[1];
            } else {
                throw new InvalidArgumentException("Unknown option: {$arg}. Run with --help.");
            }
        }
        if ($o['places'] === []) {
            $o['places'] = ['India', 'Brazil'];
        }

        return $o;
    }

    /** The keys of the page data that make up "the output" of the districts map page. */
    function measure_output_keys(): array
    {
        return ['legislature', 'scope', 'scope_seats', 'ancestors', 'children', 'districts', 'quota',
            'flags', 'stats', 'maps', 'active_map', 'constitutional', 'map_drawable'];
    }

    /**
     * One print per part of the page data, and one for all parts together.
     *
     * @param  array<string,mixed>  $props
     * @return array{all:string, parts:array<string,string>}
     */
    function measure_prop_hashes(array $props): array
    {
        $parts = [];
        foreach (measure_output_keys() as $key) {
            if (array_key_exists($key, $props)) {
                $parts[$key] = hash('sha256', (string) json_encode($props[$key], JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE));
            }
        }

        return ['all' => hash('sha256', (string) json_encode($parts)), 'parts' => $parts];
    }

    /** A statement with its values taken out, so equal statements group together. */
    function measure_normalise_sql(string $sql): string
    {
        $sql = preg_replace('/--[^\n]*/', ' ', $sql);
        $sql = preg_replace('/\s+/', ' ', (string) $sql);
        $sql = preg_replace("/'[^']*'/", '?', (string) $sql);
        $sql = preg_replace('/\b\d+(\.\d+)?\b/', '?', (string) $sql);
        $sql = preg_replace('/\((\s*\?\s*,)+\s*\?\s*\)/', '(?, ...)', (string) $sql);

        return trim((string) $sql);
    }

    /**
     * The statements that took the most time, grouped.
     *
     * @param  list<array{sql:string, ms:float}>  $log
     * @return list<array{sql:string, count:int, ms:float}>
     */
    function measure_top_statements(array $log, int $limit = 6): array
    {
        $groups = [];
        foreach ($log as $q) {
            $key = measure_normalise_sql($q['sql']);
            $groups[$key] ??= ['sql' => $key, 'count' => 0, 'ms' => 0.0];
            $groups[$key]['count']++;
            $groups[$key]['ms'] += $q['ms'];
        }
        usort($groups, fn ($a, $b) => $b['ms'] <=> $a['ms']);

        return array_map(
            fn ($g) => ['sql' => mb_strimwidth($g['sql'], 0, 150, '...'), 'count' => $g['count'], 'ms' => round($g['ms'], 1)],
            array_slice($groups, 0, $limit)
        );
    }

    /**
     * Runs $work inside a transaction that is always rolled back. In compute mode the stored
     * page data of $legislatureId is put aside first, inside the same transaction.
     *
     * @return array{result:mixed, wall_ms:float, db_ms:float, statements:int, log:list<array{sql:string, ms:float}>}
     */
    function measure_in_rollback(callable $work, string $mode = 'served', ?string $legislatureId = null): array
    {
        $db = Illuminate\Support\Facades\DB::connection();
        $log = [];
        $listening = false;
        $db->beginTransaction();
        try {
            if ($mode === 'compute' && $legislatureId !== null
                && Illuminate\Support\Facades\Schema::hasTable('district_page_store')) {
                $db->table('district_page_store')->where('legislature_id', $legislatureId)->delete();
            }
            $listening = true;
            $db->listen(function ($query) use (&$log, &$listening): void {
                if ($listening) {
                    $log[] = ['sql' => (string) $query->sql, 'ms' => (float) $query->time];
                }
            });
            $start = hrtime(true);
            $result = $work();
            $wall = (hrtime(true) - $start) / 1e6;
        } finally {
            $listening = false;
            while ($db->transactionLevel() > 0) {
                $db->rollBack();
            }
        }

        return [
            'result'     => $result,
            'wall_ms'    => round($wall, 1),
            'db_ms'      => round(array_sum(array_column($log, 'ms')), 1),
            'statements' => count($log),
            'log'        => $log,
        ];
    }

    /** The page data out of an answer of the application: an Inertia page as HTML or as JSON. */
    function measure_page_props(mixed $response): ?array
    {
        if ($response instanceof Illuminate\Http\JsonResponse) {
            $data = $response->getData(true);

            return is_array($data['props'] ?? null) ? $data['props'] : null;
        }
        $original = method_exists($response, 'getOriginalContent') ? $response->getOriginalContent() : null;
        if ($original instanceof Illuminate\Contracts\View\View) {
            $page = $original->getData()['page'] ?? null;

            return is_array($page) && is_array($page['props'] ?? null) ? $page['props'] : null;
        }

        return null;
    }

    /**
     * A cache store that reads the real cache and writes nothing.
     */
    function measure_read_only_store(Illuminate\Contracts\Cache\Store $inner): Illuminate\Contracts\Cache\Store
    {
        return new class($inner) extends Illuminate\Cache\TaggableStore implements Illuminate\Contracts\Cache\LockProvider
        {
            public function __construct(private readonly Illuminate\Contracts\Cache\Store $inner) {}

            public function get($key)
            {
                try {
                    return $this->inner->get($key);
                } catch (Throwable) {
                    return null;
                }
            }

            public function many(array $keys)
            {
                $out = [];
                foreach ($keys as $key) {
                    $out[$key] = $this->get($key);
                }

                return $out;
            }

            public function put($key, $value, $seconds)
            {
                return true;
            }

            public function putMany(array $values, $seconds)
            {
                return true;
            }

            public function increment($key, $value = 1)
            {
                return (int) ($this->get($key) ?? 0) + $value;
            }

            public function decrement($key, $value = 1)
            {
                return (int) ($this->get($key) ?? 0) - $value;
            }

            public function forever($key, $value)
            {
                return true;
            }

            public function forget($key)
            {
                return true;
            }

            public function flush()
            {
                return true;
            }

            public function getPrefix()
            {
                return $this->inner->getPrefix();
            }

            public function lock($name, $seconds = 0, $owner = null)
            {
                return new Illuminate\Cache\NoLock($name, $seconds, $owner);
            }

            public function restoreLock($name, $owner)
            {
                return $this->lock($name, 0, $owner);
            }
        };
    }

    /** Point the application at stores that write nothing outside the database transaction. */
    function measure_make_harmless(): void
    {
        $real = config('cache.default');
        $inner = Illuminate\Support\Facades\Cache::store($real)->getStore();
        Illuminate\Support\Facades\Cache::extend('measure_read_only', fn () => Illuminate\Support\Facades\Cache::repository(measure_read_only_store($inner)));
        config([
            'cache.stores.measure_read_only' => ['driver' => 'measure_read_only'],
            'cache.default'                  => 'measure_read_only',
            'cache.limiter'                  => 'measure_read_only',
            'session.driver'                 => 'array',
            'broadcasting.default'           => 'null',
            'mail.default'                   => 'array',
        ]);
        Illuminate\Support\Facades\Bus::fake();
        Illuminate\Support\Facades\Queue::fake();
    }

    /**
     * Blocks the whole database read from outside Postgres memory, and the time that took
     * when Postgres records it (track_io_timing). Other work on the box counts too.
     *
     * @return array{read:int, hit:int, read_ms:float}|null
     */
    function measure_block_counters(): ?array
    {
        $db = Illuminate\Support\Facades\DB::connection();
        if ($db->getDriverName() !== 'pgsql') {
            return null;
        }
        try {
            try {
                $db->select('SELECT pg_stat_force_next_flush()');
            } catch (Throwable) {
                usleep(1100000);   // older Postgres: the counters arrive about one second after the work
                $db->select('SELECT 1');
            }
            $row = $db->selectOne('SELECT blks_read, blks_hit, blk_read_time FROM pg_stat_database WHERE datname = current_database()');

            return $row === null ? null : ['read' => (int) $row->blks_read, 'hit' => (int) $row->blks_hit, 'read_ms' => (float) $row->blk_read_time];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The addresses to measure: the planet, then each named place inside the planet's map and,
     * when the place has a legislature of its own, that legislature's page.
     *
     * @param  list<string>  $places
     * @return list<array{label:string, uri:string}>
     */
    function measure_default_pages(array $places): array
    {
        $db = Illuminate\Support\Facades\DB::connection();
        $root = $db->table('legislatures as l')
            ->join('jurisdictions as r', 'r.id', '=', 'l.jurisdiction_id')
            ->whereNull('l.deleted_at')->whereNull('r.deleted_at')->whereNull('r.parent_id')
            ->orderBy('l.created_at')
            ->first(['r.id', 'r.slug', 'r.name']);
        if ($root === null || (string) $root->slug === '') {
            return [];
        }
        $pages = [['label' => (string) $root->name, 'uri' => '/legislatures/'.$root->slug.'/districts']];
        foreach ($places as $name) {
            $place = $db->table('jurisdictions')
                ->where('parent_id', $root->id)->whereNull('deleted_at')
                ->whereRaw('lower(name) = ?', [mb_strtolower($name)])
                ->first(['id', 'slug', 'name']);
            if ($place === null || (string) $place->slug === '') {
                $pages[] = ['label' => $name.' (no such place below '.$root->name.')', 'uri' => ''];

                continue;
            }
            $pages[] = [
                'label' => $place->name.' inside the map of '.$root->name,
                'uri'   => '/legislatures/'.$root->slug.'/districts?scope='.rawurlencode((string) $place->slug),
            ];
            $own = $db->table('legislatures')->where('jurisdiction_id', $place->id)->whereNull('deleted_at')->exists();
            if ($own) {
                $pages[] = ['label' => $place->name.', its own legislature', 'uri' => '/legislatures/'.$place->slug.'/districts'];
            }
        }

        return $pages;
    }

    /** The legislature a districts page address names, or null. */
    function measure_legislature_of(string $uri): ?string
    {
        if (! preg_match('#^/legislatures/([^/?]+)/districts#', $uri, $m)) {
            return null;
        }
        $key = rawurldecode($m[1]);
        $db = Illuminate\Support\Facades\DB::connection();
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $key)) {
            return $key;
        }
        $id = $db->table('legislatures')
            ->join('jurisdictions', 'jurisdictions.id', '=', 'legislatures.jurisdiction_id')
            ->where('jurisdictions.slug', $key)->whereNull('legislatures.deleted_at')
            ->value('legislatures.id');

        return $id !== null ? (string) $id : null;
    }

    /**
     * Ask one address and measure it.
     *
     * @return array<string,mixed>
     */
    function measure_one(Illuminate\Contracts\Http\Kernel $kernel, string $label, string $uri, array $options): array
    {
        $out = ['label' => $label, 'uri' => $uri];
        if ($uri === '') {
            return $out + ['status' => null, 'note' => 'not measured'];
        }
        $legislatureId = measure_legislature_of($uri);
        $before = measure_block_counters();
        $props = null;
        $status = null;
        $location = null;
        $failure = null;
        $shapes = ['requests' => 0, 'features' => 0, 'bytes' => 0];

        $pageMs = null;
        $run = measure_in_rollback(function () use ($kernel, $uri, $options, &$pageMs, &$props, &$status, &$location, &$failure, &$shapes) {
            $asked = hrtime(true);
            $response = $kernel->handle(Illuminate\Http\Request::create($uri, 'GET'));
            $pageMs = round((hrtime(true) - $asked) / 1e6, 1);
            $status = $response->getStatusCode();
            $location = $response->headers->get('Location');
            $failure = isset($response->exception) && $response->exception instanceof Throwable
                ? mb_strimwidth(get_class($response->exception).': '.$response->exception->getMessage(), 0, 300, '...') : null;
            $props = measure_page_props($response);
            if ($status !== 200) {
                $props = null;   // an error page or a redirect holds no page data
            }
            if ($options['shapes'] && is_array($props) && isset($props['scope']['id'])) {
                // The same band the browser asks for at an overview zoom.
                $page = 0;
                for ($i = 0; $i < 50 && $page !== null; $i++) {
                    $r = $kernel->handle(Illuminate\Http\Request::create(
                        '/api/district-shapes?parent='.$props['scope']['id'].'&zoom=5&page='.$page, 'GET'));
                    $shapes['requests']++;
                    $body = (string) $r->getContent();
                    $shapes['bytes'] += strlen($body);
                    $data = $r->getStatusCode() === 200 ? json_decode($body, true) : null;
                    $shapes['features'] += is_array($data) ? count($data['features'] ?? []) : 0;
                    $next = is_array($data) ? ($data['next_page'] ?? null) : null;
                    $page = is_int($next) && $next > $page ? $next : null;
                }
            }

            return null;
        }, $options['mode'], $legislatureId);

        $after = measure_block_counters();
        $out += [
            'status'     => $status,
            'page_ms'    => $pageMs,
            'wall_ms'    => $run['wall_ms'],
            'db_ms'      => $run['db_ms'],
            'statements' => $run['statements'],
            'top'        => measure_top_statements($run['log']),
        ];
        if ($location !== null) {
            $out['note'] = 'the application answered with a redirect to '.$location;
        } elseif ($failure !== null) {
            $out['note'] = $failure;
        }
        if ($before !== null && $after !== null) {
            $out['blocks_read'] = $after['read'] - $before['read'];
            $out['blocks_from_memory'] = $after['hit'] - $before['hit'];
            $out['read_ms'] = round($after['read_ms'] - $before['read_ms'], 1);
            if ($options['disk_ms'] !== null) {
                $out['cold_disk_estimate_ms'] = round($out['blocks_read'] * $options['disk_ms']);
            }
        }
        if (is_array($props)) {
            $out['children'] = is_array($props['children'] ?? null) ? count($props['children']) : null;
            $out['districts'] = is_array($props['districts'] ?? null) ? count($props['districts']) : null;
            $out['hash'] = measure_prop_hashes($props);
            $out['_props'] = array_intersect_key($props, array_flip(measure_output_keys()));
        }
        if ($options['shapes']) {
            $out['shapes'] = $shapes;
        }

        return $out;
    }

    /** What decides whether Postgres can answer from an index alone, and the indexes of this work. */
    function measure_table_state(): array
    {
        $db = Illuminate\Support\Facades\DB::connection();
        if ($db->getDriverName() !== 'pgsql') {
            return [];
        }
        try {
            $tables = $db->select("
                SELECT c.relname AS name, c.relpages AS pages, c.relallvisible AS visible
                  FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                 WHERE n.nspname = current_schema() AND c.relkind = 'r'
                   AND c.relname IN ('jurisdictions', 'legislature_districts', 'legislature_district_jurisdictions', 'jurisdiction_shapes', 'district_page_store')
                 ORDER BY c.relname");
            $indexes = $db->select("
                SELECT c.relname AS name, (i.indisvalid AND i.indisready) AS usable
                  FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid JOIN pg_namespace n ON n.oid = c.relnamespace
                 WHERE n.nspname = current_schema()
                   AND c.relname IN ('jurisdictions_live_parent_page_idx', 'jurisdictions_live_id_parent_idx', 'jurisdictions_parent_pop_idx',
                                     'jurisdictions_parent_nogeom_idx', 'legislature_districts_live_print_idx',
                                     'ldj_district_jurisdiction_unique', 'ldj_district_subdivision_unique', 'jurisdiction_shapes_parent_band_index')
                 ORDER BY c.relname");
        } catch (Throwable) {
            return [];
        }

        return [
            'tables'  => array_map(fn ($t) => ['name' => $t->name, 'pages' => (int) $t->pages,
                'visible_pct' => (int) $t->pages > 0 ? round(100 * (int) $t->visible / (int) $t->pages, 1) : null], $tables),
            'indexes' => array_map(fn ($i) => ['name' => $i->name, 'usable' => (bool) $i->usable], $indexes),
        ];
    }

    /** @param  array<string,mixed>  $report */
    function measure_format(array $report): string
    {
        $text = '';
        $line = function (string $s = '') use (&$text): void {
            $text .= $s.PHP_EOL;
        };
        $line('Districts map page read cost. Mode: '.$report['mode'].'. Nothing was changed.');
        $line();
        foreach ($report['pages'] as $p) {
            $line($p['label']);
            $line('  address          '.($p['uri'] !== '' ? $p['uri'] : '-'));
            if (($p['status'] ?? null) === null) {
                $line('  '.($p['note'] ?? 'not measured'));
                $line();

                continue;
            }
            $line('  answer           '.$p['status'].(isset($p['note']) ? ' ('.$p['note'].')' : ''));
            if (isset($p['page_ms'])) {
                $line('  page answer      '.number_format($p['page_ms'] / 1000, 2).' s  (the figure to compare with the target)');
            }
            $line('  time             '.number_format($p['wall_ms'] / 1000, 2).' s  (page and shapes together; database '.number_format($p['db_ms'] / 1000, 2).' s, '.$p['statements'].' statements)');
            if (isset($p['blocks_read'])) {
                $line('  blocks read      '.$p['blocks_read'].' from outside Postgres memory, '.$p['blocks_from_memory'].' from memory (whole database)');
                if ($p['read_ms'] > 0) {
                    $line('  read time        '.number_format($p['read_ms'] / 1000, 2).' s');
                }
                if (isset($p['cold_disk_estimate_ms'])) {
                    $line('  cold disk        about '.number_format($p['cold_disk_estimate_ms'] / 1000, 1).' s for these reads at the given time per block');
                }
            }
            if (isset($p['shapes'])) {
                $line('  shapes           '.$p['shapes']['features'].' in '.$p['shapes']['requests'].' requests, '.number_format($p['shapes']['bytes'] / 1024).' KB (inside the time above)');
            }
            if (isset($p['hash'])) {
                $line('  page data        '.$p['children'].' children, '.$p['districts'].' districts');
                $line('  print            '.$p['hash']['all']);
            }
            foreach ($p['top'] ?? [] as $t) {
                $line(sprintf('    %8.1f ms  x%-4d %s', $t['ms'], $t['count'], $t['sql']));
            }
            $line();
        }
        if (($report['state']['tables'] ?? []) !== []) {
            $line('Tables (a low "visible" share makes Postgres read the rows as well as the index; VACUUM raises it):');
            foreach ($report['state']['tables'] as $t) {
                $line(sprintf('  %-40s %9d pages, visible %s', $t['name'], $t['pages'], $t['visible_pct'] === null ? '-' : $t['visible_pct'].' %'));
            }
            $line('Indexes of this page:');
            foreach ($report['state']['indexes'] as $i) {
                $line(sprintf('  %-40s %s', $i['name'], $i['usable'] ? 'usable' : 'NOT USABLE (a stopped build: run the migrations again)'));
            }
            $line();
        }
        $line('Total time: '.number_format($report['total_ms'] / 1000, 1).' s.');
        $line('This process runs without the code cache of the web server. The time outside the database is higher here than for a browser.');

        return $text;
    }

    function measure_main(array $argv): int
    {
        try {
            $options = measure_parse_args(array_slice($argv, 1));
        } catch (InvalidArgumentException $e) {
            fwrite(STDERR, $e->getMessage().PHP_EOL);

            return 2;
        }
        if ($options['help']) {
            $source = (string) file_get_contents(__FILE__);
            fwrite(STDOUT, substr($source, (int) strpos($source, '/*'), (int) strpos($source, '*/') - (int) strpos($source, '/*') + 2).PHP_EOL);

            return 0;
        }

        $base = getcwd();
        if (! is_file($base.'/vendor/autoload.php') || ! is_file($base.'/bootstrap/app.php')) {
            $base = dirname(__DIR__, 2);
        }
        require $base.'/vendor/autoload.php';
        $app = require $base.'/bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        measure_make_harmless();
        $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);

        // One request that is not measured: the first request of a process loads the routes.
        try {
            $kernel->handle(Illuminate\Http\Request::create('/measure-districts-page-first-request', 'GET'));
        } catch (Throwable) {
            // Only the loading matters.
        }

        $start = hrtime(true);
        $pages = $options['pages'] !== []
            ? array_map(fn ($uri) => ['label' => $uri, 'uri' => $uri], $options['pages'])
            : measure_default_pages($options['places']);
        if ($pages === []) {
            fwrite(STDERR, 'No legislature of a place without a parent was found. Give an address with --page=/legislatures/<name>/districts'.PHP_EOL);

            return 1;
        }
        $report = ['mode' => $options['mode'], 'pages' => []];
        foreach ($pages as $page) {
            $report['pages'][] = measure_one($kernel, $page['label'], $page['uri'], $options);
        }
        $report['state'] = measure_table_state();
        $report['total_ms'] = round((hrtime(true) - $start) / 1e6, 1);

        if ($options['dump'] !== null) {
            $dump = [];
            foreach ($report['pages'] as $p) {
                $dump[$p['uri']] = $p['_props'] ?? null;
            }
            file_put_contents($options['dump'], json_encode($dump, JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        foreach ($report['pages'] as $i => $p) {
            unset($report['pages'][$i]['_props']);
        }
        if ($options['json']) {
            fwrite(STDOUT, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).PHP_EOL);
        } else {
            fwrite(STDOUT, measure_format($report));
        }

        return 0;
    }
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    exit(measure_main($argv));
}
