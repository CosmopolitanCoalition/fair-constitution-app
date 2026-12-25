<?php

namespace App\Services\Assistant\Brain;

use App\Jobs\Assistant\CodingAgentTurnJob;
use App\Jobs\Assistant\CodingAgentWriteJob;
use App\Services\Assistant\Approvals;
use App\Services\Node\NodeChoices;
use App\Support\DisplaySession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0564 - the settings, the gates and the record of the coding agent brain.
 *
 * The node owner installs a coding agent program on the box and signs in to it there. This class
 * holds the owner's settings for it: the command, the folders it may work in and the limits. It
 * is off until the owner switches it on. It answers "may this person use it right now", it files
 * a run for the queue, and it files every write the agent proposes outside its folder as an
 * approval card. This app stores no key or password of the agent tool.
 */
class CodingAgent
{
    /** The tool name an approval card carries when it stands for a write the agent proposed. */
    public const WRITE_TOOL = 'agent_write';

    public const TIME_MIN = 10;

    public const TIME_MAX = 1800;

    public const OUTPUT_KB_MIN = 4;

    public const OUTPUT_KB_MAX = 512;

    /** The largest file content one proposed write may carry. */
    public const WRITE_MAX_BYTES = 65536;

    /** Folder and file names a proposed write never touches, at any depth. */
    private const NEVER_NAMES = ['.ssh', '.gnupg', '.aws', '.kube', '.docker', '.git', 'authorized_keys', 'shadow', 'gshadow', 'passwd', 'sudoers', 'credentials', 'credentials.json',
        '.bashrc', '.bash_profile', '.bash_login', '.profile', '.zshrc', '.zprofile', '.zshenv', 'crontab'];

    /** System places a proposed write never touches, and a working folder is never inside. */
    private const NEVER_ROOTS = ['/etc', '/boot', '/dev', '/proc', '/sys', '/root', '/bin', '/sbin', '/lib', '/lib64', '/usr', '/var/lib', '/var/run', '/var/spool', '/run'];

    public function __construct(private readonly NodeChoices $choices) {}

    /** False on a box that has not run the database update for this feature. */
    public function ready(): bool
    {
        try {
            return Schema::hasTable('coding_agent_settings') && Schema::hasTable('coding_agent_runs');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The owner's settings, or the defaults when none are saved. The default is off.
     *
     * @return array{enabled: bool, every_turn: bool, answer_questions: bool, command: string, folders: list<string>, working_folder: string, time_limit_seconds: int, output_limit_kb: int}
     */
    public function settings(string $userId): array
    {
        $row = $this->ready() ? DB::table('coding_agent_settings')->where('user_id', $userId)->first() : null;
        $folders = $row ? json_decode((string) ($row->folders ?? '[]'), true) : [];

        return [
            'enabled' => (bool) ($row->enabled ?? false),
            'every_turn' => (bool) ($row->every_turn ?? false),
            // Lane wb-agent: the program answers the owner's ordinary questions. Off by default.
            'answer_questions' => (bool) ($row->answer_questions ?? false),
            'command' => (string) ($row->command ?? ''),
            'folders' => array_values(array_filter(is_array($folders) ? $folders : [], 'is_string')),
            'working_folder' => (string) ($row->working_folder ?? ''),
            'time_limit_seconds' => $this->clamp((int) ($row->time_limit_seconds ?? 120), self::TIME_MIN, self::TIME_MAX),
            'output_limit_kb' => $this->clamp((int) ($row->output_limit_kb ?? 64), self::OUTPUT_KB_MIN, self::OUTPUT_KB_MAX),
        ];
    }

    /**
     * Saves the owner's settings. Returns a plain message when a value is refused, else null.
     * Switching the agent on needs a command, at least one allowed folder and a working folder
     * inside an allowed folder. On a box where the program runs on the host (HostBridge), the
     * owner sets the command and the folder at the box, so the saved ones are kept as they are.
     *
     * @param  array<string, mixed>  $d
     */
    public function save(string $userId, array $d): ?string
    {
        if (! $this->isOwner($userId)) {
            return __('Only the owner of this box can change the coding agent.');
        }
        $onHost = $this->onHost();
        $folders = [];
        foreach ($onHost ? [] : (array) ($d['folders'] ?? []) as $f) {
            $f = $this->tidy((string) $f);
            if ($f === '') {
                continue;
            }
            if (($why = $this->folderProblem($f)) !== null) {
                return $why;
            }
            $folders[] = $f;
        }
        $folders = array_values(array_unique($folders));
        $working = $this->tidy((string) ($d['working_folder'] ?? ''));
        $command = trim((string) ($d['command'] ?? ''));
        if ($onHost) {
            // These folders are on the host, not where this app runs, so they are not checked or changed here.
            $kept = $this->settings($userId);
            [$folders, $working, $command] = [$kept['folders'], $kept['working_folder'], $kept['command']];
        }
        $enabled = (bool) ($d['enabled'] ?? false);
        $questions = (bool) ($d['answer_questions'] ?? false);

        if ($command !== '' && self::argv($command) === []) {
            return __('The command could not be read. Check the quotation marks.');
        }
        if (! $onHost && $working !== '' && ! $this->allowed($working, $folders)) {
            return __('The working folder must be inside one of the allowed folders, and it must exist.');
        }
        if ($enabled && ! $onHost && ($command === '' || $folders === [] || $working === '')) {
            return __('To switch the coding agent on, give the command, at least one allowed folder and the working folder.');
        }
        if ($questions && ! $enabled) {
            return __('To let the program answer your questions, switch the coding agent on as well.');
        }

        $values = [
            'enabled' => $enabled,
            'every_turn' => (bool) ($d['every_turn'] ?? false),
            'command' => $command === '' ? null : mb_substr($command, 0, 500),
            'folders' => json_encode($folders),
            'working_folder' => $working === '' ? null : $working,
            'time_limit_seconds' => $this->clamp((int) ($d['time_limit_seconds'] ?? 120), self::TIME_MIN, self::TIME_MAX),
            'output_limit_kb' => $this->clamp((int) ($d['output_limit_kb'] ?? 64), self::OUTPUT_KB_MIN, self::OUTPUT_KB_MAX),
            'updated_at' => now(),
        ];
        // A box before its database update has no column for this setting. The other settings are still saved.
        if (rescue(fn () => Schema::hasColumn('coding_agent_settings', 'answer_questions'), false, false)) {
            $values['answer_questions'] = $questions;
        } elseif ($questions) {
            return __('This box needs its database update before the program can answer your questions.');
        }
        if (DB::table('coding_agent_settings')->where('user_id', $userId)->exists()) {
            DB::table('coding_agent_settings')->where('user_id', $userId)->update($values);
        } else {
            DB::table('coding_agent_settings')->insert($values + ['user_id' => $userId, 'created_at' => now()]);
        }
        $this->audit($userId, 'agent.settings', ['enabled' => $enabled, 'answer_questions' => $questions]);

        return null;
    }

    /** The owner of the node is a signed-in person with the operator flag. One row is read by its key. */
    public function isOwner(string $userId): bool
    {
        try {
            return (bool) DB::table('users')->where('id', $userId)->whereNull('deleted_at')->value('is_operator');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Why this person cannot use the coding agent right now, or null when they can. The same check
     * runs when a turn is filed and again when the queue starts the run.
     */
    public function refusal(string $userId): ?string
    {
        if (! $this->ready()) {
            return 'not-installed';
        }
        if (! $this->isOwner($userId)) {
            return 'not-owner';
        }
        $s = $this->settings($userId);
        if (! $s['enabled']) {
            return 'off';
        }
        // On a box where the program runs on the host, the box checks the program and its folder at each run.
        if ($this->onHost()) {
            return null;
        }
        if (self::argv($s['command']) === []) {
            return 'no-command';
        }
        if (! $this->allowed($s['working_folder'], $s['folders'])) {
            return 'folder-not-allowed';
        }

        return null;
    }

    /** True when the program runs on the host through the box service, not in this app's own process. */
    public function onHost(): bool
    {
        return app(HostBridge::class)->available();
    }

    /**
     * Lane wb-agent. Why the program cannot answer this person's ordinary questions right now, or null
     * when it can. It needs the owner, the agent switched on, and the owner's "answer my questions"
     * setting. Where the program runs in this app's own process, the command must be set too.
     */
    public function questionRefusal(string $userId): ?string
    {
        if (! $this->ready()) {
            return 'not-installed';
        }
        if (! $this->isOwner($userId)) {
            return 'not-owner';
        }
        $s = $this->settings($userId);
        if (! $s['enabled']) {
            return 'off';
        }
        if (! $s['answer_questions']) {
            return 'questions-off';
        }
        if (! $this->onHost() && AgentQuestionBrain::askArgv($s['command']) === []) {
            return 'no-ask-command';
        }

        return null;
    }

    /**
     * Does the program answer this person's ordinary questions? Only on the owner's full sign-in: a
     * display opened with a PIN, a guest or a lock never reaches it.
     */
    public function answersQuestions(string $userId): bool
    {
        return ! $this->limitedSession() && $this->questionRefusal($userId) === null;
    }

    /** Does this turn ask for the coding agent? The conversation's own choice comes first. */
    public function wanted(string $userId, ?string $choice): bool
    {
        if ($choice === 'agent') {
            return true;
        }
        if ($choice !== null && $choice !== '') {
            return false;
        }
        if (! $this->ready()) {
            return false;
        }

        return ($this->choices->get($userId, 'voice')['brain'] ?? null) === 'agent' || $this->settings($userId)['every_turn'];
    }

    /**
     * Does the coding agent take this turn? It does when the turn asks for it, the request comes from
     * the owner's full sign-in and no gate refuses. Nothing is filed here.
     */
    public function takes(string $userId, ?string $choice): bool
    {
        // A shared display that a PIN opened, a guest uses or a lock holds is never the owner's full sign-in.
        if ($this->limitedSession()) {
            return false;
        }

        return $this->wanted($userId, $choice) && $this->refusal($userId) === null;
    }

    /**
     * Files one turn for the coding agent and puts its job on the queue. Returns the answer the
     * asking screen shows now, or null when this turn does not go to the agent. The web process
     * starts no program here.
     *
     * @param  list<array{role: string, text: string}>  $history
     * @param  array<string, mixed>  $chat
     * @return array{text: string, mode: string, tool: ?string, denied: ?string, run: string}|null
     */
    public function file(string $userId, string $message, array $history, array $chat): ?array
    {
        if (! $this->takes($userId, is_string($chat['brain'] ?? null) ? $chat['brain'] : null)) {
            return null;
        }
        $s = $this->settings($userId);
        $recent = [];
        foreach (array_slice($history, -((int) config('assistant.history_turns', 12))) as $h) {
            $recent[] = ['role' => ($h['role'] ?? '') === 'assistant' ? 'assistant' : 'user', 'text' => mb_substr((string) ($h['text'] ?? ''), 0, 2000)];
        }
        $id = (string) Str::uuid();
        DB::table('coding_agent_runs')->insert([
            'id' => $id, 'user_id' => $userId,
            'conversation_id' => is_string($chat['conversation'] ?? null) ? $chat['conversation'] : null,
            'status' => 'queued', 'request' => mb_substr($message, 0, 4000),
            'turn' => json_encode(['role' => mb_substr(trim((string) ($chat['role'] ?? '')), 0, 2000), 'summary' => mb_substr(trim((string) ($chat['summary'] ?? '')), 0, 6000), 'history' => $recent]
                + (empty($chat['earlier']) ? [] : ['earlier' => $chat['earlier']])
                // W-1113: the assistant the turn belongs to. Its tool list is read again when the queue runs the turn.
                + (($chat['session'] ?? null) instanceof \App\Services\Assistant\Sessions\SessionScope ? ['assistant' => $chat['session']->assistantId] : [])),
            'command' => $s['command'], 'working_folder' => $s['working_folder'],
            'created_at' => now(), 'updated_at' => now(),
        ]);
        CodingAgentTurnJob::dispatch($id);

        return ['text' => __('The coding agent is working on that. The answer will be on the coding agent page when it is done.'), 'mode' => 'agent', 'tool' => null, 'denied' => null, 'run' => $id];
    }

    /**
     * True when the request being answered comes from a shared display in a limited state: opened
     * with a PIN, used by a guest, or locked. A queue worker has no such session.
     */
    private function limitedSession(): bool
    {
        try {
            $request = request();

            return DisplaySession::openedByPin($request) || DisplaySession::mode($request) !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    /** Closes a run with its result. */
    public function finish(string $runId, string $status, array $values = []): void
    {
        if ($runId === '' || ! $this->ready()) {
            return;
        }
        DB::table('coding_agent_runs')->where('id', $runId)->update($values + ['status' => $status, 'finished_at' => now(), 'updated_at' => now()]);
    }

    /**
     * The owner's newest runs, for the page.
     *
     * @return list<array<string, mixed>>
     */
    public function runs(string $userId, int $limit = 20): array
    {
        if (! $this->ready()) {
            return [];
        }

        return DB::table('coding_agent_runs')->where('user_id', $userId)->orderByDesc('created_at')->limit($limit)->get()
            ->map(fn ($r) => $this->runRow($r))->all();
    }

    /** One run of this person, or null. */
    public function run(string $userId, string $runId): ?array
    {
        $r = $this->ready() ? DB::table('coding_agent_runs')->where('id', $runId)->where('user_id', $userId)->first() : null;

        return $r ? $this->runRow($r) : null;
    }

    /** @return array<string, mixed> */
    private function runRow(object $r): array
    {
        return [
            'id' => (string) $r->id, 'status' => (string) $r->status, 'reason' => $r->reason,
            'request' => (string) $r->request, 'output' => $r->output, 'output_cut' => (bool) $r->output_cut,
            'working_folder' => $r->working_folder, 'exit_code' => $r->exit_code, 'rounds' => (int) $r->rounds, 'seconds' => $r->seconds,
            'tools_used' => json_decode((string) ($r->tools_used ?? '[]'), true) ?: [],
            'writes' => json_decode((string) ($r->writes ?? '[]'), true) ?: [],
            'created_at' => (string) $r->created_at, 'finished_at' => $r->finished_at,
        ];
    }

    /**
     * Files one write the agent proposed outside its folder as an approval card. The card is high
     * risk, so it is decided on the screen and never by voice. A path on the never list is refused
     * here and no card is made. A path inside the working folder needs no card: the agent writes
     * there itself.
     *
     * @return array{path: string, bytes: int, status: string, approval: ?string}
     */
    public function proposeWrite(string $userId, string $runId, string $workingFolder, string $path, string $content): array
    {
        $bytes = strlen($content);
        $resolved = $this->resolve($path);
        $out = ['path' => mb_substr($resolved ?? $path, 0, 500), 'bytes' => $bytes, 'approval' => null];
        if ($resolved === null) {
            return $out + ['status' => 'refused-path'];
        }
        if ($this->inside($resolved, $workingFolder)) {
            return $out + ['status' => 'inside-folder'];
        }
        if ($this->never($resolved)) {
            return $out + ['status' => 'refused-never'];
        }
        if ($bytes > self::WRITE_MAX_BYTES) {
            return $out + ['status' => 'refused-size'];
        }
        $args = json_encode(['run' => $runId, 'path' => $resolved, 'content' => $content]);
        if ($args === false) {
            // Content that is not text cannot be shown to the owner, so it is not filed.
            return $out + ['status' => 'refused-content'];
        }
        $a = app(Approvals::class)->create($userId, [
            'kind' => 'agent_write', 'risk' => 'high', 'tool' => self::WRITE_TOOL,
            'title' => mb_substr(__('Coding agent wants to write: :resolved', ['resolved' => $resolved]), 0, 200),
            'detail' => __("File: :resolved\nSize: :bytes bytes\n\n:content:value", ['resolved' => $resolved, 'bytes' => $bytes, 'content' => mb_substr($content, 0, 1500), 'value' => (mb_strlen($content) > 1500 ? "\n".trans_choice('{1} ... (:count more character is not shown here)|[2,*] ... (:count more characters are not shown here)', (int) (mb_strlen($content) - 1500), ['count' => mb_strlen($content) - 1500]) : '')]),
        ]);
        DB::table('assistant_approvals')->where('id', $a->id)->update(['tool' => self::WRITE_TOOL, 'tool_args' => $args]);

        return ['approval' => (string) $a->id, 'status' => 'waiting'] + $out;
    }

    /**
     * The owner approved a proposed write. The file is written by a queued job, never by the web
     * process. Returns the words for the screen.
     */
    public function approvedWrite(string $approvalId): string
    {
        if ($this->limitedSession()) {
            // A yes given on a display that a PIN opened is not the owner's full sign-in. Nothing is written.
            $text = __('A write by the coding agent is approved on the owner\'s own sign-in, not on a display opened with a PIN. Nothing was written.');
            DB::table('assistant_approvals')->where('id', $approvalId)->update(['result' => $text, 'updated_at' => now()]);

            return $text;
        }
        CodingAgentWriteJob::dispatch($approvalId);

        return __('Approved. The file is being written now.');
    }

    /**
     * Writes the file of an approved request. Every gate is checked again at this moment: the
     * request is approved and is the owner's, the path is still off the never list, and the folder
     * it goes into exists. Returns the words recorded on the request.
     */
    public function applyWrite(string $approvalId): string
    {
        $a = DB::table('assistant_approvals')->where('id', $approvalId)->where('tool', self::WRITE_TOOL)->first();
        if (! $a || $a->status !== 'approved') {
            return __('That request is not approved.');
        }
        $args = json_decode((string) $a->tool_args, true) ?: [];
        $path = $this->resolve((string) ($args['path'] ?? ''));
        $content = (string) ($args['content'] ?? '');
        $text = match (true) {
            ! $this->isOwner((string) $a->user_id) => __('Only the owner of this box can approve a write by the coding agent.'),
            $path === null || $this->never($path) => __('That file is on the list the coding agent never writes to.'),
            // The place the path leads to changed after the owner read the card. The owner approved the other place.
            $path !== (string) ($args['path'] ?? '') => __('The path now leads to a different place than the one approved. Nothing was written.'),
            strlen($content) > self::WRITE_MAX_BYTES => __('That file is too large.'),
            ! is_dir(dirname($path)) => __('The folder for that file does not exist.'),
            is_dir($path) => __('That path is a folder, not a file.'),
            default => null,
        };
        $done = false;
        if ($text === null) {
            $done = @file_put_contents($path, $content, LOCK_EX) !== false;
            $text = $done ? __('Written: :path', ['path' => $path]) : __('The file could not be written. The queue user may not have the right to write there.');
        }
        DB::table('assistant_approvals')->where('id', $approvalId)->update(['result' => mb_substr($text, 0, 4000), 'updated_at' => now()]);
        $this->markWrite((string) ($args['run'] ?? ''), $approvalId, $done ? 'written' : 'not-written');
        $this->audit((string) $a->user_id, 'agent.write', ['path' => (string) $path, 'written' => $done]);

        return $text;
    }

    /** Records on the run what became of one proposed write. */
    private function markWrite(string $runId, string $approvalId, string $status): void
    {
        $run = $runId !== '' && $this->ready() ? DB::table('coding_agent_runs')->where('id', $runId)->first() : null;
        if (! $run) {
            return;
        }
        $writes = json_decode((string) ($run->writes ?? '[]'), true) ?: [];
        foreach ($writes as &$w) {
            if (($w['approval'] ?? null) === $approvalId) {
                $w['status'] = $status;
            }
        }
        unset($w);
        DB::table('coding_agent_runs')->where('id', $runId)->update(['writes' => json_encode($writes), 'updated_at' => now()]);
    }

    /**
     * Splits the owner's command into the program and its arguments. Quotation marks group words.
     * No shell reads the command, so nothing in it or in a request can start a second program.
     *
     * @return list<string> empty when the command is blank or a quotation mark is left open
     */
    public static function argv(string $command): array
    {
        $out = [];
        $word = '';
        $has = false;
        $quote = null;
        $command = trim($command);
        for ($i = 0, $n = strlen($command); $i < $n; $i++) {
            $c = $command[$i];
            if ($quote !== null) {
                if ($c === $quote) {
                    $quote = null;
                } else {
                    $word .= $c;
                }
            } elseif ($c === '"' || $c === "'") {
                $quote = $c;
                $has = true;
            } elseif ($c === ' ' || $c === "\t") {
                if ($has) {
                    $out[] = $word;
                    $word = '';
                    $has = false;
                }
            } else {
                $word .= $c;
                $has = true;
            }
        }
        if ($quote !== null) {
            return [];
        }
        if ($has) {
            $out[] = $word;
        }

        return ($out[0] ?? '') === '' ? [] : $out;
    }

    /**
     * Is this folder inside one of the allowed folders? The folder must exist. Links are followed
     * first, so a link that points outside the allowed folders is refused.
     *
     * @param  list<string>  $folders
     */
    public function allowed(string $folder, array $folders): bool
    {
        $real = $folder === '' ? false : realpath($folder);
        if ($real === false || ! is_dir($real) || $this->folderProblem($real) !== null) {
            return false;
        }
        foreach ($folders as $root) {
            $rootReal = realpath($root);
            if ($rootReal !== false && is_dir($rootReal) && $this->inside($real, $rootReal)) {
                return true;
            }
        }

        return false;
    }

    /** Is $path the folder $root or below it? Both are compared as written, with one kind of slash. */
    public function inside(string $path, string $root): bool
    {
        $p = rtrim(str_replace('\\', '/', $path), '/');
        $r = rtrim(str_replace('\\', '/', $root), '/');
        if ($r === '') {
            return false;
        }

        return $p === $r || str_starts_with($p.'/', $r.'/');
    }

    /** Why a folder cannot be on the allowed list, or null when it can. */
    private function folderProblem(string $folder): ?string
    {
        $real = realpath($folder);
        if ($real === false || ! is_dir($real)) {
            return __('This folder does not exist on the box: :folder', ['folder' => $folder]);
        }
        $norm = rtrim(str_replace('\\', '/', $real), '/');
        if ($norm === '' || preg_match('/^[A-Za-z]:$/', $norm)) {
            return __('The whole disk cannot be an allowed folder. Choose one folder.');
        }
        $app = realpath(base_path()) ?: base_path();
        if ($this->inside($real, $app) || $this->inside($app, $real)) {
            return __('The folder of this app holds its settings and keys. Choose a folder outside it.');
        }
        foreach (self::NEVER_ROOTS as $root) {
            if ($this->inside($norm, $root)) {
                return __('System folders cannot be allowed folders. Choose a folder of your own.');
            }
        }
        foreach (explode('/', $norm) as $part) {
            if (in_array(strtolower($part), self::NEVER_NAMES, true)) {
                return __('A folder that holds keys or sign-in files cannot be an allowed folder.');
            }
        }

        return null;
    }

    /** True when a proposed write must be refused whatever the owner says: keys, sign-in files, system places and this app. */
    public function never(string $path): bool
    {
        $norm = str_replace('\\', '/', $path);
        foreach (self::NEVER_ROOTS as $root) {
            if ($this->inside($norm, $root)) {
                return true;
            }
        }
        if ($this->inside($norm, realpath(base_path()) ?: base_path())) {
            return true;
        }
        foreach (explode('/', strtolower($norm)) as $part) {
            if (in_array($part, self::NEVER_NAMES, true) || str_starts_with($part, '.env') || str_starts_with($part, 'id_rsa') || str_starts_with($part, 'id_ed25519')
                || str_ends_with($part, '.pem') || str_ends_with($part, '.key')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The full path a proposed write points at. The path must be a full path. Steps like ".." are
     * worked out first, then the part that exists is followed through its links. Returns null for
     * a path that is not a full path.
     */
    public function resolve(string $path): ?string
    {
        $path = str_replace('\\', '/', trim($path));
        if ($path === '' || str_contains($path, "\0") || ! ($path[0] === '/' || preg_match('/^[A-Za-z]:\//', $path))) {
            return null;
        }
        $prefix = $path[0] === '/' ? '/' : substr($path, 0, 3);
        $parts = [];
        foreach (explode('/', substr($path, strlen($prefix))) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);

                continue;
            }
            $parts[] = $part;
        }
        if ($parts === []) {
            return null;
        }
        // Follow links on the deepest part that exists. The rest is added back as written.
        $rest = [];
        while ($parts !== []) {
            $real = realpath($prefix.implode('/', $parts));
            if ($real !== false) {
                return rtrim(str_replace('\\', '/', $real), '/').($rest === [] ? '' : '/'.implode('/', array_reverse($rest)));
            }
            $rest[] = array_pop($parts);
        }

        return rtrim($prefix, '/').'/'.implode('/', array_reverse($rest));
    }

    private function tidy(string $folder): string
    {
        $folder = trim($folder);

        return $folder === '' ? '' : mb_substr(rtrim(str_replace('\\', '/', $folder), '/') ?: '/', 0, 500);
    }

    private function clamp(int $v, int $min, int $max): int
    {
        return max($min, min($max, $v));
    }

    /** One line in the node's audit log. A missing audit sink does not undo what was done. */
    public function audit(string $userId, string $event, array $payload): void
    {
        try {
            app(\App\Services\AuditService::class)->append('assistant', $event, $payload, 'users', $userId);
        } catch (\Throwable) {
        }
    }
}
