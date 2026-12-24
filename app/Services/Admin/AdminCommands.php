<?php

namespace App\Services\Admin;

use App\Services\Assistant\Approvals;
use App\Support\DisplaySession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * W-0552 - admin command mode for the node owner.
 *
 * The owner picks a maintenance action from the fixed catalogue below, on the commands page or by
 * asking the assistant. There is no command text: an action is a class in this catalogue or it does
 * not exist. A read action runs at once. A change action files an approval request that shows
 * exactly what will run, and runs once after the owner approves it on their own screen.
 * Every request is kept in admin_command_runs with who asked, what was run and the result.
 */
class AdminCommands
{
    /** The whole catalogue. An action that is not in this list cannot be asked for. */
    public const ACTIONS = [
        Actions\DiskUse::class,
        Actions\QueueState::class,
        Actions\FailedJobs::class,
        Actions\RetryFailedJob::class,
        Actions\ClearRouteCache::class,
        Actions\BackupNow::class,
        Actions\LastBackupCheck::class,
    ];

    /** The most text one result keeps. */
    private const OUTPUT_CHARS = 4000;

    private const OUTPUT_LINES = 60;

    /** How long a change waits for the owner's yes. */
    private const APPROVAL_MINUTES = 10;

    /** The most rows the record list shows. */
    private const LIST_ROWS = 50;

    /** The most words a chat message has when it asks for an action. */
    private const CHAT_WORDS = 12;

    private ?bool $ready = null;

    public function __construct(private readonly Approvals $approvals) {}

    /**
     * True for the node owner on their own signed-in session. A shared display is refused in every
     * state: opened with a PIN, in guest mode, locked, or signed in fully.
     */
    public function mayUse(Request $request): bool
    {
        return DisplaySession::operator($request) && ! DisplaySession::isKiosk($request);
    }

    /** True when this node has the tables the record and the approval need. */
    public function ready(): bool
    {
        return $this->ready ??= Schema::hasTable('admin_command_runs') && Schema::hasTable('assistant_approvals');
    }

    public function action(string $id): ?AdminAction
    {
        foreach (self::ACTIONS as $class) {
            $action = app($class);
            if ($action->id() === $id) {
                return $action;
            }
        }

        return null;
    }

    /**
     * The catalogue for the page: every action with its description and its read or change mark.
     *
     * @return list<array{id: string, name: string, description: string, changes: bool, fields: array<string, string>}>
     */
    public function catalogue(): array
    {
        $out = [];
        foreach (self::ACTIONS as $class) {
            $a = app($class);
            $out[] = ['id' => $a->id(), 'name' => $a->name(), 'description' => $a->description(), 'changes' => $a->changes(), 'fields' => $a->fields()];
        }

        return $out;
    }

    /**
     * Finds the catalogue action a chat message asks for. The longest matching phrase wins.
     * A job id in the message is passed on as the job value.
     *
     * @return array{action: string, args: array<string, string>}|null
     */
    public function match(string $text): ?array
    {
        $plain = ' '.trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9 -]+/', ' ', strtolower($text)))).' ';
        $best = null;
        $length = 0;
        foreach (self::ACTIONS as $class) {
            $action = app($class);
            foreach ($action->phrases() as $phrase) {
                if (strlen($phrase) > $length && str_contains($plain, ' '.$phrase)) {
                    $best = $action;
                    $length = strlen($phrase);
                }
            }
        }
        if ($best === null) {
            return null;
        }
        $args = [];
        if (isset($best->fields()['job']) && preg_match('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/', strtolower($text), $m)) {
            $args['job'] = $m[0];
        }

        return ['action' => $best->id(), 'args' => $args];
    }

    /**
     * The assistant's answer to a chat message that asks for a maintenance action, or null when the
     * message asks for none or the person is not the owner. The caller then answers as usual.
     *
     * @return array<string, mixed>|null
     */
    public function chat(Request $request, string $message): ?array
    {
        // A request for an action is a short sentence. A longer message is conversation and goes to the assistant.
        if (count(preg_split('/\s+/', trim($message)) ?: []) > self::CHAT_WORDS) {
            return null;
        }
        $asked = $this->match($message);
        if ($asked === null || ! $this->ready()) {
            return null;
        }
        if (! $this->mayUse($request)) {
            // The owner on a shared display is told why. Anyone else gets the usual assistant.
            return DisplaySession::operator($request)
                ? ['text' => __('Maintenance actions do not run on a shared display. Use your own device.'), 'mode' => 'router', 'tool' => 'admin', 'denied' => 'admin-display']
                : null;
        }
        $res = $this->ask((string) $request->user()->id, $asked['action'], $asked['args'], 'chat');
        $reply = ['text' => $res['text'], 'mode' => 'router', 'tool' => 'admin',
            'denied' => match ($res['status']) {
                'waiting' => 'approval-pending', 'refused' => 'admin-refused', default => null
            }];

        return $res['approval'] ? $reply + ['approval' => $res['approval']] : $reply;
    }

    /**
     * One request for an action. The caller has checked that the person is the owner.
     * status is "done" or "failed" for a read action that ran, "waiting" for a change that now waits
     * for approval, and "refused" for an unknown action or a wrong value. Nothing runs when refused.
     *
     * @return array{status: string, text: string, run_id: ?string, approval: ?array<string, mixed>}
     */
    public function ask(string $userId, string $actionId, array $args, string $via): array
    {
        $action = $this->action($actionId);
        if ($action === null) {
            return ['status' => 'refused', 'text' => __('That is not one of the maintenance actions. Nothing was run.'), 'run_id' => null, 'approval' => null];
        }
        try {
            $args = $action->check($args);
        } catch (InvalidArgumentException $e) {
            return ['status' => 'refused', 'text' => $e->getMessage(), 'run_id' => null, 'approval' => null];
        }
        $preview = mb_substr($action->preview($args), 0, 300);
        $row = ['user_id' => $userId, 'action' => $action->id(), 'args' => json_encode($args), 'changes' => $action->changes(),
            'preview' => $preview, 'via' => $via === 'chat' ? 'chat' : 'page', 'created_at' => now(), 'updated_at' => now()];

        if (! $action->changes()) {
            $id = (string) Str::uuid();
            DB::table('admin_command_runs')->insert(['id' => $id, 'status' => 'running'] + $row);
            [$ok, $text] = $this->execute($action, $args);
            DB::table('admin_command_runs')->where('id', $id)->update(['status' => $ok ? 'done' : 'failed', 'output' => $text, 'finished_at' => now(), 'updated_at' => now()]);

            return ['status' => $ok ? 'done' : 'failed', 'text' => $text, 'run_id' => $id, 'approval' => null];
        }

        // A change waits for a yes. The same change asked twice is filed once.
        $waiting = DB::table('admin_command_runs')->where('user_id', $userId)->where('status', 'waiting')->where('action', $action->id())
            ->where('args', $row['args'])->where('expires_at', '>', now())->orderByDesc('created_at')->first();
        $approval = $waiting ? $this->approvals->find($userId, (string) $waiting->approval_id) : null;
        if (! $approval || $approval->status !== 'pending') {
            $approval = $this->approvals->create($userId, ['kind' => 'admin', 'title' => mb_substr(__('Run: :name', ['name' => $action->name()]), 0, 200),
                'detail' => $action->description()."\n".__('This will run: :preview', ['preview' => $preview]), 'risk' => 'high', 'minutes' => self::APPROVAL_MINUTES]);
            $id = (string) Str::uuid();
            DB::table('admin_command_runs')->insert(['id' => $id, 'status' => 'waiting', 'approval_id' => $approval->id, 'expires_at' => $approval->expires_at] + $row);
        } else {
            $id = (string) $waiting->id;
        }

        return ['status' => 'waiting', 'text' => __('That changes something on this box, so it needs your approval. Read what will run, then approve or reject it on your screen.'), 'run_id' => $id,
            'approval' => ['id' => (string) $approval->id, 'title' => (string) $approval->title, 'detail' => $approval->detail, 'risk' => (string) $approval->risk, 'expires_at' => (string) $approval->expires_at]];
    }

    /** True when this approval request stands for a maintenance action of this person. */
    public function owns(string $userId, string $approvalId): bool
    {
        return $this->ready() && DB::table('admin_command_runs')->where('approval_id', $approvalId)->where('user_id', $userId)->exists();
    }

    /**
     * Called after the owner decided the approval request on their screen. A yes runs the action
     * once and returns its result. A no closes the request and nothing runs.
     */
    public function decided(string $userId, string $approvalId, bool $approve): ?string
    {
        $mine = DB::table('admin_command_runs')->where('approval_id', $approvalId)->where('user_id', $userId)->where('status', 'waiting');
        if (! $approve) {
            $mine->update(['status' => 'rejected', 'finished_at' => now(), 'updated_at' => now()]);

            return null;
        }
        // The run needs the stored yes, and only the first caller gets to run it.
        if (DB::table('assistant_approvals')->where('id', $approvalId)->where('user_id', $userId)->value('status') !== 'approved') {
            return null;
        }
        if ($mine->update(['status' => 'running', 'updated_at' => now()]) !== 1) {
            return null;
        }
        $row = DB::table('admin_command_runs')->where('approval_id', $approvalId)->where('user_id', $userId)->first();
        $action = $this->action((string) $row->action);
        [$ok, $text] = $action === null
            ? [false, __('That action is no longer in the catalogue. Nothing was run.')]
            : $this->execute($action, json_decode((string) $row->args, true) ?: []);
        DB::table('admin_command_runs')->where('id', $row->id)->update(['status' => $ok ? 'done' : 'failed', 'output' => $text, 'finished_at' => now(), 'updated_at' => now()]);
        if (Schema::hasColumn('assistant_approvals', 'result')) {
            DB::table('assistant_approvals')->where('id', $approvalId)->update(['result' => $text, 'updated_at' => now()]);
        }

        return $text;
    }

    /**
     * The owner's record, newest first. A request whose approval ran out of time or was rejected
     * elsewhere is closed here first, so the list shows its real state.
     *
     * @return list<array<string, mixed>>
     */
    public function runs(string $userId): array
    {
        if (! $this->ready()) {
            return [];
        }
        $open = DB::table('admin_command_runs')->where('user_id', $userId)->where('status', 'waiting')->limit(self::LIST_ROWS)->get(['id', 'approval_id', 'expires_at']);
        if ($open->isNotEmpty()) {
            $states = DB::table('assistant_approvals')->whereIn('id', $open->pluck('approval_id')->filter()->all())->pluck('status', 'id');
            foreach ($open as $o) {
                $state = $states[$o->approval_id] ?? null;
                $closed = $state === 'rejected' ? 'rejected' : (($state !== 'pending' && $state !== 'approved') || now()->greaterThan($o->expires_at) ? 'expired' : null);
                if ($closed !== null) {
                    DB::table('admin_command_runs')->where('id', $o->id)->where('status', 'waiting')->update(['status' => $closed, 'finished_at' => now(), 'updated_at' => now()]);
                }
            }
        }

        return DB::table('admin_command_runs')->where('user_id', $userId)->orderByDesc('created_at')->limit(self::LIST_ROWS)
            ->get(['id', 'action', 'changes', 'preview', 'via', 'status', 'approval_id', 'output', 'created_at', 'finished_at'])
            ->map(fn ($r) => ['id' => $r->id, 'action' => $r->action, 'name' => $this->action((string) $r->action)?->name() ?? $r->action, 'changes' => (bool) $r->changes,
                'preview' => $r->preview, 'via' => $r->via, 'status' => $r->status, 'approval_id' => $r->status === 'waiting' ? $r->approval_id : null,
                'output' => $r->output, 'at' => (string) $r->created_at, 'finished_at' => $r->finished_at ? (string) $r->finished_at : null])->all();
    }

    /**
     * Runs the action and returns [worked, text]. The text is cut to a fixed size and has no secrets in it.
     *
     * @return array{0: bool, 1: string}
     */
    private function execute(AdminAction $action, array $args): array
    {
        try {
            return [true, self::bound($action->run($args)) ?: 'Done.'];
        } catch (\Throwable $e) {
            return [false, self::bound(__('The action failed: :error', ['error' => $e->getMessage()]))];
        }
    }

    /** Cuts a result to the fixed size and hides anything that looks like a key or a password. */
    public static function bound(string $text): string
    {
        $text = (string) preg_replace('/((?:token|secret|passw(?:or)?d|api[_-]?key|authorization|bearer)\s*[=:]\s*)\S+/i', '$1[hidden]', $text);
        $lines = preg_split('/\R/', trim($text)) ?: [];
        if (count($lines) > self::OUTPUT_LINES) {
            $lines = array_merge(array_slice($lines, 0, self::OUTPUT_LINES), [__('(The rest is left out.)')]);
        }

        return mb_substr(implode("\n", $lines), 0, self::OUTPUT_CHARS);
    }
}
