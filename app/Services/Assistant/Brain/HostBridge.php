<?php

namespace App\Services\Assistant\Brain;

use Illuminate\Support\Facades\Http;

/**
 * Lane wb-agent - the way the app reaches the owner's agent program on the host.
 *
 * On a box where the app runs in a container, the agent program (Claude Code) and the owner's sign-in
 * to it are in the host account, not in the container. The box service on the same machine
 * (device-control/device_control.py, POST /agent, run by host_agent.py) runs the program for one turn.
 * It is the same service, address and token as the other box calls (services.device: DEVICE_CONTROL_URL,
 * DEVICE_CONTROL_TOKEN). The call carries one mode from a fixed list, the request text and the limits.
 * It never carries a command, an argument or a folder: the owner set those at the box with
 * box_admin.py assistant agent-set.
 *
 * The bridge is used by a fact, not by a box name: the app runs in a container and the box service is set.
 */
class HostBridge
{
    public const ASK = 'ask';

    public const CODE = 'code';

    /** Work row W-0553: the verbs of the change lab the box service runs (device-control/host_lab.py, VERBS). */
    public const LAB_VERBS = ['tree-status', 'tree-open', 'tree-diff', 'tree-check', 'tree-agent', 'tree-apply', 'tree-rollback',
        // W-1111: the same steps for the working copy of one change request.
        'work-status', 'work-open', 'work-take', 'work-diff', 'work-check', 'work-agent', 'work-review', 'work-progress', 'work-stop', 'work-join', 'work-close'];

    /** True when the app runs in a container and the box service is set. */
    public function available(): bool
    {
        $mode = (string) config('assistant.program.bridge', 'auto');
        if ($mode === 'off' || ! config('services.device.url') || ! config('services.device.token')) {
            return false;
        }

        return $mode === 'on' || self::inContainer();
    }

    /** The container fact: Docker and Podman each leave a mark file at the root of a container. */
    public static function inContainer(): bool
    {
        return is_file('/.dockerenv') || is_file('/run/.containerenv');
    }

    /**
     * Runs the owner's program on the host for one turn. The answer has the shape of AgentProcess::run,
     * plus the reason the box service gave when it did not start the program.
     *
     * @param  'ask'|'code'  $mode
     * @return array{exit: ?int, output: string, errors: string, timed_out: bool, cut: bool, started: bool, reason: ?string}
     */
    public function agent(string $mode, string $input, int $seconds, int $maxBytes): array
    {
        $out = ['exit' => null, 'output' => '', 'errors' => '', 'timed_out' => false, 'cut' => false, 'started' => false, 'reason' => null];
        if (! in_array($mode, [self::ASK, self::CODE], true)) {
            return ['reason' => 'bad-mode'] + $out;
        }
        if (! $this->available()) {
            return ['reason' => 'no-bridge'] + $out;
        }
        try {
            // The box stops the program at the limit. The call waits a little longer for that answer.
            $res = Http::timeout($seconds + 15)->acceptJson()
                ->withHeaders(['X-Device-Token' => (string) config('services.device.token')])
                ->post(rtrim((string) config('services.device.url'), '/').'/agent', ['mode' => $mode, 'input' => $input, 'seconds' => $seconds, 'max_bytes' => $maxBytes]);
            $json = $res->json();
        } catch (\Throwable) {
            return ['reason' => 'no-answer'] + $out;
        }
        $json = is_array($json) ? $json : [];
        if ($res->status() !== 200) {
            $reason = is_string($json['reason'] ?? null) && preg_match('/^[a-z-]{1,40}$/', $json['reason']) === 1 ? $json['reason'] : 'refused';

            return ['reason' => $res->status() === 401 ? 'token' : $reason] + $out;
        }

        // The answer is data from an outside program. Its shape is checked and its size is bounded again here.
        return [
            'exit' => is_int($json['exit'] ?? null) ? $json['exit'] : null,
            'output' => substr(is_string($json['output'] ?? null) ? $json['output'] : '', 0, $maxBytes),
            'errors' => mb_substr(is_string($json['errors'] ?? null) ? $json['errors'] : '', 0, 500),
            'timed_out' => ($json['timed_out'] ?? false) === true,
            'cut' => ($json['cut'] ?? false) === true,
            'started' => ($json['started'] ?? false) === true,
            'reason' => null,
        ];
    }

    /**
     * Work row W-0553: one verb of the change lab, run on the host by the box service (POST /lab,
     * device-control/host_lab.py). The call carries the verb, the values of that verb, the text for
     * standard input and the limits. The box checks each value again and builds the command line
     * itself. The owner allows it at the box one time (box_admin.py lab bridge-on); until then the
     * box answers "lab-off". The answer has the shape of agent().
     *
     * @param  list<string>  $verb  the verb and its values, for example ['tree-apply', '<id>', '--hash', '<hash>']
     * @return array{exit: ?int, output: string, errors: string, timed_out: bool, cut: bool, started: bool, reason: ?string}
     */
    public function lab(array $verb, string $input, int $seconds, int $maxBytes): array
    {
        $out = ['exit' => null, 'output' => '', 'errors' => '', 'timed_out' => false, 'cut' => false, 'started' => false, 'reason' => null];
        $verb = array_values(array_filter($verb, 'is_string'));
        if ($verb === [] || ! in_array($verb[0], self::LAB_VERBS, true)) {
            return ['reason' => 'bad-verb'] + $out;
        }
        if (! $this->available()) {
            return ['reason' => 'no-bridge'] + $out;
        }
        try {
            $res = Http::timeout($seconds + 15)->acceptJson()
                ->withHeaders(['X-Device-Token' => (string) config('services.device.token')])
                ->post(rtrim((string) config('services.device.url'), '/').'/lab',
                    ['verb' => $verb[0], 'args' => array_slice($verb, 1), 'input' => $input, 'seconds' => $seconds, 'max_bytes' => $maxBytes]);
            $json = $res->json();
        } catch (\Throwable) {
            return ['reason' => 'no-answer'] + $out;
        }
        $json = is_array($json) ? $json : [];
        if ($res->status() !== 200) {
            $reason = is_string($json['reason'] ?? null) && preg_match('/^[a-z-]{1,40}$/', $json['reason']) === 1 ? $json['reason'] : 'refused';

            return ['reason' => $res->status() === 401 ? 'token' : $reason] + $out;
        }

        // The answer is data from an outside program. Its shape is checked and its size is bounded again here.
        return [
            'exit' => is_int($json['exit'] ?? null) ? $json['exit'] : null,
            'output' => substr(is_string($json['output'] ?? null) ? $json['output'] : '', 0, $maxBytes),
            'errors' => mb_substr(is_string($json['errors'] ?? null) ? $json['errors'] : '', 0, 500),
            'timed_out' => ($json['timed_out'] ?? false) === true,
            'cut' => ($json['cut'] ?? false) === true,
            'started' => ($json['started'] ?? false) === true,
            'reason' => null,
        ];
    }
}
