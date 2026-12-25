<?php

namespace App\Services\Publishing;

use App\Jobs\Publishing\SendOutsidePostJob;
use App\Models\User;
use App\Services\Media\Board\ContentBoardFeed;
use App\Support\ReaderLanguage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Lane post-queue (W-0642). Sends the approved posts whose time has come.
 *
 * due() runs every minute from the scheduler. It hands each approved post whose time has come to
 * its own queued job (SendOutsidePostJob), at most "per_tick" posts in one minute. sendOne() is the
 * work of that job. Each post is one bounded piece of work: one claim, one call to the platform, one
 * result written.
 *
 * NOTHING GOES OUT WITHOUT AN APPROVAL, and this is enforced here, not only on the page. sendOne()
 * sends only when ALL of these hold at the moment of sending:
 *   - the post is in the state "approved" and its time has come;
 *   - it carries an approval: who and when;
 *   - what is approved is what is there: the hash of the post matches the hash kept at approval;
 *   - the person who approved may still approve for the owner;
 *   - the check of the platform's rules finds no problem;
 *   - the files are still in the owner's media folder;
 *   - the account opens through the credential rail for the person who approved. An organization
 *     account opens through OrgAccounts::key in the approver's name, for "post" (and "upload" when the
 *     post carries files); its use log keeps each send.
 * A post that changed after approval goes back to "waiting" with no approval. A post whose approver may
 * no longer approve, or may no longer use the organization's account, fails and loses its approval.
 *
 * A send that fails with a sentence that allows a retry is tried again later, up to "max_attempts"
 * tries in all. Then the post stops in the state "failed" with a plain sentence. A send that stopped
 * with no answer (the worker was killed) is not tried again by itself, because the platform may
 * have taken it: the post stops as "failed" and says to look on the platform first.
 */
class PostSender
{
    public function __construct(
        private readonly OutsidePosts $posts,
        private readonly PlatformAdapters $adapters,
        private readonly PostAccounts $accounts,
        private readonly PostFiles $files,
    ) {}

    /** The scheduler's work: stops stale sends, then hands the due posts to the queue. Returns the count handed. */
    public function due(): int
    {
        if (! $this->posts->ready()) {
            return 0;
        }
        $this->stopStale();
        $now = now();
        $ids = DB::table(OutsidePosts::TABLE)->where('state', 'approved')->where('publish_at', '<=', $now)->whereNull('deleted_at')->whereNotNull('approved_by')
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', $now))
            ->where(fn ($q) => $q->whereNull('lease_until')->orWhere('lease_until', '<', $now))
            ->orderBy('publish_at')->limit(self::perTick())->pluck('id');
        $handed = 0;
        foreach ($ids as $id) {
            // The lease keeps the next minute from handing the same post again while its job waits in the queue.
            $took = DB::table(OutsidePosts::TABLE)->where('id', $id)->where('state', 'approved')
                ->where(fn ($q) => $q->whereNull('lease_until')->orWhere('lease_until', '<', $now))
                ->update(['lease_until' => $now->copy()->addSeconds(self::sendSeconds())]);
            if ($took === 1) {
                SendOutsidePostJob::dispatch((string) $id);
                $handed++;
            }
        }

        return $handed;
    }

    /**
     * Sends one post when every condition holds. Returns the state the post is in afterwards, or
     * "skipped" when the post was not ready to send.
     */
    public function sendOne(string $id): string
    {
        $now = now();
        // The claim: only an approved post whose time has come moves to "sending", and only once.
        $claimed = DB::table(OutsidePosts::TABLE)->where('id', $id)->where('state', 'approved')->whereNull('deleted_at')
            ->whereNotNull('approved_by')->whereNotNull('approved_at')->whereNotNull('approved_hash')
            ->where('publish_at', '<=', $now)
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', $now))
            ->update(['state' => 'sending', 'attempts' => DB::raw('attempts + 1'), 'lease_until' => $now->copy()->addSeconds(self::sendSeconds()), 'updated_at' => $now]);
        if ($claimed !== 1) {
            return 'skipped';
        }
        $row = $this->posts->find($id);
        if ($row === null) {
            return 'skipped';
        }

        // Lane reader-language: a queue worker sends the post. A reason it was not sent is in the language of the person who approved it.
        return ReaderLanguage::as((string) $row->approved_by, fn () => $this->sendClaimed($id, $row));
    }

    /** The post is claimed: every condition is checked again, then it goes to the platform. */
    private function sendClaimed(string $id, object $row): string
    {
        $draft = PostDraft::fromRow($row);
        $approverId = (string) $row->approved_by;

        // The approval must still match the post, and the approver must still be allowed.
        $approver = User::query()->find($approverId);
        $account = $this->accounts->find($draft->ownerType, $draft->ownerId, $draft->accountKind, $draft->accountRef);
        // An approval from before the place was part of it holds the post alone.
        if (! hash_equals((string) $row->approved_hash, PostAccounts::approvalHash($draft, $account)) && ! hash_equals((string) $row->approved_hash, $draft->hash())) {
            return $this->removeApproval($row, $account === null ? __('The account of this post is no longer connected.') : __('The post, or the place it goes to, changed after it was approved. It needs a new approval.'));
        }
        if ($approver === null || ! $this->posts->mayApprove($approver, (string) $row->owner_type, (string) $row->owner_id)) {
            // Lane post-org-join: the send fails, the approval goes, and nothing is tried again until someone approves again.
            return $this->failWithoutApproval($row, __('The person who approved this post is no longer allowed to approve for its owner, so nothing was sent. It needs a new approval.'));
        }

        // The rules, again, just before it goes.
        $problems = $this->posts->problems($draft);
        if ($problems !== []) {
            DB::table(OutsidePosts::TABLE)->where('id', $id)->update(['problems' => json_encode($problems)]);

            return $this->fail($row, __('The check found problems, so nothing was sent: :problems', ['problems' => implode(' ', $problems)]), false);
        }
        foreach ($draft->attachments as $file) {
            if ($this->files->fullPath($draft->ownerType, $draft->ownerId, $file) === null) {
                return $this->fail($row, __('The file :name is no longer in the media folder of the owner, so nothing was sent.', ['name' => $file['name'] ?? '']), false);
            }
        }
        $adapter = $this->adapters->for($draft->platform);
        if ($adapter === null) {
            $name = app(PlatformRules::class)->name($draft->platform);

            return $this->fail($row, __('This box cannot send to :name yet. A sender for :name must be added first.', ['name' => $name]), false);
        }
        $credential = $this->accounts->open($row, $approverId);
        if (is_string($credential)) {
            // Lane post-org-join: an approver who may no longer use the organization's account loses the approval too.
            return in_array($credential, [__(PostAccounts::APPROVER_GONE), __(PostAccounts::APPROVER_LEFT)], true)
                ? $this->failWithoutApproval($row, $credential) : $this->fail($row, $credential, false);
        }

        try {
            $result = $adapter->send($draft, $credential);
        } catch (\Throwable $e) {
            // The message of the error may hold an address or a token, so only its class is written.
            Log::warning('An outside post could not be sent.', ['post' => $id, 'platform' => $draft->platform, 'error' => get_class($e)]);
            $result = PostResult::failed(__('The platform did not answer.'));
        }
        if (! $result->sent) {
            return $this->fail($row, (string) $result->failure, $result->retry);
        }

        DB::table(OutsidePosts::TABLE)->where('id', $id)->where('state', 'sending')->update([
            'state' => 'sent', 'outside_id' => $result->outsideId, 'outside_url' => $result->url, 'sent_at' => now(),
            'failure' => null, 'lease_until' => null, 'next_attempt_at' => null, 'updated_at' => now(),
        ]);
        $this->posts->event($id, $approverId, 'sent');
        $this->markPublished($draft);

        return 'sent';
    }

    /**
     * A send that stopped with no answer: the worker was killed or the job was lost. The platform may
     * have taken the post, so it is not tried again by itself.
     */
    public function stopStale(): int
    {
        $rows = DB::table(OutsidePosts::TABLE)->where('state', 'sending')->where('lease_until', '<', now())->limit(100)->pluck('approved_by', 'id');
        $n = 0;
        foreach ($rows as $id => $approvedBy) {
            [$failure, $line] = ReaderLanguage::as($approvedBy, fn () => [__('The send stopped before the platform answered. Look on the platform before you approve it again.'),
                __('The send stopped before the platform answered.')]);
            $n += DB::table(OutsidePosts::TABLE)->where('id', $id)->where('state', 'sending')->where('lease_until', '<', now())->update([
                'state' => 'failed', 'lease_until' => null, 'updated_at' => now(), 'failure' => $failure,
            ]);
            $this->posts->event((string) $id, null, 'failed', $line);
        }

        return $n;
    }

    /** The most posts handed to the queue in one minute. Env OUTSIDE_POSTS_PER_TICK. */
    public static function perTick(): int
    {
        return max(1, (int) config('outside_posts.per_tick', 25));
    }

    /** How long one send may take before it counts as stopped. Env OUTSIDE_POSTS_SEND_SECONDS. */
    public static function sendSeconds(): int
    {
        return max(960, (int) config('outside_posts.send_seconds', 960));
    }

    /** The post goes back to "waiting" with no approval. Nothing was sent. */
    private function removeApproval(object $row, string $sentence): string
    {
        DB::table(OutsidePosts::TABLE)->where('id', $row->id)->where('state', 'sending')->update([
            'state' => 'waiting', 'approved_by' => null, 'approved_at' => null, 'approved_hash' => null,
            'attempts' => 0, 'lease_until' => null, 'next_attempt_at' => null, 'failure' => $sentence, 'updated_at' => now(),
        ]);
        $this->posts->event((string) $row->id, null, 'approval_removed', $sentence);

        return 'waiting';
    }

    /**
     * Lane post-org-join. The send fails and the approval is removed: the post stops in the state "failed"
     * with a plain sentence, and it is not tried again until a person who may approve it approves it again.
     */
    private function failWithoutApproval(object $row, string $sentence): string
    {
        $sentence = mb_substr($sentence, 0, 400);
        DB::table(OutsidePosts::TABLE)->where('id', $row->id)->where('state', 'sending')->update([
            'state' => 'failed', 'approved_by' => null, 'approved_at' => null, 'approved_hash' => null,
            'lease_until' => null, 'next_attempt_at' => null, 'failure' => $sentence, 'updated_at' => now(),
        ]);
        $this->posts->event((string) $row->id, null, 'failed', $sentence);

        return 'failed';
    }

    /** One failed try. With a retry and tries left, the post waits for the next try. Otherwise it stops. */
    private function fail(object $row, string $sentence, bool $retry): string
    {
        $attempts = (int) (DB::table(OutsidePosts::TABLE)->where('id', $row->id)->value('attempts') ?? 1);
        $most = OutsidePosts::maxAttempts();
        $sentence = mb_substr($sentence, 0, 400);
        if ($retry && $attempts < $most) {
            $wait = max(1, (int) config('outside_posts.retry_minutes', 5)) * $attempts;
            DB::table(OutsidePosts::TABLE)->where('id', $row->id)->where('state', 'sending')->update([
                'state' => 'approved', 'lease_until' => null, 'next_attempt_at' => now()->addMinutes($wait),
                'failure' => trans_choice('{1} Try :attempts of :most did not work: :sentence The box tries again in :wait minute.|[2,*] Try :attempts of :most did not work: :sentence The box tries again in :wait minutes.', (int) $wait, ['attempts' => $attempts, 'most' => $most, 'sentence' => $sentence, 'wait' => $wait]), 'updated_at' => now(),
            ]);
            $this->posts->event((string) $row->id, null, 'retry', $sentence);

            return 'approved';
        }
        DB::table(OutsidePosts::TABLE)->where('id', $row->id)->where('state', 'sending')->update([
            'state' => 'failed', 'lease_until' => null, 'next_attempt_at' => null,
            'failure' => $retry ? __('The post did not go after :attempts tries: :sentence', ['attempts' => $attempts, 'sentence' => $sentence]) : $sentence, 'updated_at' => now(),
        ]);
        $this->posts->event((string) $row->id, null, 'failed', $sentence);

        return 'failed';
    }

    /** A content project whose item went out gets its published mark, and the open content boards load again. */
    private function markPublished(PostDraft $draft): void
    {
        $projects = array_values(array_unique(array_filter(array_map(fn (array $f) => $f['project_id'] ?? null, $draft->attachments))));
        if ($projects === [] || ! Schema::hasTable('media_projects') || ! Schema::hasColumn('media_projects', 'published_at')) {
            return;
        }
        foreach ($projects as $pid) {
            $done = DB::table('media_projects')->where('id', (string) $pid)->whereNull('published_at')->update(['published_at' => now(), 'updated_at' => now()]);
            if ($done > 0) {
                try {
                    app(ContentBoardFeed::class)->touched((string) $pid);
                } catch (\Throwable) {
                    // The board is a view. The mark is the record.
                }
            }
        }
    }
}
