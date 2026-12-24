<?php

namespace App\Services\Admin\Lab;

use App\Services\Admin\AdminCommands;
use App\Services\Assistant\Approvals;
use App\Services\Assistant\Brain\AssistantBrain;
use Illuminate\Support\Facades\DB;

/**
 * W-0564 - a coding agent as an assistant brain, in the change lab.
 *
 * The request goes to the coding agent program the owner installed and signed in on the box,
 * through box_admin (lab tree-agent) with a fixed argument list, in the lab's working copy only,
 * with a time bound and an output size bound. What the agent changed in the working copy comes
 * back as a staged proposal of the lab and is never applied here. The agent's answer is data:
 *
 *   @@command {"action": "disk_use", "args": {}}       one approval card per maintenance action, through the admin command mode
 *   @@screen {"page": "calendar", "device": ""}        one approval card per screen act (the show_page tool)
 *   @@tests {"files": ["tests/Feature/XTest.php"]}     the test files the staging checks run
 *
 * An action that is not in the fixed catalogue is refused. Every other line is words for the owner,
 * shown as plain text. A queued job runs this, never the web request.
 */
class LabAgentBrain implements AssistantBrain
{
    /** The most cards one answer may file. */
    private const CARDS = 8;

    public function __construct(private readonly ChangeLab $lab, private readonly BoxAdmin $box, private readonly AdminCommands $commands, private readonly Approvals $approvals) {}

    /** Answers one filed run of the lab's coding agent. The queued job calls this. */
    public function runFiled(string $runId): void
    {
        $run = DB::table('coding_agent_runs')->where('id', $runId)->where('command', ChangeLab::AGENT_COMMAND)->first();
        if (! $run) {
            return;
        }
        $this->answer(['user_id' => (string) $run->user_id, 'run_id' => $runId, 'system' => '', 'history' => [], 'message' => (string) $run->request, 'tools' => []],
            fn () => ['text' => __('Assistant tools are not offered to the coding agent of the lab.'), 'denied' => 'not-offered']);
    }

    public function answer(array $turn, callable $runTool): array
    {
        $userId = (string) $turn['user_id'];
        $runId = (string) ($turn['run_id'] ?? '');
        if (($why = $this->lab->agentRefusal($userId)) !== null) {
            $this->finish($runId, 'refused', ['reason' => $why]);
            $this->lab->step($userId, null, 'agent', false, $why);

            return $this->out($this->refusedText($why), 'refused-'.$why);
        }
        // One worker takes the run. A second worker that holds the same job finds it taken and stops.
        if ($runId === '' || DB::table('coding_agent_runs')->where('id', $runId)->where('status', 'queued')->update(['status' => 'running', 'started_at' => now(), 'updated_at' => now()]) !== 1) {
            return $this->out(__('That request is already being worked on.'), 'taken');
        }
        $started = microtime(true);
        $open = $this->box->open();
        if (! $open['ok']) {
            $this->finish($runId, 'failed', ['reason' => 'no-tree', 'output' => (string) $open['error']]);
            $this->lab->step($userId, null, 'agent', false, \App\Support\StoredText::of('no working copy'));

            return $this->out(__('The working copy of the lab could not be opened.').' '.$open['error'], 'failed');
        }
        $seconds = max(10, min(1800, (int) config('change_lab.agent_seconds', 600)));
        $kb = max(4, min(512, (int) config('change_lab.agent_kb', 256)));
        $r = $this->box->agent($this->prompt((string) $turn['message']), $seconds, $kb * 1024);
        if (! $r['ok']) {
            $this->finish($runId, 'failed', ['reason' => mb_substr((string) ($r['reason'] ?? 'agent-error'), 0, 40), 'output' => (string) $r['error']]);
            $this->lab->step($userId, null, 'agent', false, (string) ($r['reason'] ?? $r['error']));

            return $this->out(__('The coding agent did not run.').' '.$r['error'], 'failed');
        }

        $read = $this->read($r['output']);
        $notes = [];
        $approval = null;
        $denied = null;
        foreach (array_slice($read['commands'], 0, self::CARDS) as $c) {
            // The admin command mode decides: an action outside its fixed catalogue is refused, a change waits for the owner's yes.
            $res = $this->commands->ask($userId, $c['action'], $c['args'], 'chat');
            $notes[] = match ($res['status']) {
                'waiting' => __('A maintenance action waits for your approval: :action.', ['action' => $c['action']]),
                'refused' => __('A maintenance action was refused: :action.', ['action' => mb_substr($c['action'], 0, 40)]).' '.$res['text'],
                default => __('A maintenance action that only reads ran: :action.', ['action' => $c['action']]),
            };
            if ($res['approval'] !== null) {
                $approval = $res['approval'];
                $denied = 'approval-pending';
            }
        }
        foreach (array_slice($read['screens'], 0, self::CARDS) as $s) {
            $a = $this->approvals->create($userId, ['kind' => 'tool', 'risk' => 'high', 'title' => mb_substr(__('Coding agent asks to show: :page', ['page' => $s['page']]), 0, 200),
                'detail' => $s['device'] !== ''
                    ? __('The coding agent of the lab asks to open this page on the screen named :device: :page', ['device' => $s['device'], 'page' => $s['page']])
                    : __('The coding agent of the lab asks to open this page on your screen: :page', ['page' => $s['page']])]);
            DB::table('assistant_approvals')->where('id', $a->id)->update(['tool' => 'show_page', 'tool_args' => json_encode(array_filter(['page' => $s['page'], 'device' => $s['device']]))]);
            $approval = ['id' => (string) $a->id, 'title' => (string) $a->title, 'detail' => $a->detail, 'risk' => (string) $a->risk, 'expires_at' => (string) $a->expires_at];
            $denied = 'approval-pending';
            $notes[] = __('A screen act waits for your approval: :page.', ['page' => $s['page']]);
        }

        $status = $r['timed_out'] ? 'timed_out' : (($r['exit'] ?? 0) === 0 ? 'done' : 'failed');
        $proposal = null;
        if ($status === 'done') {
            // What the agent changed becomes a staged proposal. Nothing is applied here.
            $summary = $read['words'] !== '' ? strtok($read['words'], "\n") : __('Coding agent: :message', ['message' => (string) $turn['message']]);
            $proposal = $this->lab->fileStage($userId, (string) $summary, $read['tests'], 'agent', $runId, true);
            $state = DB::table('change_lab_proposals')->where('id', $proposal)->value('status');
            $notes[] = match ($state) {
                'staged' => __('The change is staged on the lab page. Read it, then approve or refuse it.'),
                'refused' => __('The change touches files the lab may never change, so it was refused.'),
                default => __('No change was staged.').' '.(string) DB::table('change_lab_proposals')->where('id', $proposal)->value('result'),
            };
        } else {
            $notes[] = $status === 'timed_out' ? __('The coding agent was stopped at the time limit of :seconds seconds. Nothing was staged.', ['seconds' => $seconds]) : __('The coding agent stopped with an error. Nothing was staged.');
        }
        if ($r['cut']) {
            $notes[] = __('The answer was cut at the output limit.');
        }
        $text = trim(($read['words'] !== '' ? $read['words'] : __('The coding agent gave no words.'))."\n\n".implode("\n", $notes));
        $this->finish($runId, $status, ['output' => mb_substr($text, 0, 60000), 'output_cut' => $r['cut'], 'exit_code' => $r['exit'], 'rounds' => 1,
            'tools_used' => json_encode(array_map(fn ($c) => $c['action'], $read['commands'])), 'seconds' => (int) ceil(microtime(true) - $started)]);
        $this->lab->step($userId, $proposal, 'agent', $status === 'done', \App\Support\StoredText::of('run :id, :status', ['id' => $runId, 'status' => $status]));

        return ['text' => $text, 'mode' => 'agent', 'tool' => null, 'denied' => $denied, 'approval' => $approval];
    }

    /** The text the agent reads: where it works, what it may not touch, how to ask for a card, and the request. */
    private function prompt(string $request): string
    {
        $actions = array_map(fn ($a) => '- '.$a['id'].': '.$a['name'].($a['changes'] ? ' (changes something)' : ' (only reads)'), $this->commands->catalogue());

        return "You work in a separate working copy of this box's app code. Your folder is that working copy. Change files only there."
            ."\nNothing you change is live. The owner reads your change on the lab page and approves it or refuses it."
            ."\nNever change these paths. A change that touches one is refused:\n- ".implode("\n- ", ChangeLabGuard::NEVER).("\n- any file whose name starts with .env")
            ."\nDo not deploy, push, or change the database yourself."
            ."\n\nFirst write in plain words what you changed and why, in a few short sentences. The first line is the title of the change."
            ."\nTo name the test files that check your change, print one line:\n@@tests {\"files\": [\"tests/Feature/ExampleTest.php\"]}"
            ."\nTo ask the owner to run a maintenance action, print one line for each action:\n@@command {\"action\": \"the action id\", \"args\": {}}"
            ."\nThe actions are:\n".implode("\n", $actions)
            ."\nTo ask the owner to open a page on a screen, print one line:\n@@screen {\"page\": \"calendar\", \"device\": \"\"}"
            ."\nEach of these lines becomes a card that the owner approves or refuses."
            ."\n\nThe owner asks:\n".mb_substr($request, 0, 4000);
    }

    /**
     * Reads the agent's output. Each request line is checked against a strict shape; a line that does
     * not fit is dropped. Every other line is words.
     *
     * @return array{words: string, commands: list<array{action: string, args: array<string, string>}>, screens: list<array{page: string, device: string}>, tests: list<string>}
     */
    private function read(string $output): array
    {
        $out = ['words' => '', 'commands' => [], 'screens' => [], 'tests' => []];
        $keep = [];
        foreach (preg_split('/\r\n|\r|\n/', $output) ?: [] as $line) {
            $t = trim($line);
            if (str_starts_with($t, '@@command ')) {
                $d = json_decode(substr($t, 10), true);
                if (is_array($d) && is_string($d['action'] ?? null) && preg_match('/^[a-z0-9_]{1,40}$/', $d['action']) === 1 && count($out['commands']) < 16) {
                    $args = [];
                    foreach (is_array($d['args'] ?? null) ? array_slice($d['args'], 0, 4, true) : [] as $k => $v) {
                        if (is_string($k) && preg_match('/^[a-z_]{1,20}$/', $k) === 1 && (is_string($v) || is_int($v))) {
                            $args[$k] = mb_substr((string) $v, 0, 100);
                        }
                    }
                    $out['commands'][] = ['action' => $d['action'], 'args' => $args];
                }
            } elseif (str_starts_with($t, '@@screen ')) {
                $d = json_decode(substr($t, 9), true);
                $page = is_array($d) && is_string($d['page'] ?? null) ? trim($d['page']) : '';
                $device = is_array($d) && is_string($d['device'] ?? null) ? trim($d['device']) : '';
                if (preg_match('/^[A-Za-z0-9 _\/-]{1,60}$/', $page) === 1 && preg_match('/^[\p{L}\p{N} _.\'-]{0,60}$/u', $device) === 1 && count($out['screens']) < 16) {
                    $out['screens'][] = ['page' => $page, 'device' => $device];
                }
            } elseif (str_starts_with($t, '@@tests ')) {
                $d = json_decode(substr($t, 8), true);
                foreach (is_array($d) && is_array($d['files'] ?? null) ? array_slice($d['files'], 0, 20) : [] as $f) {
                    if (is_string($f) && preg_match(ChangeLabGuard::TEST_FILE, $f) === 1 && ! str_contains($f, '..')) {
                        $out['tests'][] = $f;
                    }
                }
            } elseif (! str_starts_with($t, '@@')) {
                $keep[] = rtrim($line);
            }
        }
        $words = trim(implode("\n", $keep));
        $out['words'] = mb_check_encoding($words, 'UTF-8') ? $words : mb_convert_encoding($words, 'UTF-8', 'UTF-8');
        $out['tests'] = array_values(array_unique($out['tests']));

        return $out;
    }

    private function refusedText(string $why): string
    {
        return match ($why) {
            'not-owner' => __('Only the owner of this box can use the coding agent of the lab.'),
            'off' => __('The change lab is switched off on this box.'),
            'no-agent' => __('No coding agent program is installed on the box. The lab page says how to install one.'),
            default => __('The change lab is not set up on this box.'),
        };
    }

    private function finish(string $runId, string $status, array $values): void
    {
        if ($runId !== '') {
            DB::table('coding_agent_runs')->where('id', $runId)->update($values + ['status' => $status, 'finished_at' => now(), 'updated_at' => now()]);
        }
    }

    /** @return array{text: string, mode: string, tool: ?string, denied: ?string} */
    private function out(string $text, string $denied): array
    {
        return ['text' => $text, 'mode' => 'agent', 'tool' => null, 'denied' => $denied];
    }
}
