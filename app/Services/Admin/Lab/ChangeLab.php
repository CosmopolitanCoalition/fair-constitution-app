<?php

namespace App\Services\Admin\Lab;

use App\Jobs\Admin\ChangeLabJob;
use App\Services\Admin\AdminCommands;
use App\Services\AuditService;
use App\Support\ReaderLanguage;
use App\Support\StoredText;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0553 - the owner's change lab.
 *
 * A change is made in a separate working copy of the app's code on the box, never in the live tree.
 * Staging reads the diff from that copy, refuses it when it touches a path the lab may never change,
 * and runs the checks there. The owner reads the proposal on the lab page and approves it or not.
 * Approval is for that exact diff: the page sends the hash it showed, and the deploy step checks
 * the hash again. Apply runs the fixed deploy step of box_admin, which backs up first and records
 * its rollback step. One button rolls back the last applied change. Every step is written to the
 * steps table and to the audit log.
 *
 * Who may use it: the node owner on their own signed-in session, the same check as the admin
 * command mode. The lab is off until the owner switches it on. No assistant tool reaches this
 * class: approval, rollback and the switch are page acts of the owner only.
 */
class ChangeLab
{
    /** The states in which a change is on its way into or out of the live tree. Only one at a time. */
    private const BUSY = ['approved', 'applying', 'rolling_back'];

    /** The most proposals the page shows. */
    private const LIST_ROWS = 30;

    /** The command a coding agent run of the lab carries in the run record. */
    public const AGENT_COMMAND = 'box_admin.py lab tree-agent';

    private ?bool $ready = null;

    public function __construct(private readonly BoxAdmin $box, private readonly AdminCommands $commands) {}

    /** True when this node has the tables of the lab and of the admin command mode. */
    public function ready(): bool
    {
        return $this->ready ??= Schema::hasTable('change_lab_settings') && Schema::hasTable('change_lab_proposals')
            && Schema::hasTable('change_lab_steps') && $this->commands->ready();
    }

    /** The node owner on their own signed-in session, never a shared display: the admin command mode check. */
    public function mayUse(Request $request): bool
    {
        return $this->commands->mayUse($request);
    }

    /** Is the lab switched on for this node. It is off until the owner switches it on. */
    public function enabled(): bool
    {
        return $this->ready() && (bool) DB::table('change_lab_settings')->where('id', 'node')->value('enabled');
    }

    public function setEnabled(string $userId, bool $on): void
    {
        DB::table('change_lab_settings')->updateOrInsert(['id' => 'node'], ['enabled' => $on, 'changed_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
        $this->step($userId, null, $on ? 'switch_on' : 'switch_off', true);
    }

    /** What the box has: a working copy, a coding agent program, php. Read from box_admin. */
    public function box(): array
    {
        return $this->box->status();
    }

    /**
     * Why the coding agent of the lab cannot take a request now, or null when it can.
     * The coding agent is offered only when the lab is on and box_admin reports an installed agent.
     */
    public function agentRefusal(string $userId): ?string
    {
        if (! $this->ready() || ! Schema::hasTable('coding_agent_runs')) {
            return 'not-installed';
        }
        if (! (bool) DB::table('users')->where('id', $userId)->whereNull('deleted_at')->value('is_operator')) {
            return 'not-owner';
        }
        if (! $this->enabled()) {
            return 'off';
        }
        if (! $this->box->status()['agent']) {
            return 'no-agent';
        }

        return null;
    }

    /** A fresh working copy at the live commit. Unstaged edits in the old copy are thrown away. */
    public function openCopy(string $userId): array
    {
        $r = $this->box->open();
        $this->step($userId, null, 'open', $r['ok'], $r['ok'] ? StoredText::of('base :commit', ['commit' => (string) $r['base']]) : (string) $r['error']);

        return $r;
    }

    /**
     * Files a proposal for the change that is now in the working copy. The diff is read and checked
     * by a queued job. Returns the proposal id.
     *
     * @param  list<string>  $tests
     */
    public function fileStage(string $userId, string $summary, array $tests, string $source = 'owner', ?string $runId = null, bool $now = false): string
    {
        $id = (string) Str::uuid();
        $tests = array_values(array_unique(array_filter($tests, fn ($t) => is_string($t) && preg_match(ChangeLabGuard::TEST_FILE, $t) === 1 && ! str_contains($t, '..'))));
        DB::table('change_lab_proposals')->insert([
            'id' => $id, 'user_id' => $userId, 'source' => $source === 'agent' ? 'agent' : 'owner', 'agent_run_id' => $runId,
            'status' => 'staging', 'summary' => mb_substr(trim($summary), 0, 300) ?: __('A change'), 'tests' => json_encode(array_slice($tests, 0, 20)),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        // A coding agent run is already on the queue, so it stages at once. A page request files a job.
        if ($now) {
            $this->stageNow($id);
        } else {
            ChangeLabJob::dispatch('stage', $id);
        }

        return $id;
    }

    /**
     * Reads the diff of the working copy into the proposal, refuses it when it touches a path the
     * lab may never change, and runs the checks. Nothing is applied here.
     */
    public function stageNow(string $id): void
    {
        $p = DB::table('change_lab_proposals')->where('id', $id)->where('status', 'staging')->first();
        if (! $p) {
            return;
        }
        $uid = (string) $p->user_id;
        if (! $this->enabled()) {
            $this->close($id, 'failed', __('The change lab is switched off.'), $uid, 'stage');

            return;
        }
        $d = $this->box->diff();
        if (! $d['ok']) {
            $this->close($id, 'failed', $d['error'] ?: __('The working copy could not be read.'), $uid, 'stage');

            return;
        }
        $diff = $d['diff'];
        if (trim($diff) === '') {
            $this->close($id, 'failed', __('The working copy holds no change.'), $uid, 'stage');

            return;
        }
        if (strlen($diff) > max(1, (int) config('change_lab.diff_kb', 512)) * 1024 || ! mb_check_encoding($diff, 'UTF-8')) {
            $this->close($id, 'failed', __('The change is too large or is not plain text. It was not staged.'), $uid, 'stage');

            return;
        }
        $hash = hash('sha256', $diff);
        $files = ChangeLabGuard::files($diff);
        $values = ['diff' => $diff, 'diff_hash' => $hash, 'files' => json_encode($files ?? []), 'updated_at' => now()];
        $bad = ChangeLabGuard::refused($diff);
        if ($bad !== []) {
            DB::table('change_lab_proposals')->where('id', $id)->update($values);
            $this->close($id, 'refused', __('This change touches files the lab may never change: :bad', ['bad' => ReaderLanguage::list(array_slice($bad, 0, 20))]), $uid, 'stage');

            return;
        }
        $tests = json_decode((string) $p->tests, true) ?: [];
        $c = $this->box->check(is_array($tests) ? $tests : []);
        if ($c['hash'] !== null && $c['hash'] !== $hash) {
            $this->close($id, 'failed', __('The working copy changed while it was checked. Stage it again.'), $uid, 'stage');

            return;
        }
        $checks = $c['checks'];
        if (! $c['ok'] && $checks === [] && $c['error'] !== null) {
            $checks = [['name' => 'checks', 'ok' => false, 'output' => (string) $c['error']]];
        }
        DB::table('change_lab_proposals')->where('id', $id)->where('status', 'staging')->update($values + [
            'status' => 'staged', 'checks' => json_encode($checks), 'base_commit' => $this->box->status()['base'],
        ]);
        $this->step($uid, $id, 'stage', true, StoredText::of('hash :hash, files: :count', ['hash' => $hash, 'count' => count($files ?? [])]));
        $this->step($uid, $id, 'check', $c['ok'], StoredText::of('checks: :count', ['count' => count($checks)]));
    }

    /**
     * The owner approves this exact diff. The hash is the one the page showed. The deploy step runs
     * on the queue. Returns an HTTP status and the words for the page.
     *
     * @return array{0: int, 1: string}
     */
    public function approve(string $userId, string $id, string $hash): array
    {
        $p = DB::table('change_lab_proposals')->where('id', $id)->first();
        if (! $p) {
            return [404, __('That change was not found.')];
        }
        if (! $this->enabled()) {
            return [422, __('The change lab is switched off. Nothing was applied.')];
        }
        if ($p->status !== 'staged') {
            return [409, __('This change is not waiting for approval.')];
        }
        if ($this->busy()) {
            return [409, __('Another change is being applied or rolled back. Wait until it is done.')];
        }
        if (! hash_equals((string) $p->diff_hash, $hash)) {
            $this->step($userId, $id, 'approve', false, __('The hash sent is not the hash of the staged diff.'));

            return [409, __('This is not the change you read. Open it again and read it before you approve.')];
        }
        if (! hash_equals(hash('sha256', (string) $p->diff), (string) $p->diff_hash)) {
            $this->close($id, 'refused', __('The stored change does not match its hash. It was refused.'), $userId, 'approve');

            return [409, __('The stored change does not match its hash. It was refused.')];
        }
        if (($bad = ChangeLabGuard::refused((string) $p->diff)) !== []) {
            $this->close($id, 'refused', __('This change touches files the lab may never change: :bad', ['bad' => ReaderLanguage::list(array_slice($bad, 0, 20))]), $userId, 'approve');

            return [422, __('This change touches files the lab may never change. It was refused.')];
        }
        $taken = DB::table('change_lab_proposals')->where('id', $id)->where('status', 'staged')->where('diff_hash', $hash)
            ->update(['status' => 'approved', 'approved_by' => $userId, 'approved_at' => now(), 'updated_at' => now()]);
        if ($taken !== 1) {
            return [409, __('This change is not waiting for approval.')];
        }
        $this->step($userId, $id, 'approve', true, StoredText::of('hash :hash', ['hash' => $hash]));
        ChangeLabJob::dispatch('apply', $id);

        return [200, __('Approved. The change is being applied now.')];
    }

    /** The owner refuses a staged change. Nothing is applied. */
    public function reject(string $userId, string $id): bool
    {
        $done = DB::table('change_lab_proposals')->where('id', $id)->whereIn('status', ['staged', 'refused', 'failed'])
            ->update(['status' => 'rejected', 'updated_at' => now()]) === 1;
        if ($done) {
            $this->step($userId, $id, 'reject', true);
        }

        return $done;
    }

    /**
     * The deploy step of an approved change. Every gate is checked again at this moment: the stored
     * diff still has its hash and touches no path the lab may never change. box_admin then checks
     * the hash of the diff it is given and of the working copy, backs up, applies and reloads.
     */
    public function applyNow(string $id): void
    {
        if (DB::table('change_lab_proposals')->where('id', $id)->where('status', 'approved')->update(['status' => 'applying', 'updated_at' => now()]) !== 1) {
            return;
        }
        $p = DB::table('change_lab_proposals')->where('id', $id)->first();
        $uid = (string) $p->approved_by;
        $diff = (string) $p->diff;
        if (! hash_equals(hash('sha256', $diff), (string) $p->diff_hash)) {
            $this->close($id, 'refused', __('The stored change does not match its hash. Nothing was applied.'), $uid, 'apply');

            return;
        }
        if (($bad = ChangeLabGuard::refused($diff)) !== []) {
            $this->close($id, 'refused', __('This change touches files the lab may never change: :bad. Nothing was applied.', ['bad' => ReaderLanguage::list(array_slice($bad, 0, 20))]), $uid, 'apply');

            return;
        }
        $r = $this->box->apply($id, $diff, (string) $p->diff_hash);
        if (! $r['ok']) {
            $this->close($id, 'apply_failed', ($r['error'] ?: __('The deploy step failed.')).($r['output'] !== '' ? "\n".$r['output'] : ''), $uid, 'apply');

            return;
        }
        // The rollback step is the one box_admin recorded for this change. It names this change.
        $rollback = $r['rollback'] !== [] ? implode(' ', $r['rollback']) : 'box_admin.py lab tree-rollback '.$id;
        DB::table('change_lab_proposals')->where('id', $id)->update([
            'status' => 'applied', 'applied_at' => now(), 'base_commit' => $r['base'] ?? $p->base_commit,
            'db_marker' => $r['db_marker'] !== null ? json_encode($r['db_marker']) : null,
            'rollback_command' => mb_substr($rollback, 0, 300), 'result' => mb_substr($r['output'] ?: 'Applied.', 0, 4000), 'updated_at' => now(),
        ]);
        $this->step($uid, $id, 'apply', true, StoredText::of($r['db_marker'] !== null ? 'base :commit, database backed up first' : 'base :commit', ['commit' => (string) ($r['base'] ?? '')]));
    }

    /**
     * Files the rollback of the last applied change. Returns its id, or null when no change is applied
     * or another change is on its way.
     */
    public function fileRollback(string $userId): ?string
    {
        if ($this->busy()) {
            return null;
        }
        $last = DB::table('change_lab_proposals')->where('status', 'applied')->orderByDesc('applied_at')->first(['id']);
        if (! $last || DB::table('change_lab_proposals')->where('id', $last->id)->where('status', 'applied')->update(['status' => 'rolling_back', 'updated_at' => now()]) !== 1) {
            return null;
        }
        $this->step($userId, (string) $last->id, 'rollback_asked', true);
        ChangeLabJob::dispatch('rollback', (string) $last->id, $userId);

        return (string) $last->id;
    }

    /** Runs the rollback step recorded for this change. A failed rollback leaves the change applied. */
    public function rollbackNow(string $id, string $userId): void
    {
        $p = DB::table('change_lab_proposals')->where('id', $id)->where('status', 'rolling_back')->first();
        if (! $p) {
            return;
        }
        // Only the recorded step runs, and it must name this change.
        $recorded = (string) $p->rollback_command;
        if (preg_match('/^box_admin\.py lab tree-rollback ([0-9a-f-]{36})$/', $recorded, $m) !== 1 || $m[1] !== $id) {
            DB::table('change_lab_proposals')->where('id', $id)->update(['status' => 'applied', 'result' => __('The recorded rollback step is not readable. Nothing was rolled back.'), 'updated_at' => now()]);
            $this->step($userId, $id, 'rollback', false, StoredText::of('unreadable rollback step'));

            return;
        }
        $r = $this->box->rollback($m[1]);
        if (! $r['ok']) {
            DB::table('change_lab_proposals')->where('id', $id)->update(['status' => 'applied',
                'result' => mb_substr(__('The rollback failed. The change is still applied.').' '.($r['error'] ?? ''), 0, 4000), 'updated_at' => now()]);
            $this->step($userId, $id, 'rollback', false, (string) ($r['error'] ?? ''));

            return;
        }
        DB::table('change_lab_proposals')->where('id', $id)->update(['status' => 'rolled_back', 'rolled_back_at' => now(),
            'result' => mb_substr(__('Rolled back.').' '.$r['output'], 0, 4000), 'updated_at' => now()]);
        $this->step($userId, $id, 'rollback', true, StoredText::of('back to :commit', ['commit' => (string) ($r['base'] ?? '')]));
    }

    /**
     * Files one request for the coding agent of the lab and puts it on the queue. Returns the run id,
     * or the reason it was refused.
     *
     * @return array{run: ?string, refused: ?string}
     */
    public function fileAgent(string $userId, string $request): array
    {
        if (($why = $this->agentRefusal($userId)) !== null) {
            $this->step($userId, null, 'agent', false, $why);

            return ['run' => null, 'refused' => $why];
        }
        $id = (string) Str::uuid();
        DB::table('coding_agent_runs')->insert([
            'id' => $id, 'user_id' => $userId, 'status' => 'queued', 'request' => mb_substr($request, 0, 4000),
            'turn' => json_encode(['lab' => true]), 'command' => self::AGENT_COMMAND, 'working_folder' => 'the lab working copy',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->step($userId, null, 'agent_asked', true, StoredText::of('run :id', ['id' => $id]));
        ChangeLabJob::dispatch('agent', $id);

        return ['run' => $id, 'refused' => null];
    }

    /**
     * The proposals for the page, newest first. Text from the agent and from the checks is data:
     * the page shows it as text.
     *
     * @return list<array<string, mixed>>
     */
    public function proposals(): array
    {
        if (! $this->ready()) {
            return [];
        }

        return DB::table('change_lab_proposals')->orderByDesc('created_at')->limit(self::LIST_ROWS)->get()->map(fn ($p) => [
            'id' => (string) $p->id, 'source' => (string) $p->source, 'status' => (string) $p->status, 'summary' => (string) $p->summary,
            'diff' => (string) ($p->diff ?? ''), 'hash' => $p->diff_hash, 'files' => json_decode((string) ($p->files ?? '[]'), true) ?: [],
            'tests' => json_decode((string) ($p->tests ?? '[]'), true) ?: [], 'checks' => json_decode((string) ($p->checks ?? '[]'), true) ?: [],
            'refusal' => $p->refusal, 'base_commit' => $p->base_commit, 'db_marker' => json_decode((string) ($p->db_marker ?? 'null'), true),
            'rollback_command' => $p->rollback_command, 'result' => $p->result, 'migration' => ChangeLabGuard::holdsMigration(json_decode((string) ($p->files ?? '[]'), true) ?: []),
            'created_at' => (string) $p->created_at, 'applied_at' => $p->applied_at ? (string) $p->applied_at : null,
            'rolled_back_at' => $p->rolled_back_at ? (string) $p->rolled_back_at : null,
        ])->all();
    }

    /**
     * The newest coding agent runs of the lab, for the page.
     *
     * @return list<array<string, mixed>>
     */
    public function agentRuns(): array
    {
        if (! Schema::hasTable('coding_agent_runs')) {
            return [];
        }

        return DB::table('coding_agent_runs')->where('command', self::AGENT_COMMAND)->orderByDesc('created_at')->limit(10)
            ->get(['id', 'status', 'reason', 'request', 'output', 'output_cut', 'created_at', 'finished_at'])
            ->map(fn ($r) => ['id' => (string) $r->id, 'status' => (string) $r->status, 'reason' => $r->reason, 'request' => (string) $r->request,
                'output' => $r->output, 'output_cut' => (bool) $r->output_cut, 'created_at' => (string) $r->created_at, 'finished_at' => $r->finished_at ? (string) $r->finished_at : null])->all();
    }

    /**
     * The newest steps, for the page.
     *
     * @return list<array<string, mixed>>
     */
    public function steps(): array
    {
        if (! $this->ready()) {
            return [];
        }

        return DB::table('change_lab_steps')->orderByDesc('created_at')->limit(40)->get(['proposal_id', 'step', 'ok', 'detail', 'created_at'])
            ->map(fn ($s) => ['proposal' => $s->proposal_id, 'step' => (string) $s->step, 'ok' => (bool) $s->ok, 'detail' => $s->detail === null ? null : StoredText::read($s->detail), 'at' => (string) $s->created_at])->all();
    }

    /** True while a change is on its way into or out of the live tree. */
    public function busy(): bool
    {
        // W-1111: a change request that joins or rolls back changes the live tree too.
        return DB::table('change_lab_proposals')->whereIn('status', self::BUSY)->exists()
            || (Schema::hasTable('code_changes') && DB::table('code_changes')->whereIn('status', ['joining', 'rolling_back'])->exists());
    }

    /** Closes a proposal in a final state with the words for the page, and records the step. */
    private function close(string $id, string $status, string $why, string $userId, string $step): void
    {
        DB::table('change_lab_proposals')->where('id', $id)->update([
            'status' => $status, ($status === 'refused' ? 'refusal' : 'result') => mb_substr($why, 0, 4000), 'updated_at' => now(),
        ]);
        $this->step($userId, $id, $step, false, $why);
    }

    /**
     * One step: a row in the steps table and a line in the node's audit log. A missing audit sink
     * does not undo the step; the steps table keeps it.
     */
    public function step(?string $userId, ?string $proposalId, string $step, bool $ok, string $detail = ''): void
    {
        DB::table('change_lab_steps')->insert(['id' => (string) Str::uuid(), 'proposal_id' => $proposalId, 'user_id' => $userId, 'step' => mb_substr($step, 0, 24),
            'ok' => $ok, 'detail' => $detail === '' ? null : StoredText::fit($detail, 1000), 'created_at' => now()]);
        try {
            app(AuditService::class)->append('admin', 'lab.'.$step, ['proposal' => $proposalId, 'ok' => $ok, 'detail' => mb_substr(StoredText::read($detail, 'en'), 0, 300)], 'change_lab_proposals', $userId);
        } catch (\Throwable) {
        }
    }
}
