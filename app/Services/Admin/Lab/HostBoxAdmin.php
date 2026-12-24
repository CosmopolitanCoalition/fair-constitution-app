<?php

namespace App\Services\Admin\Lab;

use App\Services\Assistant\Brain\HostAgentProcess;
use App\Services\Assistant\Brain\HostBridge;

/**
 * The real link to host-admin/box_admin.py. It starts the program with the same runner the coding
 * agent brain uses: no shell, a short list of plain environment values, a time limit and an output
 * limit. The program and its path are fixed here; only the verb's own values are passed, each
 * checked first. The program prints one JSON document. Its values are data: each is read by name,
 * checked for its type and cut to a fixed size.
 *
 * Work row W-0553: on a box where the app runs in a container, the working copy, the coding agent and
 * the live tree are on the host. There the same verbs go to the box service on the same machine
 * (HostBridge::lab, device-control/host_lab.py), which starts box_admin.py in the host account. The
 * bridge is used by a fact, not by a box name: the app runs in a container and the box service is set.
 * The owner allows it at the box one time: python3 host-admin/box_admin.py lab bridge-on.
 */
class HostBoxAdmin implements BoxAdmin
{
    /** The most output one call keeps. A diff of the largest allowed size fits, written as JSON. */
    private const OUTPUT_BYTES = 8 * 1024 * 1024;

    /** What the owner reads when the box service refuses, by the reason it gave. */
    private const BRIDGE_REASONS = [
        'lab-off' => 'The lab is not allowed on the box yet. At the box, run: python3 host-admin/box_admin.py lab bridge-on',
        'no-program' => 'The box admin program is not on this box.',
        'busy' => 'The lab already runs another step. Wait until it ends, then try again.',
        'token' => 'The box service refused the key of this node. Check the box service settings.',
        'not-local' => 'The box service answers only the node on the same machine.',
        'no-answer' => 'The box service gave no answer. Check that it runs on the box.',
    ];

    public function __construct(private readonly HostAgentProcess $process, private readonly HostBridge $bridge) {}

    /** True when the verbs go to the host through the box service. */
    public function bridged(): bool
    {
        return $this->bridge->available();
    }

    public function status(): array
    {
        $d = $this->call(['tree-status']);

        return ['ok' => $d['ok'], 'tree' => (bool) ($d['tree'] ?? false), 'base' => self::str($d['base'] ?? null, 64),
            'agent' => (bool) ($d['agent'] ?? false), 'agent_program' => self::str($d['agent_program'] ?? null, 100),
            'php' => (bool) ($d['php'] ?? false), 'error' => self::str($d['error'] ?? null, 500)];
    }

    public function open(): array
    {
        $d = $this->call(['tree-open']);

        return ['ok' => $d['ok'], 'base' => self::str($d['base'] ?? null, 64), 'error' => self::str($d['error'] ?? null, 500)];
    }

    public function diff(): array
    {
        $d = $this->call(['tree-diff']);

        return ['ok' => $d['ok'], 'diff' => is_string($d['diff'] ?? null) ? $d['diff'] : '', 'files' => self::strings($d['files'] ?? [], 500, 2000),
            'hash' => self::str($d['hash'] ?? null, 64), 'error' => self::str($d['error'] ?? null, 500)];
    }

    public function check(array $tests): array
    {
        $tests = array_values(array_filter($tests, fn ($t) => is_string($t) && preg_match(ChangeLabGuard::TEST_FILE, $t) === 1));
        $d = $this->call(array_merge(['tree-check'], $tests), '', (int) config('change_lab.deploy_seconds', 3600));
        $checks = [];
        foreach (is_array($d['checks'] ?? null) ? array_slice($d['checks'], 0, 200) : [] as $c) {
            if (is_array($c)) {
                $checks[] = ['name' => (string) self::str($c['name'] ?? '', 300), 'ok' => is_bool($c['ok'] ?? null) ? $c['ok'] : null, 'output' => (string) self::str($c['output'] ?? '', 4000)];
            }
        }

        return ['ok' => $d['ok'], 'checks' => $checks, 'hash' => self::str($d['hash'] ?? null, 64), 'error' => self::str($d['error'] ?? null, 500)];
    }

    public function agent(string $request, int $seconds, int $maxBytes): array
    {
        $d = $this->call(['tree-agent', '--seconds', (string) max(1, $seconds), '--bytes', (string) max(1, $maxBytes)], $request, $seconds + 60);

        return ['ok' => $d['ok'], 'output' => (string) self::str($d['output'] ?? '', $maxBytes), 'timed_out' => (bool) ($d['timed_out'] ?? false),
            'cut' => (bool) ($d['cut'] ?? false), 'exit' => is_int($d['exit'] ?? null) ? $d['exit'] : null,
            'reason' => self::str($d['reason'] ?? null, 40), 'error' => self::str($d['error'] ?? null, 500)];
    }

    public function apply(string $proposalId, string $diff, string $hash): array
    {
        if (preg_match('/^[0-9a-f-]{36}$/', $proposalId) !== 1 || preg_match('/^[0-9a-f]{64}$/', $hash) !== 1) {
            return ['ok' => false, 'base' => null, 'db_marker' => null, 'rollback' => [], 'output' => '', 'error' => __('A change id and a hash are needed.')];
        }
        $d = $this->call(['tree-apply', $proposalId, '--hash', $hash], $diff, (int) config('change_lab.deploy_seconds', 3600));
        $marker = is_array($d['db_marker'] ?? null) ? ['step' => self::str($d['db_marker']['step'] ?? null, 200), 'exit' => is_int($d['db_marker']['exit'] ?? null) ? $d['db_marker']['exit'] : null,
            'at' => self::str($d['db_marker']['at'] ?? null, 40)] : null;

        return ['ok' => $d['ok'], 'base' => self::str($d['base'] ?? null, 64), 'db_marker' => $marker, 'rollback' => self::strings($d['rollback'] ?? [], 100, 8),
            'output' => (string) self::str($d['output'] ?? '', 4000), 'error' => self::str($d['error'] ?? null, 1000)];
    }

    public function rollback(string $proposalId): array
    {
        if (preg_match('/^[0-9a-f-]{36}$/', $proposalId) !== 1) {
            return ['ok' => false, 'base' => null, 'output' => '', 'error' => __('A change id is needed.')];
        }
        $d = $this->call(['tree-rollback', $proposalId], '', (int) config('change_lab.deploy_seconds', 3600));

        return ['ok' => $d['ok'], 'base' => self::str($d['base'] ?? null, 64), 'output' => (string) self::str($d['output'] ?? '', 4000), 'error' => self::str($d['error'] ?? null, 1000)];
    }

    /**
     * Runs one verb of box_admin and reads its JSON document. ok is true only when the program
     * ended well and said ok.
     *
     * W-1111: the work verbs of a change request (Code\HostCodeBox) go the same way.
     *
     * @param  list<string>  $verb
     * @return array<string, mixed>
     */
    public function call(array $verb, string $input = '', ?int $seconds = null): array
    {
        $limit = max(5, $seconds ?? (int) config('change_lab.call_seconds', 120));
        if ($this->bridged()) {
            // The app runs in a container: the box service starts the program on the host.
            $r = $this->bridge->lab($verb, $input, $limit, self::OUTPUT_BYTES);
            if ($r['reason'] !== null) {
                return ['ok' => false, 'busy' => $r['reason'] === 'busy', 'error' => __(self::BRIDGE_REASONS[$r['reason']] ?? 'The box service refused the lab step.')];
            }
        } else {
            $script = base_path('host-admin/box_admin.py');
            if (! is_file($script)) {
                return ['ok' => false, 'error' => __('The box admin program is not on this box.')];
            }
            $r = $this->process->run(array_merge([(string) config('change_lab.python', 'python3'), $script, 'lab'], $verb), base_path(), $input, $limit, self::OUTPUT_BYTES);
        }
        if (! $r['started']) {
            return ['ok' => false, 'error' => __('The box admin program did not start on this box.')];
        }
        if ($r['timed_out']) {
            return ['ok' => false, 'error' => __('The box admin program was stopped at its time limit.')];
        }
        $lines = preg_split('/\R/', trim((string) $r['output'])) ?: [];
        $d = json_decode((string) end($lines), true);
        if (! is_array($d)) {
            return ['ok' => false, 'error' => __('The box admin program gave an answer that could not be read.')];
        }
        $d['ok'] = ($d['ok'] ?? false) === true && $r['exit'] === 0;

        return $d;
    }

    private static function str(mixed $v, int $max): ?string
    {
        return is_string($v) ? mb_substr($v, 0, $max) : null;
    }

    /** @return list<string> */
    private static function strings(mixed $v, int $max, int $count): array
    {
        return is_array($v) ? array_values(array_map(fn ($s) => mb_substr($s, 0, $max), array_slice(array_filter($v, 'is_string'), 0, $count))) : [];
    }
}
