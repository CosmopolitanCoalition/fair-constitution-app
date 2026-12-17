<?php

namespace App\Services\Assistant\Brain;

/**
 * Lane wb-agent - the owner's agent program answers an ordinary question.
 *
 * The node owner installs Claude Code on the box, signs in to it there with their own Claude
 * subscription, and switches on "Use this program to answer my questions". A spoken question or a Talk
 * message is then answered by the program, with no model key. The program runs once for the turn and
 * exits. It gets the request as text on its standard input and prints a plain answer.
 *
 * It answers in plain words only. It gets no tool, no file and no extra tool server: print mode with
 * every built-in tool turned off (ASK_FLAGS, the same list as device-control/host_agent.py). On a box where
 * the app runs in a container, the box service runs it on the host with those fixed arguments in an empty
 * folder (HostBridge, mode "ask"). Where the app runs on the host itself, the program of the owner's command
 * runs here with the same arguments, in an empty folder of this app.
 *
 * Each gate is checked again here: the owner, the agent switched on, "answer my questions" on.
 */
class AgentQuestionBrain implements AssistantBrain
{
    /**
     * The fixed arguments of a plain answer. -p prints the answer and exits; the request is read on
     * standard input. --tools "" offers no built-in tool. --disallowedTools names the tools again.
     * --strict-mcp-config with no server list starts no extra tool server.
     */
    public const ASK_FLAGS = ['-p', '--output-format', 'text', '--tools', '',
        '--disallowedTools', 'Bash,Edit,MultiEdit,Write,NotebookEdit,Read,Glob,Grep,LS,WebFetch,WebSearch,Task,TodoWrite',
        '--strict-mcp-config'];

    /** The programs that have a plain answer mode, by the name of the program file. */
    private const ASK_PROGRAMS = ['claude', 'claude.exe', 'claude.cmd'];

    /** The words a spoken answer adds, so the voice reads a short answer. */
    public const SPOKEN = "\n\nThis answer is read aloud by a voice. Answer in one to three short sentences. Use no lists, no headings, no tables and no symbols.";

    public function __construct(private readonly CodingAgent $agent, private readonly HostBridge $bridge, private readonly AgentProcess $process) {}

    /**
     * The argument list of a plain answer for the owner's command: the owner's program with the fixed
     * arguments. The owner's own arguments are not used. Empty when the program has no plain answer mode.
     *
     * @return list<string>
     */
    public static function askArgv(string $command): array
    {
        $argv = CodingAgent::argv($command);
        if ($argv === [] || ! in_array(strtolower(basename(str_replace('\\', '/', $argv[0]))), self::ASK_PROGRAMS, true)) {
            return [];
        }

        return array_merge([$argv[0]], self::ASK_FLAGS);
    }

    /**
     * @param  array{user_id: string, system: string, history: list<array{role: string, content: string}>, message: string, spoken?: bool}  $turn
     * @return array{text: string, mode: string, tool: ?string, denied: ?string}
     */
    public function answer(array $turn, callable $runTool): array
    {
        $userId = (string) $turn['user_id'];
        if (($why = $this->agent->questionRefusal($userId)) !== null) {
            return $this->out('The program on this box cannot answer questions right now.', 'router', 'program-'.$why);
        }
        $s = $this->agent->settings($userId);
        $seconds = max(CodingAgent::TIME_MIN, min($s['time_limit_seconds'], (int) config('assistant.program.question_seconds', 45)));
        $maxBytes = max(CodingAgent::OUTPUT_KB_MIN, min($s['output_limit_kb'], (int) config('assistant.program.question_kb', 16))) * 1024;
        $prompt = $this->prompt($turn);
        $started = microtime(true);

        if ($this->agent->onHost()) {
            $r = $this->bridge->agent(HostBridge::ASK, $prompt, $seconds, $maxBytes);
        } else {
            $r = $this->process->run(self::askArgv($s['command']), $this->emptyFolder(), $prompt, $seconds, $maxBytes) + ['reason' => null];
        }

        $status = match (true) {
            ($r['reason'] ?? null) !== null => 'box-'.$r['reason'],
            ! $r['started'] => 'did-not-start',
            $r['timed_out'] => 'timed-out',
            ! $r['cut'] && $r['exit'] !== null && $r['exit'] !== 0 => 'exit-code',
            default => 'done',
        };
        $text = trim((string) $r['output']);
        $text = mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        // The audit line holds the status and the time. It never holds the question or the answer.
        $this->agent->audit($userId, 'agent.ask', ['status' => $status, 'seconds' => (int) ceil(microtime(true) - $started), 'cut' => (bool) $r['cut']]);

        if ($status !== 'done' || $text === '') {
            return $this->out(match ($status) {
                'box-busy' => 'The program on this box is answering another request. Ask again in a moment.',
                'box-no-agent', 'box-not-installed', 'box-no-folder' => 'The program on this box is not set up yet. The owner sets it at the box.',
                'box-ask-not-supported' => 'The program set on this box cannot give a plain answer.',
                'timed-out' => 'The program on this box took too long to answer.',
                default => 'The program on this box did not answer.',
            }, 'error', 'program-'.$status);
        }
        if ($r['cut']) {
            $text .= "\n\nThe answer was cut at the output limit.";
        }

        return ['text' => $text, 'mode' => 'program', 'tool' => null, 'denied' => null];
    }

    /** The text the program reads: the same standing instructions as a model, the recent messages and the question. */
    private function prompt(array $turn): string
    {
        $lines = [];
        foreach ($turn['history'] ?? [] as $h) {
            $lines[] = (($h['role'] ?? '') === 'assistant' ? 'Assistant: ' : 'Person: ').(string) ($h['content'] ?? '');
        }

        return (string) $turn['system']
            ."\n\nYou answer in plain words only. Here you have no tools and no files. If the person asks you to change something, say what they can say or open instead."
            .(! empty($turn['spoken']) ? self::SPOKEN : '')
            .($lines === [] ? '' : "\n\nRecent messages:\n".implode("\n", $lines))
            ."\n\nThe person asks:\n".(string) $turn['message'];
    }

    /** An empty folder of this app that the program starts in, so it finds no project files. */
    private function emptyFolder(): string
    {
        $path = storage_path('app/agent-ask');
        if (! is_dir($path)) {
            @mkdir($path, 0700, true);
        }

        return (string) (realpath($path) ?: $path);
    }

    /** @return array{text: string, mode: string, tool: null, denied: string} */
    private function out(string $text, string $mode, string $denied): array
    {
        return ['text' => $text, 'mode' => $mode, 'tool' => null, 'denied' => $denied];
    }
}
