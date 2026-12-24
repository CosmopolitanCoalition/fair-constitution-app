<?php

namespace App\Services\Admin\Code;

use App\Jobs\Admin\CodeWorkJob;
use App\Services\Admin\Lab\ChangeLab;
use App\Services\Admin\Lab\ChangeLabGuard;
use App\Services\AuditService;
use App\Services\Notifier\Notifier;
use App\Support\StoredText;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1111 - code changes by several developers and agents on one node.
 *
 * A person asks for a change, by voice or on the page. The request becomes a change request with a
 * short name. It gets its own working copy of the code on the box and its own branch, named after
 * the agent that works on it. The coding agent the owner installed and signed in on the box works
 * there, in a contained place when the box has one. The page shows what the agent prints while it
 * works. Then the change is staged: the diff is read, refused when it touches a path the lab may
 * never change, held back when it touches a part another open change request holds, and checked.
 * Another agent or a person can review it. The owner reads it and approves that exact diff. An
 * approved change waits in the join queue and the queue joins one change at a time, in the order of
 * the approvals, with the deploy step of the change lab (backup first, recorded rollback). The owner
 * can offer a joined change to the linked boxes (CodeOffers), and roll back the change that joined
 * last.
 *
 * WHO DECIDES. Only an owner or operator of this node, on their own signed-in session, approves a
 * join, rolls back, or takes the offer of a linked box. No method here that approves is reached by
 * an assistant tool, a spoken command or an agent. An agent has no line in its answer that approves
 * (AgentWords), and an agent never reviews its own change.
 *
 * It builds on the change lab: the same switch (the lab is off until the owner switches it on), the
 * same list of paths that may never change (ChangeLabGuard), the same deploy and rollback steps of
 * box_admin, and one live tree: a join waits while the lab applies or rolls back, and the lab waits
 * while a change request joins.
 *
 * Tasks are named by their id only. This class reads and writes no task.
 */
class CodeWork
{
    /** The states in which a change request still holds its parts of the code and its working copy. */
    public const OPEN = ['waiting', 'working', 'checking', 'ready', 'conflict', 'queued', 'joining'];

    /** The states an agent run can start from: a new request, or more work on a change that is not on its way in. */
    private const MORE_FROM = ['ready', 'conflict', 'failed', 'refused', 'join_failed'];

    /** The states the owner can end at any time. A change that joins or rolls back runs to its end first. */
    private const CLOSE_FROM = ['waiting', 'working', 'checking', 'ready', 'conflict', 'queued', 'refused', 'failed', 'offered', 'join_failed'];

    /** The name of the agent of a change that a linked box offered. No agent of this node can have it. */
    public const LINKED_AGENT = 'linked-box';

    /** The agent a node has before the owner makes another one. */
    public const FIRST_AGENT = 'builder';

    private const LIST_ROWS = 40;

    private ?bool $ready = null;

    public function __construct(private readonly CodeBox $box, private readonly ChangeLab $lab) {}

    public function ready(): bool
    {
        return $this->ready ??= $this->lab->ready() && Schema::hasTable('code_changes') && Schema::hasTable('code_agents')
            && Schema::hasTable('code_change_claims') && Schema::hasTable('code_change_notes') && Schema::hasTable('code_work_settings');
    }

    /** The node owner or an operator on their own signed-in session, never a shared display: the check of the change lab. */
    public function mayUse(Request $request): bool
    {
        return $this->lab->mayUse($request);
    }

    /** Code changes use the switch of the change lab. */
    public function enabled(): bool
    {
        return $this->ready() && $this->lab->enabled();
    }

    /** True when this person is an owner or operator of this node. Read from the database at the moment of the act. */
    public function isOperator(string $userId): bool
    {
        return Str::isUuid($userId) && (bool) DB::table('users')->where('id', $userId)->whereNull('deleted_at')->value('is_operator');
    }

    // ── Settings and agents ──────────────────────────────────────────────────────────────────

    /** @return array{review_needed: bool, take_offers: bool} */
    public function settings(): array
    {
        $row = $this->ready() ? DB::table('code_work_settings')->where('id', 'node')->first() : null;

        return ['review_needed' => (bool) ($row->review_needed ?? false), 'take_offers' => (bool) ($row->take_offers ?? false)];
    }

    public function setSettings(string $userId, bool $reviewNeeded, bool $takeOffers): void
    {
        DB::table('code_work_settings')->updateOrInsert(['id' => 'node'], ['review_needed' => $reviewNeeded, 'take_offers' => $takeOffers,
            'changed_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
        $this->note(null, 'step', 'person', $userId, StoredText::of('settings: review needed :review, take offers :offers', ['review' => (int) $reviewNeeded, 'offers' => (int) $takeOffers]), step: 'settings');
    }

    /**
     * The agents of this node. The first one is made when the list is read and is empty.
     *
     * @return list<array{id: string, name: string, label: string, builds: bool, reviews: bool, enabled: bool}>
     */
    public function agents(?string $makeFor = null): array
    {
        if (! $this->ready()) {
            return [];
        }
        if ($makeFor !== null && DB::table('code_agents')->where('name', self::FIRST_AGENT)->doesntExist()) {
            DB::table('code_agents')->insertOrIgnore(['id' => (string) Str::uuid(), 'name' => self::FIRST_AGENT, 'label' => __('Builder'), 'user_id' => $makeFor,
                'builds' => true, 'reviews' => true, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        }

        // The first agent of the node stands first. It takes a request that names no agent.
        return DB::table('code_agents')->limit(50)->get()->sortBy(fn ($a) => [$a->name === self::FIRST_AGENT ? 0 : 1, (string) $a->created_at, (string) $a->name])->values()
            ->map(fn ($a) => ['id' => (string) $a->id, 'name' => (string) $a->name,
                'label' => (string) $a->label, 'builds' => (bool) $a->builds, 'reviews' => (bool) $a->reviews, 'enabled' => (bool) $a->enabled])->all();
    }

    /** A new agent of this node. Its name is part of its branch names. Returns null, or one plain sentence. */
    public function addAgent(string $userId, string $label, bool $builds, bool $reviews): ?string
    {
        $this->agents($userId); // the first agent of the node is there before a second one
        $label = trim(mb_substr($label, 0, 80));
        $name = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(Str::ascii($label))), '-');
        $name = substr($name, 0, 40);
        if ($label === '' || $name === '' || $name === self::LINKED_AGENT) {
            return __('Give the agent a name with letters or digits.');
        }
        if (DB::table('code_agents')->where('name', $name)->exists()) {
            return __('An agent with that name is already there.');
        }
        if (DB::table('code_agents')->count() >= 20) {
            return __('This box keeps at most 20 agents.');
        }
        DB::table('code_agents')->insert(['id' => (string) Str::uuid(), 'name' => $name, 'label' => $label, 'user_id' => $userId,
            'builds' => $builds, 'reviews' => $reviews, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->note(null, 'step', 'person', $userId, StoredText::of('agent added: :name', ['name' => $name]), step: 'agent_add');

        return null;
    }

    public function setAgent(string $userId, string $agentId, bool $enabled): bool
    {
        $done = Str::isUuid($agentId) && DB::table('code_agents')->where('id', $agentId)->update(['enabled' => $enabled, 'updated_at' => now()]) === 1;
        if ($done) {
            $this->note(null, 'step', 'person', $userId, StoredText::of($enabled ? 'agent switched on' : 'agent switched off'), step: 'agent_set');
        }

        return $done;
    }

    // ── A request ────────────────────────────────────────────────────────────────────────────

    /** Why a change request cannot be taken now, as a short code, or null when it can. */
    public function refusal(string $userId): ?string
    {
        if (! $this->ready()) {
            return 'not-installed';
        }
        if (! $this->isOperator($userId)) {
            return 'not-owner';
        }
        if (! $this->lab->enabled()) {
            return 'off';
        }
        $box = $this->box->status();
        if (! $box['agent']) {
            return 'no-agent';
        }
        if (! $box['runs']) {
            return 'not-contained';
        }

        return null;
    }

    /** The words for a refusal code, in the language of the reader. */
    public static function refusalWords(string $why): string
    {
        return StoredText::read(self::refusalStored($why));
    }

    /** The same words in the stored form, for a row that a person reads later. */
    private static function refusalStored(string $why): string
    {
        return match ($why) {
            'not-owner' => StoredText::of('Only an owner of this box can ask for a change of its code.'),
            'off' => StoredText::of('The change lab is switched off on this box. The owner switches it on on the change lab page.'),
            'no-agent' => StoredText::of('No coding agent program is installed on the box. The code changes page says how to set one.'),
            'not-contained' => StoredText::of('This box cannot close the agent in, so it runs none. Install the bubblewrap program on the box first.'),
            'no-such-agent' => StoredText::of('That agent is not on this box, or it is switched off.'),
            'too-many' => StoredText::of('Too many change requests are open. Close one first.'),
            default => StoredText::of('This box cannot keep code changes yet. Run the database update first.'),
        };
    }

    /**
     * Files one change request and puts its agent run on the queue.
     *
     * @param  list<string>  $parts  the parts of the code the request holds from the start
     * @return array{id: ?string, ref: ?string, refused: ?string}
     */
    public function ask(string $userId, string $request, ?string $taskId = null, ?string $agentName = null, array $parts = []): array
    {
        $why = $this->refusal($userId);
        $agent = null;
        if ($why === null) {
            $agents = array_values(array_filter($this->agents($userId), fn ($a) => $a['enabled'] && $a['builds']));
            $agent = $agentName === null || $agentName === '' ? ($agents[0] ?? null) : (collect($agents)->firstWhere('name', $agentName));
            $why = $agent === null ? 'no-such-agent' : null;
        }
        if ($why === null && DB::table('code_changes')->whereIn('status', self::OPEN)->count() >= max(1, (int) config('change_lab.open_changes', 12))) {
            $why = 'too-many';
        }
        if ($why !== null) {
            $this->note(null, 'step', 'person', $userId, $why, ok: false, step: 'ask');

            return ['id' => null, 'ref' => null, 'refused' => $why];
        }
        $id = (string) Str::uuid();
        $ref = $this->newRef();
        $taskId = is_string($taskId) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$/', trim($taskId)) === 1 ? trim($taskId) : null;
        DB::table('code_changes')->insert(['id' => $id, 'ref' => $ref, 'task_id' => $taskId, 'user_id' => $userId, 'agent_name' => $agent['name'],
            'branch' => 'change/'.$agent['name'].'/'.substr($id, 0, 8), 'origin' => 'here', 'status' => 'waiting', 'request' => mb_substr(trim($request), 0, 4000),
            'created_at' => now(), 'updated_at' => now()]);
        $this->claim($id, $parts, 'asked');
        $this->note($id, 'step', 'person', $userId, StoredText::of('asked: agent :agent', ['agent' => $agent['name']]), step: 'ask');
        CodeWorkJob::dispatch('agent', $id);

        return ['id' => $id, 'ref' => $ref, 'refused' => null];
    }

    /** The owner asks the agent for more work on a change that is not on its way in. The working copy is kept. */
    public function more(string $userId, string $id, string $request): ?string
    {
        if (($why = $this->refusal($userId)) !== null) {
            return self::refusalWords($why);
        }
        $c = $this->find($id);
        if (! $c || $c->origin !== 'here' || ! in_array($c->status, self::MORE_FROM, true)) {
            return __('This change cannot take more work now.');
        }
        $taken = DB::table('code_changes')->where('id', $id)->where('status', $c->status)->update(['status' => 'waiting',
            'request' => mb_substr((string) $c->request."\n\n".trim($request), -4000), 'problem' => null, 'updated_at' => now()]);
        if ($taken !== 1) {
            return __('This change cannot take more work now.');
        }
        $this->note($id, 'message', 'person', $userId, mb_substr(trim($request), 0, 2000), to: $id);
        CodeWorkJob::dispatch('more', $id);

        return null;
    }

    /**
     * One agent run of a change request. A queued job calls this. With $fresh the working copy is
     * opened new at the live commit; without it the agent goes on in the working copy it has.
     */
    public function runAgent(string $id, bool $fresh = true): void
    {
        if (DB::table('code_changes')->where('id', $id)->where('status', 'waiting')->update(['status' => 'working', 'started_at' => now(), 'updated_at' => now()]) !== 1) {
            return;
        }
        $c = $this->find($id);
        $uid = (string) $c->user_id;
        // A change that never had a working copy gets one now.
        $fresh = $fresh || $c->base_commit === null;
        if (($why = $this->refusal($uid)) !== null) {
            $this->close($id, 'failed', self::refusalStored($why), 'agent');

            return;
        }
        if ($fresh || $c->queue_no !== null) {
            // A change that did not join starts again from the code that runs now, with its own lines put in when they still fit.
            $open = ! $fresh && (string) $c->diff !== '' ? $this->box->open($id, (string) $c->branch, (string) $c->diff) : ['ok' => false];
            if (! $open['ok']) {
                $open = $this->box->open($id, (string) $c->branch);
                $fresh = true;
            }
            if (! $open['ok']) {
                $this->close($id, 'failed', StoredText::of('The working copy could not be opened.').' '.$open['error'], 'agent');

                return;
            }
            DB::table('code_changes')->where('id', $id)->update(['base_commit' => $open['base'], 'queue_no' => null]);
        }
        $seconds = max(10, min(1800, (int) config('change_lab.agent_seconds', 600)));
        $kb = max(4, min(512, (int) config('change_lab.agent_kb', 256)));
        $r = $this->box->agent($id, AgentWords::build((string) $c->ref, (string) $c->agent_name, (string) $c->request, $this->heldByOthers($id), $this->notesFor($id), ! $fresh), $seconds, $kb * 1024);
        if ($this->find($id)?->status !== 'working') {
            return; // the owner stopped it while it ran
        }
        if (! $r['ok']) {
            $this->close($id, 'failed', StoredText::of('The coding agent did not run.').' '.$r['error'], 'agent');

            return;
        }
        $read = AgentWords::read($r['output']);
        $this->claim($id, $read['claims'], 'agent');
        foreach ($read['messages'] as $m) {
            $to = $m['to'] === 'all' ? null : DB::table('code_changes')->where('ref', $m['to'])->value('id');
            if ($m['to'] === 'all' || $to !== null) {
                $this->note($id, 'message', 'agent', (string) $c->agent_name, $m['text'], to: $to === null ? null : (string) $to);
            }
        }
        $words = $read['words'];
        DB::table('code_changes')->where('id', $id)->update(['words' => $words, 'summary' => mb_substr((string) strtok($words, "\n"), 0, 300) ?: null,
            'tests' => json_encode($read['tests']), 'contained' => $r['contained'], 'updated_at' => now()]);
        if ($r['timed_out'] || ($r['exit'] ?? 0) !== 0) {
            $this->close($id, 'failed', $r['timed_out'] ? StoredText::of('The coding agent was stopped at the time limit of :seconds seconds. Nothing was staged.', ['seconds' => $seconds])
                : StoredText::of('The coding agent stopped with an error. Nothing was staged.'), 'agent');

            return;
        }
        $this->note($id, 'step', 'agent', (string) $c->agent_name, StoredText::of($r['contained'] ? 'the agent ended, in a contained place' : 'the agent ended'), step: 'agent');
        DB::table('code_changes')->where('id', $id)->where('status', 'working')->update(['status' => 'checking', 'updated_at' => now()]);
        $this->stage($id);
    }

    /**
     * Reads the diff of the working copy into the change request, refuses it when it touches a path
     * the lab may never change, holds it back when it touches a part another open change request
     * holds, and runs the checks. Nothing is applied here.
     */
    public function stage(string $id): void
    {
        $c = DB::table('code_changes')->where('id', $id)->where('status', 'checking')->first();
        if (! $c) {
            return;
        }
        $d = $this->box->diff($id);
        if (! $d['ok']) {
            $this->close($id, 'failed', $d['error'] ?: StoredText::of('The working copy could not be read.'), 'stage');

            return;
        }
        $diff = $d['diff'];
        if (trim($diff) === '') {
            $this->close($id, 'failed', StoredText::of('The working copy holds no change.'), 'stage');

            return;
        }
        if (strlen($diff) > max(1, (int) config('change_lab.diff_kb', 512)) * 1024 || ! mb_check_encoding($diff, 'UTF-8')) {
            $this->close($id, 'failed', StoredText::of('The change is too large or is not plain text. It was not staged.'), 'stage');

            return;
        }
        $hash = hash('sha256', $diff);
        $files = ChangeLabGuard::files($diff) ?? [];
        DB::table('code_changes')->where('id', $id)->update(['diff' => $diff, 'diff_hash' => $hash, 'files' => json_encode($files), 'updated_at' => now()]);
        if (($bad = ChangeLabGuard::refused($diff)) !== []) {
            $this->close($id, 'refused', StoredText::of('This change touches files the lab may never change: :bad', ['bad' => implode(', ', array_slice($bad, 0, 20))]), 'stage');

            return;
        }
        // The files are held in the same step that finds them free. The checks can take long, and another change
        // request that touches one of these files meanwhile is held back.
        if (($taken = $this->hold($id, $files)) !== []) {
            // The change stays open. The owner asks the agent for more work, or cancels one of the two.
            $list = implode(', ', array_map(fn ($t) => $t['file'].' ('.$t['ref'].')', array_slice($taken, 0, 12)));
            DB::table('code_changes')->where('id', $id)->update(['status' => 'conflict', 'finished_at' => now(), 'updated_at' => now(),
                'problem' => StoredText::of('Another change request holds these parts of the code: :list. This change waits. Ask its agent for more work, or cancel one of the two.', ['list' => $list])]);
            $this->note($id, 'step', 'node', 'node', StoredText::of('held back: :list', ['list' => $list]), ok: false, step: 'stage');

            return;
        }
        $tests = json_decode((string) $c->tests, true) ?: [];
        $chk = $this->box->check($id, is_array($tests) ? $tests : []);
        if ($chk['hash'] !== null && $chk['hash'] !== $hash) {
            $this->close($id, 'failed', StoredText::of('The working copy changed while it was checked. Ask the agent again.'), 'stage');

            return;
        }
        $checks = $chk['checks'];
        if (! $chk['ok'] && $checks === [] && $chk['error'] !== null) {
            $checks = [['name' => 'checks', 'ok' => false, 'output' => (string) $chk['error']]];
        }
        if (DB::table('code_changes')->where('id', $id)->where('status', 'checking')->update(['status' => 'ready', 'checks' => json_encode($checks),
            'problem' => null, 'finished_at' => now(), 'updated_at' => now()]) !== 1) {
            return; // the owner stopped it while it was checked
        }
        $this->note($id, 'step', 'node', 'node', StoredText::of('staged: hash :hash, files: :count, checks passed: :ok', ['hash' => $hash, 'count' => count($files), 'ok' => (int) $chk['ok']]), ok: $chk['ok'], step: 'stage');
        $this->tellOwner($id);
    }

    // ── Reviews ──────────────────────────────────────────────────────────────────────────────

    /** The owner asks another agent to review a staged change. Returns null, or one plain sentence. */
    public function askReview(string $userId, string $id, string $agentName): ?string
    {
        if (($why = $this->refusal($userId)) !== null) {
            return self::refusalWords($why);
        }
        $c = $this->find($id);
        if (! $c || $c->status !== 'ready') {
            return __('Only a change that waits for approval can be reviewed.');
        }
        if ($agentName === (string) $c->agent_name) {
            return __('An agent does not review its own change. Choose another agent.');
        }
        $agent = collect($this->agents())->first(fn ($a) => $a['name'] === $agentName && $a['enabled'] && $a['reviews']);
        if ($agent === null) {
            return self::refusalWords('no-such-agent');
        }
        $this->note($id, 'step', 'person', $userId, StoredText::of('review asked: agent :agent', ['agent' => $agentName]), step: 'review_ask');
        CodeWorkJob::dispatch('review', $id, $agentName);

        return null;
    }

    /** One review run. A queued job calls this. The review is a note; it changes no state of the change. */
    public function runReview(string $id, string $agentName): void
    {
        $c = $this->find($id);
        // Checked again at the moment of the run: an agent never reviews its own change.
        if (! $c || $c->status !== 'ready' || $agentName === (string) $c->agent_name || $this->refusal((string) $c->user_id) !== null) {
            return;
        }
        $seconds = max(10, min(1800, (int) config('change_lab.agent_seconds', 600)));
        $kb = max(4, min(512, (int) config('change_lab.agent_kb', 256)));
        $files = json_decode((string) $c->files, true) ?: [];
        $r = $this->box->agent($id, AgentWords::review((string) $c->ref, $agentName, (string) $c->agent_name, (string) $c->request, (string) $c->words, $files), $seconds, $kb * 1024, true);
        $read = AgentWords::read($r['ok'] ? $r['output'] : '');
        if (! $r['ok'] || $r['timed_out'] || $read['verdict'] === null) {
            $this->note($id, 'step', 'agent', $agentName, StoredText::of('the review gave no result'), ok: false, step: 'review');

            return;
        }
        // The review is for the change as it was read. A change that was staged again needs a new review.
        $still = $this->box->diff($id);
        if (! $still['ok'] || $still['hash'] !== (string) $c->diff_hash) {
            $this->note($id, 'step', 'agent', $agentName, StoredText::of('the change was not the same after the review, so the review does not count'), ok: false, step: 'review');

            return;
        }
        $this->note($id, 'review', 'agent', $agentName, mb_substr($read['words'], 0, 8000), verdict: $read['verdict'], hash: (string) $c->diff_hash);
    }

    /** A person who is an owner or operator records a review of the change as it is now. */
    public function personReview(string $userId, string $id, string $verdict, string $words): ?string
    {
        $c = $this->find($id);
        if (! $c || $c->status !== 'ready' || ! $this->isOperator($userId) || ! in_array($verdict, ['pass', 'change'], true)) {
            return __('Only a change that waits for approval can be reviewed.');
        }
        $this->note($id, 'review', 'person', $userId, mb_substr(trim($words), 0, 4000), verdict: $verdict, hash: (string) $c->diff_hash);

        return null;
    }

    /** True when this exact change has a passed review by someone other than the agent that made it. */
    public function reviewed(object $c): bool
    {
        return DB::table('code_change_notes')->where('change_id', $c->id)->where('kind', 'review')->where('verdict', 'pass')->where('diff_hash', $c->diff_hash)
            ->where(fn ($q) => $q->where('from_kind', 'person')->orWhere(fn ($a) => $a->where('from_kind', 'agent')->where('from_name', '!=', $c->agent_name)))->exists();
    }

    // ── The decision of the owner, and the join queue ────────────────────────────────────────

    /**
     * An owner or operator approves this exact diff. The hash is the one the page showed. The change
     * takes the next place in the join queue. Returns an HTTP status and the words for the page.
     *
     * @return array{0: int, 1: string}
     */
    public function approve(string $userId, string $id, string $hash): array
    {
        $c = $this->find($id);
        if (! $c) {
            return [404, __('That change was not found.')];
        }
        if (! $this->isOperator($userId)) {
            return [403, __('Only an owner of this box approves a change of its code.')];
        }
        if (! $this->enabled()) {
            return [422, __('The change lab is switched off. Nothing was applied.')];
        }
        if ($c->status !== 'ready') {
            return [409, __('This change is not waiting for approval.')];
        }
        if (! hash_equals((string) $c->diff_hash, $hash)) {
            $this->note($id, 'step', 'person', $userId, StoredText::of('The hash sent is not the hash of the staged diff.'), ok: false, step: 'approve');

            return [409, __('This is not the change you read. Open it again and read it before you approve.')];
        }
        if (! hash_equals(hash('sha256', (string) $c->diff), (string) $c->diff_hash) || ChangeLabGuard::refused((string) $c->diff) !== []) {
            $this->close($id, 'refused', __('The stored change does not match its hash, or touches files the lab may never change. It was refused.'), 'approve');

            return [409, __('The stored change does not match its hash, or touches files the lab may never change. It was refused.')];
        }
        if ($this->settings()['review_needed'] && ! $this->reviewed($c)) {
            return [409, __('This box asks for a review before an approval. Ask another agent for a review, or record your own.')];
        }
        $taken = DB::transaction(function () use ($id, $hash, $userId) {
            $next = (int) DB::table('code_changes')->max('queue_no') + 1;

            return DB::table('code_changes')->where('id', $id)->where('status', 'ready')->where('diff_hash', $hash)
                ->update(['status' => 'queued', 'queue_no' => $next, 'approved_by' => $userId, 'approved_at' => now(), 'updated_at' => now()]);
        });
        if ($taken !== 1) {
            return [409, __('This change is not waiting for approval.')];
        }
        $this->note($id, 'step', 'person', $userId, StoredText::of('approved: hash :hash', ['hash' => $hash]), step: 'approve');
        CodeWorkJob::dispatch('join', $id);

        return [200, __('Approved. The change joins the code of this box when its turn comes.')];
    }

    /** The owner refuses a change, cancels a request, or stops the agent that works on it. Its parts of the code are free again. */
    public function reject(string $userId, string $id): bool
    {
        $c = $this->find($id);
        if (! $c || ! in_array($c->status, self::CLOSE_FROM, true)) {
            return false;
        }
        $to = $c->origin === 'linked' ? 'declined' : (in_array($c->status, ['waiting', 'working', 'checking', 'queued'], true) ? 'cancelled' : 'rejected');
        if (DB::table('code_changes')->where('id', $id)->where('status', $c->status)->update(['status' => $to, 'finished_at' => now(), 'updated_at' => now()]) !== 1) {
            return false;
        }
        $this->release($id);
        $this->note($id, 'step', 'person', $userId, StoredText::of($to), step: 'reject');
        if ($c->status === 'working' || $c->status === 'checking') {
            $this->box->stop($id); // the row is closed first, so a run that ends now changes nothing
        }
        if ($c->status !== 'offered') {
            CodeWorkJob::dispatch('close', $id); // the working copy and its branch go away
        }
        if ($c->origin === 'linked') {
            rescue(fn () => app(CodeOffers::class)->answer($id, 'declined'), null, false);
        }

        return true;
    }

    /** Removes the working copy of a change request that is closed. A queued job calls this. */
    public function closeCopy(string $id): void
    {
        if (in_array($this->find($id)?->status, ['cancelled', 'rejected', 'declined'], true)) {
            $this->box->close($id);
        }
    }

    /**
     * A step that was cut off (the worker or the box restarted) leaves a row that nobody works on. It is
     * closed after the longest time the step can take, so that it holds up neither the queue nor the
     * change lab. Then the queue goes on. The scheduler calls this. Returns the number of rows it closed.
     */
    public function sweep(): int
    {
        if (! $this->ready()) {
            return 0;
        }
        $agent = 2 * max(10, min(1800, (int) config('change_lab.agent_seconds', 600)));
        $deploy = 2 * (int) config('change_lab.deploy_seconds', 3600) + (int) config('change_lab.busy_wait_seconds', 1200);
        $n = 0;
        foreach (['working' => $agent + 3 * (int) config('change_lab.busy_wait_seconds', 1200), 'checking' => $deploy, 'joining' => $deploy, 'rolling_back' => $deploy] as $status => $seconds) {
            foreach (DB::table('code_changes')->where('status', $status)->where('updated_at', '<', now()->subSeconds($seconds))->limit(20)->pluck('id') as $id) {
                $why = StoredText::of('This step was cut off, so it was closed.').($status === 'joining' || $status === 'rolling_back' ? ' '.StoredText::of('Check the live code before you try again.') : '');
                if ($status === 'rolling_back') {
                    DB::table('code_changes')->where('id', $id)->where('status', $status)->update(['status' => 'joined', 'result' => $why, 'updated_at' => now()]);
                } else {
                    $this->close((string) $id, $status === 'joining' ? 'join_failed' : 'failed', $why, 'sweep', $status);
                }
                $n++;
            }
        }
        if (DB::table('code_changes')->where('status', 'queued')->exists()) {
            CodeWorkJob::dispatch('join', '');
        }

        return $n;
    }

    /**
     * The join queue. One change joins at a time, in the order of the approvals. A queued job calls
     * this after an approval and after every join and rollback. Every gate is checked again at this
     * moment. A join that fails does not hold up the changes behind it.
     */
    public function joinNext(): void
    {
        while (true) {
            if (! $this->enabled() || $this->lab->busy()) {
                return;
            }
            $next = DB::table('code_changes')->where('status', 'queued')->orderBy('queue_no')->first();
            if (! $next || DB::table('code_changes')->where('id', $next->id)->where('status', 'queued')->update(['status' => 'joining', 'updated_at' => now()]) !== 1) {
                return;
            }
            if (! $this->joinNow((string) $next->id)) {
                return; // the box is busy: the change keeps its place, and the scheduler starts the queue again
            }
        }
    }

    /** Joins one change. False when the box was busy and the change went back to its place in the queue. */
    private function joinNow(string $id): bool
    {
        $c = $this->find($id);
        $diff = (string) $c->diff;
        // The approval is of a person who is an owner or operator at this moment too.
        if (! $this->isOperator((string) $c->approved_by)) {
            $this->close($id, 'join_failed', StoredText::of('The person who approved this change is no longer an owner of this box. Nothing was applied.'), 'join');

            return true;
        }
        if (! hash_equals(hash('sha256', $diff), (string) $c->diff_hash) || ChangeLabGuard::refused($diff) !== []) {
            $this->close($id, 'refused', StoredText::of('The stored change does not match its hash, or touches files the lab may never change. Nothing was applied.'), 'join');

            return true;
        }
        // The live code changed after this request was made: the change is put on the code as it is now and checked again.
        if (DB::table('code_changes')->where('id', '!=', $id)->where(fn ($q) => $q->where('joined_at', '>=', $c->created_at)->orWhere('rolled_back_at', '>=', $c->created_at))->exists() && ($why = $this->checkAgain($c)) !== null) {
            $this->close($id, 'join_failed', $why, 'join');

            return true;
        }
        $r = $this->box->join($id, $diff, (string) $c->diff_hash);
        if (! $r['ok'] && ($r['busy'] ?? false)) {
            DB::table('code_changes')->where('id', $id)->where('status', 'joining')->update(['status' => 'queued', 'updated_at' => now()]);

            return false;
        }
        if (! $r['ok']) {
            $this->close($id, 'join_failed', ($r['error'] ?: StoredText::of('The deploy step failed.')).($r['output'] !== '' ? "\n".$r['output'] : ''), 'join');

            return true;
        }
        $rollback = $r['rollback'] !== [] ? implode(' ', $r['rollback']) : 'box_admin.py lab tree-rollback '.$id;
        DB::table('code_changes')->where('id', $id)->update(['status' => 'joined', 'joined_at' => now(), 'base_commit' => $r['base'] ?? $c->base_commit,
            'db_marker' => $r['db_marker'] !== null ? json_encode($r['db_marker']) : null, 'rollback_command' => mb_substr($rollback, 0, 300),
            'result' => mb_substr($r['output'] ?: 'Applied.', 0, 4000), 'updated_at' => now()]);
        $this->release($id);
        $this->box->close($id);
        $this->note($id, 'step', 'node', 'node', StoredText::of($r['db_marker'] !== null ? 'joined: base :commit, database backed up first' : 'joined: base :commit', ['commit' => (string) ($r['base'] ?? '')]), step: 'join');
        if ($c->origin === 'linked') {
            rescue(fn () => app(CodeOffers::class)->answer($id, 'applied'), null, false);
        }

        return true;
    }

    /**
     * Puts an approved change on the code that runs now and runs its checks again. Null when it is the same
     * change and no check that passed before fails now, else the reason why it does not join.
     */
    private function checkAgain(object $c): ?string
    {
        $id = (string) $c->id;
        $open = $this->box->open($id, (string) $c->branch, (string) $c->diff);
        $now = $open['ok'] ? $this->box->diff($id) : ['ok' => false, 'hash' => null];
        if (! $open['ok'] || ! $now['ok'] || $now['hash'] !== (string) $c->diff_hash) {
            return StoredText::of('Another change joined before this one, and this change does not fit the code any more. Nothing was applied. Ask the agent for more work.');
        }
        $passed = array_column(array_filter(json_decode((string) $c->checks, true) ?: [], fn ($k) => ($k['ok'] ?? null) === true), 'name');
        $checks = $this->box->check($id, json_decode((string) $c->tests, true) ?: [])['checks'];
        $bad = array_filter($checks, fn ($k) => $k['ok'] === false && in_array($k['name'], $passed, true));
        if ($bad === []) {
            return null;
        }
        DB::table('code_changes')->where('id', $id)->update(['checks' => json_encode($checks)]);

        return StoredText::of('Another change joined before this one, and now these checks fail: :list. Nothing was applied. Ask the agent for more work.', ['list' => implode(', ', array_column($bad, 'name'))]);
    }

    /** Files the rollback of the change that joined last. Returns its id, or null when there is none or the live code is busy. */
    public function fileRollback(string $userId): ?string
    {
        if (! $this->isOperator($userId) || $this->lab->busy()) {
            return null;
        }
        $last = DB::table('code_changes')->where('status', 'joined')->orderByDesc('joined_at')->first(['id']);
        if (! $last || DB::table('code_changes')->where('id', $last->id)->where('status', 'joined')->update(['status' => 'rolling_back', 'updated_at' => now()]) !== 1) {
            return null;
        }
        $this->note((string) $last->id, 'step', 'person', $userId, StoredText::of('rollback asked'), step: 'rollback_ask');
        CodeWorkJob::dispatch('rollback', (string) $last->id, $userId);

        return (string) $last->id;
    }

    /** Runs the rollback step recorded for this change. A failed rollback leaves the change joined. */
    public function rollbackNow(string $id, string $userId): void
    {
        $c = DB::table('code_changes')->where('id', $id)->where('status', 'rolling_back')->first();
        if (! $c) {
            return;
        }
        // Only the recorded step runs, and it must name this change.
        if (preg_match('/^box_admin\.py lab tree-rollback ([0-9a-f-]{36})$/', (string) $c->rollback_command, $m) !== 1 || $m[1] !== $id) {
            DB::table('code_changes')->where('id', $id)->update(['status' => 'joined', 'result' => StoredText::of('The recorded rollback step is not readable. Nothing was rolled back.'), 'updated_at' => now()]);
            $this->note($id, 'step', 'node', 'node', StoredText::of('unreadable rollback step'), ok: false, step: 'rollback');

            return;
        }
        $r = $this->box->rollback($m[1]);
        if (! $r['ok']) {
            DB::table('code_changes')->where('id', $id)->update(['status' => 'joined', 'updated_at' => now(),
                'result' => mb_substr(StoredText::of('The rollback failed. The change is still joined.').' '.($r['error'] ?? ''), 0, 4000)]);
            $this->note($id, 'step', 'node', 'node', (string) ($r['error'] ?? ''), ok: false, step: 'rollback');
        } else {
            DB::table('code_changes')->where('id', $id)->update(['status' => 'rolled_back', 'rolled_back_at' => now(),
                'result' => mb_substr(StoredText::of('Rolled back.').' '.$r['output'], 0, 4000), 'updated_at' => now()]);
            $this->note($id, 'step', 'person', $userId, StoredText::of('rolled back to :commit', ['commit' => (string) ($r['base'] ?? '')]), step: 'rollback');
        }
        CodeWorkJob::dispatch('join', $id);
    }

    // ── Notes between agents and people ──────────────────────────────────────────────────────

    /** A person writes a note for the agent of one change request, or for all agents. */
    public function tell(string $userId, ?string $toChangeId, string $text): ?string
    {
        $text = trim(mb_substr($text, 0, 2000));
        if ($text === '' || ! $this->isOperator($userId) || ($toChangeId !== null && ! $this->find($toChangeId))) {
            return __('Write a note, and choose a change request or all agents.');
        }
        $this->note(null, 'message', 'person', $userId, $text, to: $toChangeId);

        return null;
    }

    /** What the agent of this change request printed so far. */
    public function progress(string $id): array
    {
        $c = $this->find($id);
        if (! $c || ! in_array($c->status, ['working', 'checking'], true)) {
            return ['status' => $c->status ?? null, 'text' => '', 'quiet_seconds' => null];
        }
        $p = $this->box->progress($id);

        return ['status' => (string) $c->status, 'text' => $p['ok'] ? $p['text'] : '', 'quiet_seconds' => $p['quiet_seconds']];
    }

    // ── Reading for the page and for the spoken answers ──────────────────────────────────────

    public function find(string $id): ?object
    {
        return Str::isUuid($id) ? DB::table('code_changes')->where('id', $id)->first() : null;
    }

    /**
     * The change requests for the page, newest first. Text from an agent, from the checks and from a
     * linked box is data: the page shows it as text.
     *
     * @return list<array<string, mixed>>
     */
    public function changes(): array
    {
        if (! $this->ready()) {
            return [];
        }
        $rows = DB::table('code_changes')->orderByDesc('created_at')->limit(self::LIST_ROWS)->get();
        $ids = $rows->pluck('id')->all();
        $claims = DB::table('code_change_claims')->whereIn('change_id', $ids)->whereNull('released_at')->orderBy('path')->get(['change_id', 'path'])->groupBy('change_id');
        $notes = DB::table('code_change_notes')->whereIn('change_id', $ids)->whereIn('kind', ['review', 'step'])->orderBy('created_at')->get()->groupBy('change_id');
        $names = DB::table('users')->whereIn('id', $rows->pluck('user_id')->merge($notes->flatten(1)->pluck('from_user_id'))->filter()->unique()->all())->pluck('name', 'id');
        $queue = DB::table('code_changes')->where('status', 'queued')->orderBy('queue_no')->pluck('id')->all();
        $files = fn ($v) => json_decode((string) ($v ?? '[]'), true) ?: [];

        return $rows->map(fn ($c) => [
            'id' => (string) $c->id, 'ref' => (string) $c->ref, 'task_id' => $c->task_id, 'origin' => (string) $c->origin, 'peer_name' => $c->peer_name,
            'asked_by' => (string) ($names[$c->user_id] ?? ''), 'agent' => (string) $c->agent_name, 'branch' => (string) $c->branch, 'status' => (string) $c->status,
            'request' => (string) $c->request, 'summary' => (string) ($c->summary ?? ''), 'words' => (string) ($c->words ?? ''),
            'diff' => (string) ($c->diff ?? ''), 'hash' => $c->diff_hash, 'files' => $files($c->files), 'tests' => $files($c->tests), 'checks' => $files($c->checks),
            'problem' => $c->problem === null ? null : StoredText::read($c->problem), 'result' => $c->result === null ? null : StoredText::read($c->result),
            'base_commit' => $c->base_commit, 'contained' => $c->contained === null ? null : (bool) $c->contained,
            'migration' => ChangeLabGuard::holdsMigration($files($c->files)), 'queue_place' => ($at = array_search($c->id, $queue, true)) === false ? null : $at + 1,
            'reviewed' => $c->diff_hash !== null && $this->reviewed($c), 'holds' => ($claims[$c->id] ?? collect())->pluck('path')->all(),
            'reviews' => ($notes[$c->id] ?? collect())->where('kind', 'review')->map(fn ($n) => ['by' => $n->from_kind === 'person' ? (string) ($names[$n->from_user_id] ?? '') : (string) $n->from_name,
                'kind' => (string) $n->from_kind, 'verdict' => (string) $n->verdict, 'words' => (string) $n->body, 'current' => $n->diff_hash === $c->diff_hash, 'at' => (string) $n->created_at])->values()->all(),
            'steps' => ($notes[$c->id] ?? collect())->where('kind', 'step')->map(fn ($n) => ['ok' => (bool) $n->ok, 'words' => StoredText::read((string) $n->body), 'at' => (string) $n->created_at])->values()->slice(-12)->values()->all(),
            'created_at' => (string) $c->created_at, 'joined_at' => $c->joined_at ? (string) $c->joined_at : null, 'rolled_back_at' => $c->rolled_back_at ? (string) $c->rolled_back_at : null,
        ])->all();
    }

    /**
     * The newest notes between agents and people, for the page. They are data.
     *
     * @return list<array<string, mixed>>
     */
    public function messages(): array
    {
        if (! $this->ready()) {
            return [];
        }
        $rows = DB::table('code_change_notes')->where('kind', 'message')->orderByDesc('created_at')->limit(30)->get();
        $refs = DB::table('code_changes')->whereIn('id', $rows->pluck('change_id')->merge($rows->pluck('to_change_id'))->filter()->unique()->all())->pluck('ref', 'id');
        $names = DB::table('users')->whereIn('id', $rows->pluck('from_user_id')->filter()->unique()->all())->pluck('name', 'id');

        return $rows->map(fn ($n) => ['from_kind' => (string) $n->from_kind, 'from' => $n->from_kind === 'person' ? (string) ($names[$n->from_user_id] ?? '') : (string) $n->from_name,
            'from_ref' => $n->change_id ? ($refs[$n->change_id] ?? null) : null, 'to_ref' => $n->to_change_id ? ($refs[$n->to_change_id] ?? null) : null,
            'text' => (string) $n->body, 'at' => (string) $n->created_at])->all();
    }

    /** The newest open change request this person asked for, or the newest one of all. For the spoken answers. */
    public function newestOf(string $userId): ?object
    {
        return $this->ready() ? DB::table('code_changes')->where('user_id', $userId)->orderByDesc('created_at')->first() : null;
    }

    // ── Parts of the code ────────────────────────────────────────────────────────────────────

    /**
     * The parts other open change requests hold.
     *
     * @return list<array{path: string, ref: string, change_id: string}>
     */
    public function heldByOthers(string $id): array
    {
        return DB::table('code_change_claims as k')->join('code_changes as c', 'c.id', '=', 'k.change_id')->whereNull('k.released_at')
            ->where('k.change_id', '!=', $id)->whereIn('c.status', self::OPEN)->orderBy('k.created_at')->limit(400)
            ->get(['k.path', 'c.ref', 'k.change_id', 'k.created_at'])->map(fn ($r) => ['path' => (string) $r->path, 'ref' => (string) $r->ref, 'change_id' => (string) $r->change_id])->all();
    }

    /**
     * The files of this change that lie in a part another open change request holds.
     *
     * @param  list<string>  $files
     * @return list<array{file: string, ref: string}>
     */
    public function conflicts(string $id, array $files): array
    {
        $out = [];
        $held = $this->heldByOthers($id);
        foreach ($files as $f) {
            foreach ($held as $h) {
                if (AgentWords::within((string) $f, $h['path'])) {
                    $out[] = ['file' => (string) $f, 'ref' => $h['ref']];

                    break;
                }
            }
        }

        return $out;
    }

    /**
     * Holds the files of a staged change, or gives back the ones another open change request holds. One
     * at a time: the row of the settings is locked while the parts are compared and written.
     *
     * @param  list<string>  $files
     * @return list<array{file: string, ref: string}>
     */
    private function hold(string $id, array $files): array
    {
        DB::table('code_work_settings')->insertOrIgnore(['id' => 'node', 'review_needed' => false, 'take_offers' => false, 'created_at' => now(), 'updated_at' => now()]);

        return DB::transaction(function () use ($id, $files): array {
            DB::table('code_work_settings')->where('id', 'node')->lockForUpdate()->first();
            $taken = $this->conflicts($id, $files);
            if ($taken === []) {
                $this->claim($id, $files, 'diff');
            }

            return $taken;
        });
    }

    /**
     * Holds parts of the code for this change request. A part that a change request before it already
     * holds, or that lies in or around such a part, is not held a second time: the first one keeps it.
     * The files of a staged diff are always held, because the diff was checked against the others first.
     *
     * @param  list<string>  $paths
     */
    private function claim(string $id, array $paths, string $source): void
    {
        $have = DB::table('code_change_claims')->where('change_id', $id)->whereNull('released_at')->pluck('path')->all();
        $others = $source === 'diff' ? [] : $this->heldByOthers($id);
        $lost = [];
        foreach (array_slice($paths, 0, 400) as $p) {
            if (($p = AgentWords::path($p)) === null || in_array($p, $have, true)) {
                continue;
            }
            foreach ($others as $o) {
                if (AgentWords::within($p, $o['path']) || AgentWords::within($o['path'], $p)) {
                    $lost[] = $p.' ('.$o['ref'].')';

                    continue 2;
                }
            }
            DB::table('code_change_claims')->insert(['id' => (string) Str::uuid(), 'change_id' => $id, 'path' => $p, 'source' => $source, 'created_at' => now()]);
            $have[] = $p;
        }
        if ($lost !== []) {
            $this->note($id, 'step', 'node', 'node', StoredText::of('not held, another change request has them: :list', ['list' => implode(', ', array_slice($lost, 0, 12))]), ok: false, step: 'claim');
        }
    }

    private function release(string $id): void
    {
        DB::table('code_change_claims')->where('change_id', $id)->whereNull('released_at')->update(['released_at' => now()]);
    }

    // ── Shared small parts ───────────────────────────────────────────────────────────────────

    /**
     * The notes an agent reads: for its change request, or for all, from other agents and from people.
     *
     * @return list<array{from: string, text: string}>
     */
    private function notesFor(string $id): array
    {
        return DB::table('code_change_notes as n')->leftJoin('code_changes as c', 'c.id', '=', 'n.change_id')->where('n.kind', 'message')
            ->where(fn ($q) => $q->whereNull('n.to_change_id')->orWhere('n.to_change_id', $id))->where(fn ($q) => $q->whereNull('n.change_id')->orWhere('n.change_id', '!=', $id)->orWhere('n.from_kind', 'person'))
            ->where('n.created_at', '>=', now()->subDays(14))->orderByDesc('n.created_at')->limit(20)->get(['n.from_kind', 'n.from_name', 'n.body', 'c.ref'])
            ->map(fn ($n) => ['from' => AgentWords::sender((string) $n->from_kind, (string) $n->from_name, $n->ref), 'text' => (string) $n->body])->reverse()->values()->all();
    }

    private function newRef(): string
    {
        do {
            $ref = 'c-'.bin2hex(random_bytes(3));
        } while (DB::table('code_changes')->where('ref', $ref)->exists());

        return $ref;
    }

    /** Closes a change request in a final state with the words for the page. Its parts of the code are free again. */
    public function close(string $id, string $status, string $why, string $step, ?string $from = null): void
    {
        // A change the owner closed meanwhile stays closed.
        if (DB::table('code_changes')->where('id', $id)->when($from !== null, fn ($q) => $q->where('status', $from))->whereNotIn('status', ['cancelled', 'rejected', 'declined'])
            ->update(['status' => $status, 'problem' => StoredText::fit($why, 4000), 'finished_at' => now(), 'updated_at' => now()]) !== 1) {
            return;
        }
        if (! in_array($status, self::OPEN, true) && ! in_array($status, self::MORE_FROM, true)) {
            $this->release($id);
        }
        $this->note($id, 'step', 'node', 'node', $why, ok: false, step: $step);
        if (in_array($status, ['join_failed', 'refused'], true)) {
            $c = $this->find($id);
            if ($c && $c->origin === 'linked') {
                rescue(fn () => app(CodeOffers::class)->answer($id, 'refused'), null, false);
            }
        }
        if (in_array($status, ['failed', 'refused', 'join_failed'], true)) {
            $this->tellOwner($id);
        }
    }

    /** Tells the person who asked that a change waits for them, on their own channels. No code and no words of an agent are in the notice. */
    private function tellOwner(string $id): void
    {
        $c = $this->find($id);
        if ($c) {
            $title = $c->status === 'ready' ? fn () => __('A code change is ready for you to read') : fn () => __('A code change did not work out');
            rescue(fn () => app(Notifier::class)->signal('code', 'person', (string) $c->user_id, 2, $title,
                fn () => __('Change :ref. Open the code changes page.', ['ref' => (string) $c->ref]), 'code-change:'.$id.':'.$c->status, ['open' => SpokenCodeWork::PAGE]), null, false);
        }
    }

    /**
     * One note: a step, a message or a review. A step also goes to the audit log of the node. A
     * missing audit sink does not undo the step; the notes table keeps it.
     */
    public function note(?string $changeId, string $kind, string $fromKind, string $from, string $body, ?string $to = null, ?string $verdict = null, ?string $hash = null, bool $ok = true, ?string $step = null): void
    {
        $person = $fromKind === 'person';
        DB::table('code_change_notes')->insert(['id' => (string) Str::uuid(), 'change_id' => $changeId, 'kind' => $kind, 'from_kind' => $fromKind,
            'from_name' => $person ? 'person' : mb_substr($from, 0, 80), 'from_user_id' => $person ? $from : null, 'to_change_id' => $to, 'verdict' => $verdict, 'diff_hash' => $hash,
            'ok' => $ok, 'body' => $body === '' ? null : StoredText::fit($body, 8000), 'created_at' => now()]);
        if ($kind === 'message') {
            return;
        }
        try {
            app(AuditService::class)->append('admin', 'code.'.($step ?? $kind), ['change' => $changeId, 'ok' => $ok, 'by' => $person ? 'person' : mb_substr($from, 0, 80),
                'verdict' => $verdict, 'detail' => mb_substr(StoredText::read($body, 'en'), 0, 300)], 'code_changes', $person ? $from : null);
        } catch (\Throwable) {
        }
    }
}
