<?php

namespace App\Services\Admin\Code;

use App\Services\Admin\Lab\ChangeLabGuard;
use App\Services\Admin\Lab\HostBoxAdmin;
use Illuminate\Support\Sleep;

/**
 * W-1111 - the real link to the work verbs of host-admin/box_admin.py. It goes the way of the change
 * lab (HostBoxAdmin::call): the program on this machine, or the box service when the app runs in a
 * container. Only the values of each verb are passed, each checked first. The values of the answer
 * are data: each is read by name, checked for its type and cut to a fixed size.
 */
class HostCodeBox implements CodeBox
{
    private const ID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    /** The same shape as WORK_BRANCH of box_admin.py and BRANCH of host_lab.py. */
    public const BRANCH = '/^change\/[a-z0-9][a-z0-9-]{0,39}\/[0-9a-f]{8}$/';

    public function __construct(private readonly HostBoxAdmin $box) {}

    public function status(): array
    {
        $d = $this->box->call(['work-status']);

        return ['ok' => $d['ok'], 'agent' => (bool) ($d['agent'] ?? false), 'agent_program' => self::str($d['agent_program'] ?? null, 100),
            'php' => (bool) ($d['php'] ?? false), 'contained' => ($d['contained'] ?? false) === true, 'runs' => ($d['runs'] ?? false) === true, 'base' => self::str($d['base'] ?? null, 64),
            'error' => self::str($d['error'] ?? null, 500)];
    }

    public function open(string $changeId, string $branch, ?string $diff = null): array
    {
        if (! self::id($changeId) || preg_match(self::BRANCH, $branch) !== 1) {
            return ['ok' => false, 'base' => null, 'error' => __('A change id and a branch name are needed.')];
        }
        $d = $this->patient([$diff === null ? 'work-open' : 'work-take', $changeId, $branch], (string) $diff);

        return ['ok' => $d['ok'], 'base' => self::str($d['base'] ?? null, 64), 'error' => self::str($d['error'] ?? null, 500)];
    }

    public function diff(string $changeId): array
    {
        $d = self::id($changeId) ? $this->patient(['work-diff', $changeId]) : ['ok' => false];

        return ['ok' => $d['ok'], 'diff' => is_string($d['diff'] ?? null) ? $d['diff'] : '', 'files' => self::strings($d['files'] ?? [], 500, 2000),
            'hash' => self::str($d['hash'] ?? null, 64), 'error' => self::str($d['error'] ?? null, 500)];
    }

    public function check(string $changeId, array $tests): array
    {
        $tests = array_values(array_filter($tests, fn ($t) => is_string($t) && preg_match(ChangeLabGuard::TEST_FILE, $t) === 1));
        $d = self::id($changeId) ? $this->patient(array_merge(['work-check', $changeId], $tests), '', (int) config('change_lab.deploy_seconds', 3600)) : ['ok' => false];
        $checks = [];
        foreach (is_array($d['checks'] ?? null) ? array_slice($d['checks'], 0, 200) : [] as $c) {
            if (is_array($c)) {
                $checks[] = ['name' => (string) self::str($c['name'] ?? '', 300), 'ok' => is_bool($c['ok'] ?? null) ? $c['ok'] : null, 'output' => (string) self::str($c['output'] ?? '', 4000)];
            }
        }

        return ['ok' => $d['ok'], 'checks' => $checks, 'hash' => self::str($d['hash'] ?? null, 64), 'error' => self::str($d['error'] ?? null, 500)];
    }

    public function agent(string $changeId, string $request, int $seconds, int $maxBytes, bool $review = false): array
    {
        $d = self::id($changeId)
            ? $this->patient([$review ? 'work-review' : 'work-agent', $changeId, '--seconds', (string) max(1, $seconds), '--bytes', (string) max(1, $maxBytes)], $request, $seconds + 60)
            : ['ok' => false];

        return ['ok' => $d['ok'], 'output' => (string) self::str($d['output'] ?? '', $maxBytes), 'timed_out' => (bool) ($d['timed_out'] ?? false),
            'cut' => (bool) ($d['cut'] ?? false), 'exit' => is_int($d['exit'] ?? null) ? $d['exit'] : null, 'contained' => ($d['contained'] ?? false) === true,
            'reason' => self::str($d['reason'] ?? null, 40), 'error' => self::str($d['error'] ?? null, 500)];
    }

    public function progress(string $changeId): array
    {
        $d = self::id($changeId) ? $this->box->call(['work-progress', $changeId], '', 15) : ['ok' => false];

        return ['ok' => $d['ok'], 'text' => (string) self::str($d['text'] ?? '', 4000), 'quiet_seconds' => is_int($d['quiet_seconds'] ?? null) ? $d['quiet_seconds'] : null];
    }

    public function join(string $changeId, string $diff, string $hash): array
    {
        if (! self::id($changeId) || preg_match('/^[0-9a-f]{64}$/', $hash) !== 1) {
            return ['ok' => false, 'base' => null, 'db_marker' => null, 'rollback' => [], 'output' => '', 'error' => __('A change id and a hash are needed.')];
        }
        $d = $this->box->call(['work-join', $changeId, '--hash', $hash], $diff, (int) config('change_lab.deploy_seconds', 3600));
        $marker = is_array($d['db_marker'] ?? null) ? ['step' => self::str($d['db_marker']['step'] ?? null, 200), 'exit' => is_int($d['db_marker']['exit'] ?? null) ? $d['db_marker']['exit'] : null,
            'at' => self::str($d['db_marker']['at'] ?? null, 40)] : null;

        return ['ok' => $d['ok'], 'base' => self::str($d['base'] ?? null, 64), 'db_marker' => $marker, 'rollback' => self::strings($d['rollback'] ?? [], 100, 8),
            'output' => (string) self::str($d['output'] ?? '', 4000), 'error' => self::str($d['error'] ?? null, 1000), 'busy' => ($d['busy'] ?? false) === true];
    }

    public function rollback(string $changeId): array
    {
        return $this->box->rollback($changeId);
    }

    public function close(string $changeId): void
    {
        if (self::id($changeId)) {
            $this->patient(['work-close', $changeId]);
        }
    }

    public function stop(string $changeId): void
    {
        if (self::id($changeId)) {
            $this->box->call(['work-stop', $changeId], '', 15);
        }
    }

    /**
     * One step in a working copy. While the live code of the box changes (a join, a rollback, a step of
     * the change lab) the box service answers "busy". The step then waits for its turn: a change
     * request does not fail because another one joins.
     *
     * @param  list<string>  $verb
     * @return array<string, mixed>
     */
    private function patient(array $verb, string $input = '', ?int $seconds = null): array
    {
        $end = now()->addSeconds(max(0, (int) config('change_lab.busy_wait_seconds', 1200)));
        while (($d = $this->box->call($verb, $input, $seconds))['busy'] ?? false) {
            if (now()->gte($end)) {
                break;
            }
            Sleep::for(5)->seconds();
        }

        return $d;
    }

    private static function id(string $id): bool
    {
        return preg_match(self::ID, $id) === 1;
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
