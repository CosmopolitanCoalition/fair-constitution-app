<?php

namespace App\Services\Publishing;

use App\Models\User;
use App\Services\Organizations\OrgAccounts;
use App\Services\Organizations\OrgAssets;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane post-queue (W-0642, W-0644). The queue of outside posts: drafts, approvals and the list by day.
 *
 * A post belongs to an owner: a person, or an organization. It holds a text, optional files, more
 * values a platform needs, a target (one outside account of that owner, on one platform) and a
 * publish time. Its state is one of:
 *   draft      being written
 *   waiting    waits for an approval
 *   approved   approved by the person, or for an organization by an officer; goes out at its time
 *   sending    the sender works on it now
 *   sent       the platform took it
 *   failed     it did not go; the failure sentence says why
 *   cancelled  it will not go
 *
 * NOTHING LEAVES THE NODE WITHOUT AN APPROVAL, given for this one post. Who approves:
 *   a person's post        the person
 *   an organization's post an officer: its agent, or an active member the agent gave the publishing
 *                          task (OrgPublishing::may, which asks OrgDelegationService::mayPerform)
 * An organization's post goes out through one of the organization's accounts (OrgAccounts). A use the
 * organization switched off for that account stops the post at the check, at approval and in the sender.
 * The approval keeps who and when, and a hash of what was approved. Any change after the approval
 * removes it. PostSender checks the approval, the hash and the rules again before it sends.
 *
 * Who writes a post: the person for their own posts; any current member of an organization for its
 * posts. Who reads the queue: the same people.
 *
 * Methods that change something return ['ok' => true, ...] or ['ok' => false, 'status' => http
 * status, 'message' => one sentence, 'problems' => every problem the check found].
 */
class OutsidePosts
{
    public const TABLE = 'outside_posts';

    public const EVENTS = 'outside_post_events';

    public const STATES = ['draft', 'waiting', 'approved', 'sending', 'sent', 'failed', 'cancelled'];

    /** States in which the post can still be changed. */
    private const OPEN = ['draft', 'waiting', 'approved', 'failed'];

    /** The most posts one list read returns. */
    private const LIMIT = 300;

    /** The most organizations listed for one person. */
    private const ORG_LIMIT = 200;

    private const NOT_FOUND = 'That post was not found.';

    private ?bool $ready = null;

    public function __construct(
        private readonly OrgAssets $orgs,
        private readonly PlatformRules $rules,
        private readonly PlatformAdapters $adapters,
        private readonly PostAccounts $accounts,
        private readonly PostFiles $files,
    ) {}

    public function ready(): bool
    {
        return $this->ready ??= Schema::hasTable(self::TABLE) && Schema::hasTable(self::EVENTS);
    }

    // ── Who ──────────────────────────────────────────────────────────────────────────────────

    /** May this person write posts for this owner? */
    public function mayDraft(User $user, string $ownerType, string $ownerId): bool
    {
        if ($ownerType === 'user') {
            return $ownerId === (string) $user->getKey();
        }

        return $ownerType === 'organization' && $this->orgs->sees((string) $user->getKey(), $ownerId);
    }

    /** May this person approve posts for this owner right now? */
    public function mayApprove(User $user, string $ownerType, string $ownerId): bool
    {
        if ($ownerType === 'user') {
            return $ownerId === (string) $user->getKey();
        }

        // Lane post-org-join: the agent, or an active member with the publishing task.
        return $ownerType === 'organization' && Str::isUuid($ownerId) && app(OrgPublishing::class)->may($user, $ownerId);
    }

    /**
     * The owners this person writes posts for: themselves first, then their organizations.
     *
     * @return list<array{owner: string, type: string, id: string, name: ?string, can_approve: bool}>
     */
    public function owners(User $user): array
    {
        $me = (string) $user->getKey();
        $out = [['owner' => 'me', 'type' => 'user', 'id' => $me, 'name' => null, 'can_approve' => true]];
        $ids = $this->orgs->orgsOf($me);
        if ($ids !== [] && Schema::hasTable('organizations')) {
            foreach (DB::table('organizations')->whereIn('id', $ids)->orderBy('name')->limit(self::ORG_LIMIT)->get(['id', 'name']) as $o) {
                $out[] = ['owner' => (string) $o->id, 'type' => 'organization', 'id' => (string) $o->id, 'name' => (string) $o->name,
                    'can_approve' => $this->mayApprove($user, 'organization', (string) $o->id)]; // lane post-org-join
            }
        }

        return $out;
    }

    /** @return array{0: string, 1: string}|null the owner type and id for "me" or an organization id the person belongs to */
    public function ownerOf(User $user, ?string $owner): ?array
    {
        if ($owner === null || $owner === '' || $owner === 'me') {
            return ['user', (string) $user->getKey()];
        }
        if (! Str::isUuid($owner) || ! $this->mayDraft($user, 'organization', $owner)) {
            return null;
        }

        return ['organization', $owner];
    }

    // ── The list ─────────────────────────────────────────────────────────────────────────────

    /**
     * The queue of one owner between two times, with the drafts that have no time yet. Null when the
     * person may not read it.
     *
     * @return array<string, mixed>|null
     */
    public function listing(User $user, ?string $owner, ?string $from = null, ?string $to = null): ?array
    {
        $who = $this->ownerOf($user, $owner);
        if ($who === null) {
            return null;
        }
        [$type, $id] = $who;
        $start = $this->parse($from) ?? CarbonImmutable::now()->subDays(7)->startOfDay();
        $end = $this->parse($to) ?? CarbonImmutable::now()->addDays(60)->endOfDay();
        $posts = [];
        if ($this->ready()) {
            $rows = DB::table(self::TABLE)->where('owner_type', $type)->where('owner_id', $id)->whereNull('deleted_at')
                ->where(fn ($q) => $q->whereNull('publish_at')->orWhereBetween('publish_at', [$start, $end]))
                ->orderBy('publish_at')->orderBy('created_at')->limit(self::LIMIT)->get();
            $names = $this->names($rows->pluck('approved_by')->filter()->map(fn ($v) => (string) $v)->unique()->values()->all());
            $canApprove = $this->mayApprove($user, $type, $id);
            $accounts = $this->accounts->accounts($type, $id);
            foreach ($rows as $row) {
                $posts[] = $this->view($row, $canApprove, $names, $accounts);
            }
        }

        return [
            'ready' => $this->ready(),
            'owner' => $type === 'user' ? 'me' : $id,
            'owner_type' => $type,
            'can_approve' => $this->mayApprove($user, $type, $id),
            'from' => $start->utc()->format('Y-m-d\TH:i:s\Z'),
            'to' => $end->utc()->format('Y-m-d\TH:i:s\Z'),
            'posts' => $posts,
            'accounts' => $this->accounts->choices($type, $id),
            'platforms' => $this->platformList(),
            'max_attempts' => self::maxAttempts(),
        ];
    }

    /**
     * Each platform with a rule set: its key, its name, its rules and whether this node can send to it.
     *
     * @return list<array<string, mixed>>
     */
    public function platformList(): array
    {
        $out = [];
        foreach ($this->rules->platforms() as $p) {
            $r = $this->rules->for($p);
            if ($r === null) {
                continue;
            }
            $out[] = ['key' => $p, 'name' => (string) ($r['name'] ?? $p), 'rules' => $r, 'has_sender' => $this->adapters->has($p)];
        }

        return $out;
    }

    /**
     * Where a post goes, in one sentence for the page and for the assistant. Null when its account is gone.
     *
     * @param  list<array<string, mixed>>|null  $accounts  the accounts of the owner (PostAccounts::accounts), when they are read already
     */
    public function goesTo(object $row, ?array $accounts = null): ?string
    {
        $d = PostDraft::fromRow($row);
        $account = PostAccounts::pick($accounts ?? $this->accounts->accounts($d->ownerType, $d->ownerId), $d->accountKind, $d->accountRef);

        return $account === null ? null : PostDestinations::say($account, $d->fields);
    }

    /** One post as the page shows it. */
    public function view(object $row, bool $canApprove, array $names = [], ?array $accounts = null): array
    {
        $d = PostDraft::fromRow($row);
        $problems = json_decode((string) ($row->problems ?? ''), true);
        $approver = $row->approved_by !== null ? (string) $row->approved_by : null;

        return [
            'id' => (string) $row->id, 'platform' => $d->platform, 'platform_name' => $this->rules->name($d->platform),
            'account_kind' => $d->accountKind, 'account_ref' => $d->accountRef, 'goes_to' => $this->goesTo($row, $accounts),
            'body' => $d->text, 'fields' => (object) $d->fields,
            'attachments' => array_map(fn (array $f) => [
                'source' => $f['source'] ?? null, 'path' => $f['path'] ?? null, 'item_id' => $f['item_id'] ?? null, 'project_id' => $f['project_id'] ?? null,
                'name' => $f['name'] ?? null, 'kind' => $f['kind'] ?? null, 'ext' => $f['ext'] ?? null, 'bytes' => $f['bytes'] ?? null, 'seconds' => $f['seconds'] ?? null,
            ], $d->attachments),
            'publish_at' => $d->publishAt, 'state' => (string) $row->state,
            'problems' => is_array($problems) ? array_values($problems) : [],
            'approved_by' => $approver, 'approved_by_name' => $approver !== null ? ($names[$approver] ?? null) : null,
            'approved_at' => PostDraft::time($row->approved_at ?? null),
            'attempts' => (int) $row->attempts, 'failure' => $row->failure, 'outside_url' => $row->outside_url,
            'sent_at' => PostDraft::time($row->sent_at ?? null),
            'can_edit' => in_array((string) $row->state, self::OPEN, true),
            'can_approve' => $canApprove && in_array((string) $row->state, ['draft', 'waiting', 'failed'], true),
            'has_sender' => $this->adapters->has($d->platform),
        ];
    }

    /** One post, when the person may read it. */
    public function show(User $user, string $id): ?array
    {
        $row = $this->find($id);
        if ($row === null || ! $this->mayDraft($user, (string) $row->owner_type, (string) $row->owner_id)) {
            return null;
        }

        return $this->view($row, $this->mayApprove($user, (string) $row->owner_type, (string) $row->owner_id),
            $row->approved_by !== null ? $this->names([(string) $row->approved_by]) : []);
    }

    // ── The check ────────────────────────────────────────────────────────────────────────────

    /**
     * Every problem that stops this post, each as one plain sentence: the target, the time, then the
     * platform's rules (through the platform's adapter when the node has one).
     *
     * @return list<string>
     */
    public function problems(PostDraft $d): array
    {
        $out = [];
        if ($this->rules->for($d->platform) === null) {
            return [__('Choose a platform this box knows.')];
        }
        $account = $this->accounts->find($d->ownerType, $d->ownerId, $d->accountKind, $d->accountRef);
        if ($account === null) {
            $out[] = $d->accountRef === null ? __('Choose the account to post to.') : __('The account of this post is no longer connected.');
        } elseif ($account['platform'] !== $d->platform) {
            $out[] = __('The account is not a :name account.', ['name' => $this->rules->name($d->platform)]);
        } elseif (($unset = PostDestinations::problem($account)) !== null) {
            $out[] = $unset;
        } elseif ($d->accountKind === PostAccounts::ORG_ACCOUNT) {
            // Lane post-org-join: a use the organization switched off for this account stops the post here already.
            $why = app(OrgAccounts::class)->useProblem($d->ownerId, (string) $d->accountRef, PostAccounts::usesFor($d));
            if ($why !== null) {
                $out[] = $why;
            }
        }
        if ($d->publishAt === null) {
            $out[] = __('Choose a time to publish.');
        }
        $adapter = $this->adapters->for($d->platform);
        $out = array_merge($out, $adapter !== null ? $adapter->check($d) : $this->rules->check($d));

        return array_values(array_unique($out));
    }

    /**
     * The problems of a post that is not saved yet, for the page to show while the person writes.
     *
     * @param  array<string, mixed>  $input
     * @return array{ok: bool, problems?: list<string>, status?: int, message?: string}
     */
    public function preview(User $user, array $input): array
    {
        $who = $this->ownerOf($user, isset($input['owner']) ? (string) $input['owner'] : null);
        if ($who === null) {
            return ['ok' => false, 'status' => 404, 'message' => __('That owner was not found.')];
        }
        $built = $this->build($who[0], $who[1], $input, null);
        if (isset($built['error'])) {
            return ['ok' => false, 'status' => 422, 'message' => $built['error']];
        }

        return ['ok' => true, 'problems' => array_values(array_unique(array_merge($built['file_problems'], $this->problems($built['draft']))))];
    }

    /**
     * W-0644: one text and one set of files checked against several platforms at once, before
     * anything is saved or sent. Each problem names its platform. $targets is a list of
     * {platform, account_kind, account_ref}. Nothing is written.
     *
     * @param  array<string, mixed>  $input
     * @param  list<array<string, mixed>>  $targets
     * @return array<string, mixed>
     */
    public function previewTargets(User $user, array $input, array $targets): array
    {
        $problems = [];
        $by = [];
        foreach ($targets as $target) {
            $one = $this->preview($user, array_merge($input, array_intersect_key($target, array_flip(['platform', 'account_kind', 'account_ref']))));
            if (! ($one['ok'] ?? false)) {
                return $one;
            }
            $by[] = ['platform' => (string) ($target['platform'] ?? ''), 'problems' => $one['problems']];
            $problems = array_merge($problems, $one['problems']);
        }

        return ['ok' => true, 'problems' => array_values(array_unique($problems)), 'targets' => $by];
    }

    // ── Changing the queue ───────────────────────────────────────────────────────────────────

    /**
     * Makes a draft. $input: owner ("me" or an organization id), platform, account_kind, account_ref,
     * body, fields, attachments, publish_at.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(User $user, array $input): array
    {
        if (! $this->ready()) {
            return ['ok' => false, 'status' => 422, 'message' => __('This box needs a database update before that can be saved.')];
        }
        $who = $this->ownerOf($user, isset($input['owner']) ? (string) $input['owner'] : null);
        if ($who === null) {
            return ['ok' => false, 'status' => 404, 'message' => __('That owner was not found.')];
        }
        $built = $this->build($who[0], $who[1], $input, null);
        if (isset($built['error'])) {
            return ['ok' => false, 'status' => 422, 'message' => $built['error']];
        }
        $id = (string) Str::uuid();
        $problems = array_values(array_unique(array_merge($built['file_problems'], $this->problems($built['draft']))));
        $now = now();
        DB::table(self::TABLE)->insert($built['columns'] + [
            'id' => $id, 'owner_type' => $who[0], 'owner_id' => $who[1], 'created_by' => (string) $user->getKey(),
            'state' => 'draft', 'problems' => json_encode($problems), 'attempts' => 0, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->event($id, (string) $user->getKey(), 'made');

        return ['ok' => true, 'id' => $id, 'post' => $this->show($user, $id)];
    }

    /**
     * Changes a post. A post that was approved, or waits for an approval, waits again with no approval:
     * an edit after approval removes the approval. A failed post becomes a draft again.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(User $user, string $id, array $input): array
    {
        $row = $this->find($id);
        if ($row === null || ! $this->mayDraft($user, (string) $row->owner_type, (string) $row->owner_id)) {
            return ['ok' => false, 'status' => 404, 'message' => __(self::NOT_FOUND)];
        }
        if (! in_array((string) $row->state, self::OPEN, true)) {
            return ['ok' => false, 'status' => 422, 'message' => __('A post that is sending, sent or cancelled cannot be changed.')];
        }
        $built = $this->build((string) $row->owner_type, (string) $row->owner_id, $input, $row);
        if (isset($built['error'])) {
            return ['ok' => false, 'status' => 422, 'message' => $built['error']];
        }
        $problems = array_values(array_unique(array_merge($built['file_problems'], $this->problems($built['draft']))));
        $wasApproved = $row->approved_by !== null || (string) $row->state === 'approved';
        $state = match ((string) $row->state) {
            'approved', 'waiting' => 'waiting',
            default => 'draft',
        };
        $done = DB::table(self::TABLE)->where('id', $row->id)->whereIn('state', self::OPEN)->update($built['columns'] + [
            'state' => $state, 'problems' => json_encode($problems), 'changed_by' => (string) $user->getKey(),
            'approved_by' => null, 'approved_at' => null, 'approved_hash' => null,
            'attempts' => 0, 'next_attempt_at' => null, 'lease_until' => null, 'failure' => null, 'updated_at' => now(),
        ]);
        if ($done === 0) {
            return ['ok' => false, 'status' => 422, 'message' => __('The post started to send while you changed it. Look at it again.')];
        }
        $this->event((string) $row->id, (string) $user->getKey(), 'changed');
        if ($wasApproved) {
            $this->event((string) $row->id, (string) $user->getKey(), 'approval_removed', __('The post was changed after it was approved.'));
        }

        return ['ok' => true, 'post' => $this->show($user, (string) $row->id)];
    }

    /**
     * Asks for an approval: a draft waits for an officer of the organization, or for the person.
     *
     * @return array<string, mixed>
     */
    public function ask(User $user, string $id): array
    {
        $row = $this->find($id);
        if ($row === null || ! $this->mayDraft($user, (string) $row->owner_type, (string) $row->owner_id)) {
            return ['ok' => false, 'status' => 404, 'message' => __(self::NOT_FOUND)];
        }
        if ((string) $row->state !== 'draft') {
            return ['ok' => false, 'status' => 422, 'message' => __('Only a draft can be sent for approval.')];
        }
        $problems = $this->problems(PostDraft::fromRow($row));
        if ($problems !== []) {
            $this->keepProblems((string) $row->id, $problems);

            return ['ok' => false, 'status' => 422, 'message' => __('Fix the problems first.'), 'problems' => $problems];
        }
        DB::table(self::TABLE)->where('id', $row->id)->where('state', 'draft')->update(['state' => 'waiting', 'problems' => json_encode([]), 'updated_at' => now()]);
        $this->event((string) $row->id, (string) $user->getKey(), 'asked');

        return ['ok' => true, 'post' => $this->show($user, (string) $row->id)];
    }

    /**
     * Approves one post. Only the person, or an officer of the organization, approves. A post with a
     * problem cannot be approved, and every problem is named. $seen is the destination the person read on the
     * page: when the account sends the post to another place now, nothing is approved.
     *
     * @return array<string, mixed>
     */
    public function approve(User $user, string $id, ?string $seen = null): array
    {
        $row = $this->find($id);
        if ($row === null || ! $this->mayDraft($user, (string) $row->owner_type, (string) $row->owner_id)
            && ! $this->mayApprove($user, (string) $row->owner_type, (string) $row->owner_id)) {
            return ['ok' => false, 'status' => 404, 'message' => __(self::NOT_FOUND)];
        }
        if (! $this->mayApprove($user, (string) $row->owner_type, (string) $row->owner_id)) {
            return ['ok' => false, 'status' => 403, 'message' => __('Only an officer of the organization approves its posts.')];
        }
        if (! in_array((string) $row->state, ['draft', 'waiting', 'failed'], true)) {
            return ['ok' => false, 'status' => 422, 'message' => __('This post cannot be approved in its present state.')];
        }
        $draft = PostDraft::fromRow($row);
        $account = $this->accounts->find($draft->ownerType, $draft->ownerId, $draft->accountKind, $draft->accountRef);
        if ($seen !== null && $account !== null && $seen !== PostDestinations::say($account, $draft->fields)) {
            return ['ok' => false, 'status' => 422, 'message' => __('The place this post goes to changed. Read it again, then approve.')];
        }
        $problems = $this->problems($draft);
        if ($problems !== []) {
            $this->keepProblems((string) $row->id, $problems);

            return ['ok' => false, 'status' => 422, 'message' => __('This post cannot be approved until its problems are fixed.'), 'problems' => $problems];
        }
        $done = DB::table(self::TABLE)->where('id', $row->id)->whereIn('state', ['draft', 'waiting', 'failed'])->where('updated_at', $row->updated_at)->update([
            'state' => 'approved', 'problems' => json_encode([]), 'approved_by' => (string) $user->getKey(), 'approved_at' => now(),
            'approved_hash' => PostAccounts::approvalHash($draft, $account), 'attempts' => 0, 'next_attempt_at' => null, 'lease_until' => null, 'failure' => null, 'updated_at' => now(),
        ]);
        if ($done === 0) {
            return ['ok' => false, 'status' => 422, 'message' => __('The post changed while you approved it. Look at it again.')];
        }
        $this->event((string) $row->id, (string) $user->getKey(), 'approved');

        return ['ok' => true, 'post' => $this->show($user, (string) $row->id)];
    }

    /**
     * Cancels a post that has not gone. The writer or an approver cancels.
     *
     * @return array<string, mixed>
     */
    public function cancel(User $user, string $id): array
    {
        $row = $this->find($id);
        if ($row === null || ! $this->mayDraft($user, (string) $row->owner_type, (string) $row->owner_id)) {
            return ['ok' => false, 'status' => 404, 'message' => __(self::NOT_FOUND)];
        }
        $done = DB::table(self::TABLE)->where('id', $row->id)->whereIn('state', self::OPEN)->update([
            'state' => 'cancelled', 'cancelled_at' => now(), 'approved_by' => null, 'approved_at' => null, 'approved_hash' => null,
            'lease_until' => null, 'updated_at' => now(),
        ]);
        if ($done === 0) {
            return ['ok' => false, 'status' => 422, 'message' => __('A post that is sending, sent or cancelled cannot be cancelled.')];
        }
        $this->event((string) $row->id, (string) $user->getKey(), 'cancelled');

        return ['ok' => true, 'post' => $this->show($user, (string) $row->id)];
    }

    // ── Shared with the sender ───────────────────────────────────────────────────────────────

    /** The post while it is not deleted, or null. */
    public function find(string $id): ?object
    {
        if (! $this->ready() || ! Str::isUuid($id)) {
            return null;
        }

        return DB::table(self::TABLE)->where('id', $id)->whereNull('deleted_at')->first();
    }

    /** Writes one line of what happened to a post. The note never holds a key, a token or an account name. */
    public function event(string $postId, ?string $actorId, string $act, ?string $note = null): void
    {
        if (! $this->ready()) {
            return;
        }
        DB::table(self::EVENTS)->insert([
            'id' => (string) Str::uuid(), 'post_id' => $postId, 'actor_id' => $actorId, 'act' => mb_substr($act, 0, 24),
            'note' => $note !== null ? mb_substr($note, 0, 500) : null, 'created_at' => now(),
        ]);
    }

    /** How many times the node tries one approved post. */
    public static function maxAttempts(): int
    {
        return max(1, (int) config('outside_posts.max_attempts', 3));
    }

    // ── Inside ───────────────────────────────────────────────────────────────────────────────

    /**
     * The columns and the draft from what the page sent. A value the page did not send keeps the
     * value of $row.
     *
     * @param  array<string, mixed>  $input
     * @return array{columns: array<string, mixed>, draft: PostDraft, file_problems: list<string>}|array{error: string}
     */
    private function build(string $ownerType, string $ownerId, array $input, ?object $row): array
    {
        $old = $row !== null ? PostDraft::fromRow($row) : null;
        $kind = array_key_exists('account_kind', $input) ? ($input['account_kind'] !== null ? (string) $input['account_kind'] : null) : $old?->accountKind;
        $ref = array_key_exists('account_ref', $input) ? ($input['account_ref'] !== null ? (string) $input['account_ref'] : null) : $old?->accountRef;
        if ($kind !== null && ! in_array($kind, ['connection', 'credential', PostAccounts::ORG_ACCOUNT], true)) { // lane post-org-join: organization accounts
            return ['error' => __('That account was not understood.')];
        }
        if ($ref !== null && mb_strlen($ref) > 64) {
            return ['error' => __('That account was not understood.')];
        }
        $account = $this->accounts->find($ownerType, $ownerId, $kind, $ref);
        $platform = $account['platform'] ?? (array_key_exists('platform', $input) ? (string) $input['platform'] : ($old?->platform ?? ''));
        if (! preg_match('/^[a-z][a-z0-9_]{0,23}$/', $platform) || $this->rules->for($platform) === null) {
            return ['error' => __('Choose a platform this box knows.')];
        }
        $body = array_key_exists('body', $input) ? (string) ($input['body'] ?? '') : ($old?->text ?? '');
        if (mb_strlen($body) > 100000) {
            return ['error' => __('The text is too long to keep.')];
        }
        $fields = $old?->fields ?? [];
        if (array_key_exists('fields', $input)) {
            $fields = [];
            foreach ((array) ($input['fields'] ?? []) as $k => $v) {
                if (is_string($k) && preg_match('/^[a-z][a-z0-9_]{0,31}$/', $k) && (is_scalar($v) || $v === null)) {
                    $fields[$k] = mb_substr(trim((string) $v), 0, 2000);
                }
            }
            $fields = array_slice($fields, 0, 20, true);
        }
        $files = $old?->attachments ?? [];
        $fileProblems = [];
        if (array_key_exists('attachments', $input)) {
            $got = $this->files->fromInput($ownerType, $ownerId, array_values((array) ($input['attachments'] ?? [])));
            $files = $got['files'];
            $fileProblems = $got['problems'];
        }
        $publishAt = array_key_exists('publish_at', $input) ? PostDraft::time($input['publish_at']) : $old?->publishAt;
        if (array_key_exists('publish_at', $input) && $input['publish_at'] !== null && $input['publish_at'] !== '' && $publishAt === null) {
            return ['error' => __('The publish time was not understood.')];
        }
        $draft = new PostDraft($row !== null ? (string) $row->id : null, $ownerType, $ownerId, $platform, $body, $fields, $files, $publishAt, $kind, $ref);

        return [
            'columns' => [
                'platform' => $platform, 'account_kind' => $kind, 'account_ref' => $ref, 'body' => $body,
                'fields' => json_encode((object) $fields), 'attachments' => json_encode($files),
                'publish_at' => $publishAt !== null ? CarbonImmutable::parse($publishAt) : null,
            ],
            'draft' => $draft,
            'file_problems' => $fileProblems,
        ];
    }

    private function keepProblems(string $id, array $problems): void
    {
        DB::table(self::TABLE)->where('id', $id)->update(['problems' => json_encode(array_values($problems))]);
    }

    /** @return array<string, string> the names of a few people, by id. Read by primary key only. */
    private function names(array $ids): array
    {
        $ids = array_values(array_filter($ids, fn ($v) => Str::isUuid((string) $v)));
        if ($ids === []) {
            return [];
        }
        $out = [];
        // A node may have no display_name column, so the whole row of each of these few people is read.
        foreach (DB::table('users')->whereIn('id', array_slice($ids, 0, self::LIMIT))->get() as $u) {
            $out[(string) $u->id] = (string) ($u->display_name ?? $u->name ?? '');
        }

        return $out;
    }

    private function parse(?string $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (\Throwable) {
            return null;
        }
    }
}
