<?php

namespace App\Services\Flows\Practice;

use App\Domain\Forms\FormRegistry;
use Illuminate\Support\Facades\Cache;

/**
 * Lane GF2: which acts a rehearsal cannot hold. Rehearsal holds rows, jobs, broadcasts, mail,
 * notifications, HTTP, processes, the cache and every database connection. It cannot hold an
 * effect that goes around those channels: a raw file write, a raw socket or curl call, a raw shell
 * command, Redis or APCu called directly, a direct broadcast driver call.
 *
 * The scan reads the code of a form's handler and of the classes it names, class by class, and
 * reports each such call with its file and line. It does not walk into the classes whose code a
 * handler does not run during a filing (models, controllers, console commands) or whose running
 * the rehearsal holds (jobs, mail, notifications).
 *
 * DEPTH: the class hops followed from the handler. Six hops cover handler, domain service, its
 * helpers, the record and audit services and their helpers. From seven hops on, the class graph
 * joins the whole application (the assistant, its device control, the media library) through
 * references that a filing never calls (measured 2026-12-18 with a prototype of this scan: at depth
 * 6 only the host core count read below; at depth 30, 117 of 148 forms, every one through the
 * same few hubs).
 * A form whose effect hides deeper than six hops is a gap this scan does not close; a test pins
 * the depth so a change is deliberate.
 *
 * ALLOW: a call that changes nothing, with the reason.
 *
 * KEPT RESULTS (lane GF2b). A scan reads and searches every class file within reach, on every
 * practice act. The result for a form is kept with the size and change time of every file it read
 * and of this file. A later scan first compares those: all the same, the kept result stands; any
 * difference, the scan runs again. So an update of the box is seen on the first act after it.
 */
final class RehearsalScan
{
    public const DEPTH = 6;

    /** Namespaces the scan does not walk into, with the reason. */
    public const SKIP = [
        'App\\Models\\' => 'data classes; their relations name other models, not calls',
        'App\\Http\\' => 'controllers and middleware: a filing never runs them',
        'App\\Console\\' => 'console commands: a filing never runs them',
        'App\\Jobs\\' => 'a job is dispatched, and the rehearsal holds every dispatch',
        'App\\Mail\\' => 'a mail is sent, and the rehearsal holds every mail',
        'App\\Notifications\\' => 'a notification is sent, and the rehearsal holds every notification',
    ];

    /** @var array<string, array<string, string>> class => [kind => reason] */
    public const ALLOW = [
        'App\\Support\\HostCapacity' => ['process' => 'reads the core count of the host with nproc; it changes nothing'],
    ];

    /** @var array<string, string> kind => pattern over code with comments and string contents removed */
    public const PATTERNS = [
        'files' => '/Storage::|\bFile::(put|append|prepend|delete|move|copy|makeDirectory|deleteDirectory|cleanDirectory|replace)\b|(?<![\w>:$])(?<!function\s)(file_put_contents|fwrite|fputs|unlink|rename|mkdir|rmdir|copy|touch|tempnam|move_uploaded_file)\s*\(/',
        'network' => '/(?<![\w>:$])(?<!function\s)(curl_init|curl_exec|fsockopen|stream_socket_client|socket_create|mail)\s*\(|GuzzleHttp\\\\Client|new\s+Client\s*\(/',
        'process' => '/(?<![\w>:$])(?<!function\s)(exec|shell_exec|proc_open|passthru|system|popen|pcntl_\w+|posix_kill)\s*\(|Symfony\\\\Component\\\\Process|new\s+Process\s*\(/',
        'other store' => '/Redis::|(?<![\w>:$])apcu_\w+\s*\(/',
        'direct broadcast' => '/Broadcast::(connection|driver)\s*\(/',
    ];

    /** @var array<string, array{refs: list<string>, hits: list<string>}> */
    private array $classes = [];

    /** @var array<string, list<string>> */
    private array $forms = [];

    /** @var list<string> the files the last reach() read */
    private array $reached = [];

    public function __construct(private readonly ?string $appPath = null) {}

    /**
     * Why a rehearsal cannot hold the filing of this form: one line per call found. Empty: it can.
     *
     * @return list<string>
     */
    public function form(string $formId): array
    {
        $canonical = FormRegistry::canonical($formId);
        if (isset($this->forms[$canonical])) {
            return $this->forms[$canonical];
        }
        $class = FormRegistry::handlerFor($canonical);

        return $this->forms[$canonical] = $class === null ? ['the form has no handler'] : $this->kept($class);
    }

    /** The reach of a handler class, from the kept result while no file it read has changed. */
    private function kept(string $class): array
    {
        // Only the application's own code is kept; a scan of another folder (a test's) always runs.
        if ($this->appPath !== null) {
            return $this->reach($class);
        }
        $key = 'flow-practice-scan:'.md5($class.'|'.self::DEPTH.'|'.app_path());
        try {
            $kept = Cache::get($key);
            if (is_array($kept) && is_array($kept['hits'] ?? null) && is_array($kept['files'] ?? null) && $kept['files'] === self::stamps(array_keys($kept['files']))) {
                return $kept['hits'];
            }
        } catch (\Throwable) {
            // No cache: the scan runs.
        }
        $hits = $this->reach($class);
        try {
            Cache::put($key, ['hits' => $hits, 'files' => self::stamps([__FILE__, ...$this->reached])], 86400);
        } catch (\Throwable) {
            // Not kept: the next act scans again.
        }

        return $hits;
    }

    /**
     * The size and change time of each file. A file that is gone has none.
     *
     * @param  list<string>  $files
     * @return array<string, string>
     */
    private static function stamps(array $files): array
    {
        $out = [];
        foreach ($files as $f) {
            $out[$f] = is_file($f) ? filesize($f).':'.filemtime($f) : 'gone';
        }

        return $out;
    }

    /**
     * The calls a rehearsal cannot hold, in the code of this class and the classes it names.
     *
     * @return list<string>
     */
    public function reach(string $class): array
    {
        $seen = [$class => true];
        $frontier = [$class];
        $hits = [];
        $this->reached = [];
        for ($d = 0; $d <= self::DEPTH && $frontier !== []; $d++) {
            $next = [];
            foreach ($frontier as $c) {
                if (($f = $this->file($c)) !== null) {
                    $this->reached[] = $f;
                }
                $info = $this->info($c);
                array_push($hits, ...$info['hits']);
                foreach ($info['refs'] as $r) {
                    if (! isset($seen[$r])) {
                        $seen[$r] = true;
                        $next[] = $r;
                    }
                }
            }
            $frontier = $next;
        }

        return array_values(array_unique($hits));
    }

    private function file(string $class): ?string
    {
        if (! str_starts_with($class, 'App\\')) {
            return null;
        }
        foreach (array_keys(self::SKIP) as $ns) {
            if (str_starts_with($class, $ns)) {
                return null;
            }
        }
        $f = ($this->appPath ?? app_path()).'/'.str_replace('\\', '/', substr($class, 4)).'.php';

        return is_file($f) ? $f : null;
    }

    /** @return array{refs: list<string>, hits: list<string>} */
    private function info(string $class): array
    {
        if (isset($this->classes[$class])) {
            return $this->classes[$class];
        }
        $file = $this->file($class);
        if ($file === null) {
            return $this->classes[$class] = ['refs' => [], 'hits' => []];
        }
        $src = (string) file_get_contents($file);
        // Comments and string contents go; their line breaks stay, so a line number stays true.
        $lines = fn (array $m) => str_repeat("\n", substr_count($m[0], "\n"));
        $src = preg_replace_callback('#/\*.*?\*/#s', $lines, $src) ?? $src;
        $src = preg_replace('#^[ \t]*(//|\#).*$#m', '', $src) ?? $src;
        $code = preg_replace_callback('/\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"/s', fn (array $m) => $m[0][0].$lines($m).$m[0][0], $src) ?? $src;

        preg_match('/^namespace\s+([^;]+);/m', $src, $ns);
        $namespace = $ns[1] ?? '';
        $uses = [];
        preg_match_all('/^use\s+(App\\\\[\w\\\\]+)(?:\s+as\s+(\w+))?;/m', $src, $m, PREG_SET_ORDER);
        foreach ($m as $u) {
            $uses[$u[2] ?? substr(strrchr('\\'.$u[1], '\\'), 1)] = $u[1];
        }
        $refs = array_values($uses);
        preg_match_all('/\\\\?(App\\\\[\w\\\\]+)/', $src, $m);
        array_push($refs, ...$m[1]);
        preg_match_all('/(?:new\s+|\b)([A-Z]\w+)(?:::|\s*\()/', $code, $m);
        foreach ($m[1] as $short) {
            if (! isset($uses[$short]) && $this->file($namespace.'\\'.$short) !== null) {
                $refs[] = $namespace.'\\'.$short;
            }
        }
        $refs = array_values(array_filter(array_unique($refs), fn ($r) => $this->file($r) !== null));

        $hits = [];
        $allow = self::ALLOW[$class] ?? [];
        $rel = str_replace('\\', '/', substr($file, strlen(dirname($this->appPath ?? app_path())) + 1));
        foreach (explode("\n", $code) as $i => $line) {
            foreach (self::PATTERNS as $kind => $re) {
                if (! isset($allow[$kind]) && preg_match($re, $line)) {
                    $hits[] = $kind.' at '.$rel.':'.($i + 1);
                }
            }
        }

        return $this->classes[$class] = ['refs' => $refs, 'hits' => $hits];
    }
}
