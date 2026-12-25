<?php

namespace App\Services\Account;

use App\Services\Payments\Providers\PaymentProviders;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Lane account-close-export (W-0651): removes a closed account's private rows after the waiting period.
 *
 * Only the person's private rows are removed: their notes, contacts, calendars, tasks, mail,
 * routines, labels, timers, assistant history, keys, connections, the answers of their guided flows
 * and first start, and their export archives. A row
 * the person shared with a household that still exists stays with the household. A household of one
 * that closed with the account has its rows removed here, after the same waiting period.
 *
 * Never removed: the person's public acts (filings, public votes, posts, the audit log), the
 * conversations other people are in, and the account row with the person's name, which the public
 * record names.
 *
 * The work is bounded and resumable. Rows go in batches by id, each batch commits, and the table
 * reached is stored on the closure row. A stopped run continues there.
 */
class AccountPurge
{
    /** The column that names the person in a table of the plan, when it is not user_id. */
    private const OWNER_COLUMNS = ['labels' => 'owner_id', 'follower_sources' => 'owner_id',
        'assistants' => 'owner_id', 'assistant_session_memories' => 'owner_id', 'assistant_conversation_people' => 'person_id',
        'outside_archive_media' => 'owner_id', 'outside_archive_posts' => 'owner_id', 'outside_archive_files' => 'owner_id',
        'outside_archive_accounts' => 'owner_id', 'outside_archive_reposts' => 'owner_id',
        'outside_ad_campaigns' => 'owner_id', 'outside_post_figures' => 'owner_id',
        'outside_money_transactions' => 'money_account_id', 'outside_money_accounts' => 'owner_id', 'outside_money_approvals' => 'account_id', 'outside_money_reads' => 'account_id', 'payment_accounts' => 'owner_id'];

    public function __construct(private readonly DataExport $exports) {}

    public function ready(): bool
    {
        return Schema::hasTable('account_closures');
    }

    /**
     * Removes the private rows of closed accounts whose waiting period ended, until the time is up.
     *
     * @param  callable(string): void|null  $progress  a line for each table finished
     * @return array{accounts: int, rows: int, finished: int}
     */
    public function work(float $seconds = 30.0, ?callable $progress = null): array
    {
        $out = ['accounts' => 0, 'rows' => 0, 'finished' => 0];
        if (! $this->ready()) {
            return $out;
        }
        $until = microtime(true) + max(1.0, $seconds);
        $due = DB::table('account_closures')->whereNull('purged_at')->whereNull('reopened_at')->where('purge_after', '<=', now())
            ->orderBy('purge_after')->limit(50)->get();
        foreach ($due as $closure) {
            if (microtime(true) >= $until) {
                break;
            }
            $out['accounts']++;
            [$rows, $finished] = $this->purgeOne($closure, $until, $progress);
            $out['rows'] += $rows;
            $out['finished'] += $finished ? 1 : 0;
        }

        return $out;
    }

    /**
     * The tables of private rows, in an order that removes children before parents.
     * Each entry: table, then a filter that selects the person's private rows in it.
     *
     * @return list<array{0: string, 1: callable(Builder, string, list<string>): void}>
     */
    private function plan(): array
    {
        $own = fn (Builder $q, string $uid) => $q->where('user_id', $uid);
        // A run the person holds. A run the box holds ('box') stays, even when the person finished it.
        $run = fn (Builder $q, string $uid) => $q->where('user_id', $uid)->where('holder', 'person:'.$uid);
        // W-1117: rows with the owner on them, and rows of the owner's money connections.
        $mine = fn (Builder $q, string $uid) => $q->where('owner_type', 'user')->where('owner_id', $uid);
        $read = fn (Builder $q, string $uid) => $q->whereIn('account_id', fn ($s) => $s->from('payment_accounts')->select('id')->where('owner_type', 'user')->where('owner_id', $uid));
        // A row with a household stays while that household exists.
        $private = function (Builder $q, string $uid, array $dead, string $table) {
            $q->where('user_id', $uid);
            if (Schema::hasColumn($table, 'household_id')) {
                $q->where(fn ($w) => $w->whereNull('household_id')->orWhereIn('household_id', $dead === [] ? ['00000000-0000-0000-0000-000000000000'] : $dead));
            }
        };

        // W-1113: the conversations of the assistants of a closed household. They name no person.
        $shared = fn (Builder $q, array $dead) => $q->whereNull('user_id')->whereIn('assistant_id', fn ($s) => $s->from('assistants')->select('id')->where('owner_kind', 'household')->whereIn('owner_id', $dead));

        // W-1113: the person's own rows, and the rows of others on a seat that goes with the person.
        $seated = fn (Builder $q, string $uid) => $q->where(fn ($w) => $w->where('user_id', $uid)->orWhereIn('room_assistant_id', fn ($s) => $s->from('room_assistants')->select('id')->where('user_id', $uid)));

        $held = fn (Builder $q, string $uid) => $q->where('owner_type', 'user')->where('owner_id', $uid);

        return [
            ['personal_notes', $private],
            ['personal_events', function (Builder $q, string $uid, array $dead) use ($private) {
                $q->where('user_id', $uid)->whereIn('calendar_id', function ($s) use ($uid, $dead, $private) {
                    $s->from('personal_calendars')->select('id');
                    $private($s, $uid, $dead, 'personal_calendars');
                });
            }],
            ['personal_calendars', $private],
            ['availability_rules', $own],
            ['personal_tasks', function (Builder $q, string $uid, array $dead) use ($private) {
                $q->where('user_id', $uid)->where(fn ($w) => $w->whereNull('project_id')->orWhereIn('project_id', function ($s) use ($uid, $dead, $private) {
                    $s->from('task_projects')->select('id');
                    $private($s, $uid, $dead, 'task_projects');
                }));
            }],
            ['task_projects', $private],
            ['crm_notes', $own],
            ['crm_followups', $own],
            ['crm_contacts', $private],
            ['mail_messages', $own],
            ['mail_drafts', $own],
            ['connected_mailboxes', $own],
            ['routine_runs', $own],
            ['routines', function (Builder $q, string $uid) {
                $q->where('user_id', $uid);
                if (Schema::hasColumn('routines', 'owner_kind')) {
                    $q->where('owner_kind', 'person');
                }
            }],
            ['labels', fn (Builder $q, string $uid) => $q->where('owner_type', 'user')->where('owner_id', $uid)],
            ['person_timers', $own],
            ['timer_settings', $own],
            // W-1113: what the person said in a conversation of a shared assistant belongs to that owner and stays, as its other records do.
            ['assistant_messages', fn (Builder $q, string $uid) => $q->where('user_id', $uid)->whereIn('conversation_id', fn ($s) => $s->from('assistant_conversations')->select('id')->where('user_id', $uid))],
            ['assistant_questions', $own],
            ['assistant_conversations', $own],
            ['assistant_memories', $own],
            ['assistant_memory_settings', $own],
            ['media_library_items', $own],
            ['user_integrations', $own],
            ['follower_sources', fn (Builder $q, string $uid) => $q->where('owner_type', 'user')->where('owner_id', $uid)], // the numbers go with it
            ['user_secrets', function (Builder $q, string $uid) {
                $q->where('user_id', $uid);
                if (Schema::hasColumn('user_secrets', 'owner_id')) {
                    // A credential the person holds for an organization or a household stays with that owner.
                    $q->where('owner_type', 'user')->where('owner_id', $uid);
                }
            }],
            ['api_keys', $own],
            ['user_passkeys', $own],
            ['user_identities', $own],
            ['user_two_factor', $own],
            ['device_pairings', $own],
            ['user_sessions', $own],
            ['web_push_subscriptions', $own],
            ['notification_settings', $own],
            ['household_files', $private],
            // The answers of the person's guided flows and first start. The box's own run stays.
            ['flow_runs', $run],
            // W-1103: the account picture. New entries go at the end: a stopped run keeps its place by number.
            ['account_pictures', $own],
            // W-1113: the person's own assistants. One of a household, an organization or a community stays with that owner.
            // The assistants of a household that closed go with the person's rows, and their conversations and memories before them.
            ['assistant_messages', fn (Builder $q, string $uid, array $dead) => $q->whereIn('conversation_id', fn ($s) => $shared($s->from('assistant_conversations')->select('id'), $dead))],
            ['assistant_conversations', fn (Builder $q, string $uid, array $dead) => $shared($q, $dead)],
            ['assistant_session_memories', fn (Builder $q, string $uid, array $dead) => $q->where(fn ($w) => $w->where('owner_type', 'user')->where('owner_id', $uid))
                ->orWhere(fn ($w) => $w->where('owner_type', 'household')->whereIn('owner_id', $dead))],
            ['assistant_conversation_people', fn (Builder $q, string $uid) => $q->where('person_id', $uid)],
            ['assistants', fn (Builder $q, string $uid, array $dead) => $q->where(fn ($w) => $w->where('owner_kind', 'person')->where('owner_id', $uid))
                ->orWhere(fn ($w) => $w->where('owner_kind', 'household')->whereIn('owner_id', $dead))],
            ['assistant_marks', $own], // what the person pinned or put away in their own list
            // W-1113: the assistants the person put into rooms, and what the person answered and asked there. Each row holds ids and times.
            ['room_assistant_agreements', $seated],
            ['room_assistant_turns', $seated],
            ['room_assistants', $own],
            // W-1114: the archive of own posts from other platforms. The files on the disk go with each row.
            ['outside_archive_media', $held],
            ['outside_archive_posts', $held],
            ['outside_archive_files', $held],
            ['import_items', fn (Builder $q, string $uid) => $q->where('user_id', $uid)->where('kind', 'archive')],
            ['outside_archive_accounts', $held],
            ['outside_archive_reposts', $held],
            ['outside_ad_campaigns', $held],
            ['outside_post_figures', $held],
            // W-1114: the Discord account a member linked, and the groups and rooms of organizations.
            ['org_discord_members', $own],
            ['org_group_members', $own],
            ['org_room_leaves', $own],
            // W-1116: how the person showed on the map.
            ['map_choices', $own],
            // W-1117: what the box read from the person's banks and exchanges, and the connections it read them with.
            ['outside_money_transactions', fn (Builder $q, string $uid) => $q->whereIn('money_account_id', fn ($s) => $s->from('outside_money_accounts')->select('id')->where('owner_type', 'user')->where('owner_id', $uid))],
            ['outside_money_accounts', $mine],
            ['outside_money_approvals', $read],
            ['outside_money_reads', $read],
            ['payment_accounts', fn (Builder $q, string $uid) => $mine($q, $uid)->whereIn('provider', PaymentProviders::ids(PaymentProviders::READ))],
        ];
    }

    /** @return array{0: int, 1: bool} rows removed, and whether the account is finished */
    private function purgeOne(object $closure, float $until, ?callable $progress): array
    {
        $uid = (string) $closure->user_id;
        $state = json_decode((string) $closure->purge_state, true) ?: ['t' => 0, 'rows' => 0];
        \App\Services\Ads\AdCampaigns::ownerClosed($uid); // W-1114: an ad stops while its sign-in still stands
        $plan = $this->plan();
        $dead = $this->deadHouseholds($uid);
        $batch = max(1, (int) config('account.close.purge_batch', 500));
        $removed = 0;
        while ((int) $state['t'] < count($plan)) {
            [$table, $filter] = $plan[(int) $state['t']];
            if (Schema::hasTable($table) && Schema::hasColumn($table, self::OWNER_COLUMNS[$table] ?? 'user_id')) {
                do {
                    if (microtime(true) >= $until) {
                        $this->saveState((string) $closure->id, $state);

                        return [$removed, false];
                    }
                    $q = DB::table($table);
                    $filter($q, $uid, $dead, $table);
                    if (Schema::hasColumn($table, 'id')) {
                        $ids = $q->orderBy('id')->limit($batch)->pluck('id')->all();
                        if ($table === 'household_files' && $ids !== []) {
                            $this->dropHouseholdFiles($ids);
                        }
                        if (str_starts_with($table, 'outside_archive_') && $ids !== []) {
                            $this->dropArchiveFiles($table, $ids);
                        }
                        $n = $ids === [] ? 0 : DB::table($table)->whereIn('id', $ids)->delete();
                    } else {
                        // A settings table keyed by the person holds one row for the person.
                        if ($table === 'account_pictures') {
                            rescue(fn () => Storage::disk((string) config('posts.files.disk', 'local'))->delete('account-pictures/'.$uid), null, false);
                        }
                        $n = $q->delete();
                        $ids = [];
                    }
                    $removed += $n;
                    $state['rows'] = (int) $state['rows'] + $n;
                } while (count($ids) === $batch);
            }
            $state['t'] = (int) $state['t'] + 1;
            $this->saveState((string) $closure->id, $state);
            $progress && $progress(sprintf('%s: %s done, %d rows removed so far', $uid, $table, (int) $state['rows']));
        }

        $this->exports->removeAll($uid);
        \App\Services\OpenSocial\OpenSocial::ownerClosed($uid); // W-1114: the outside servers are told to delete the open profile.
        // The account row stays, with the name the public record shows. It can never sign in again.
        DB::table('users')->where('id', $uid)->update(['password' => Hash::make(Str::random(40)), 'remember_token' => Str::random(60), 'updated_at' => now()]);
        DB::table('account_closures')->where('id', $closure->id)->update(['purged_at' => now(), 'updated_at' => now()]);

        return [$removed, true];
    }

    /** Households the person was in that closed. Their rows are removed with the person's. */
    private function deadHouseholds(string $uid): array
    {
        if (! Schema::hasTable('households') || ! Schema::hasTable('household_members')) {
            return [];
        }

        return DB::table('households')->whereNotNull('deleted_at')
            ->whereIn('id', DB::table('household_members')->where('user_id', $uid)->select('household_id'))
            ->limit(500)->pluck('id')->map(fn ($v) => (string) $v)->all();
    }

    private function dropHouseholdFiles(array $ids): void
    {
        $disk = (string) config('household.files.disk', 'local');
        foreach (DB::table('household_files')->whereIn('id', $ids)->pluck('path') as $path) {
            rescue(fn () => Storage::disk($disk)->delete((string) $path), null, false);
        }
    }

    /** W-1114: the kept files of an archive, and the export files that were not read to the end. */
    private function dropArchiveFiles(string $table, array $ids): void
    {
        if ($table === 'outside_archive_media') {
            foreach (DB::table($table)->whereIn('id', $ids)->whereNotNull('path')->pluck('path') as $path) {
                @unlink(\App\Services\OutsideArchive\OutsideArchive::full((string) $path));
            }
        } elseif ($table === 'outside_archive_files') {
            foreach (DB::table($table)->whereIn('id', $ids)->where('origin', 'upload')->get(['id', 'origin', 'path']) as $row) {
                @unlink(\App\Services\OutsideArchive\ArchiveFiles::pathOf($row));
            }
        }
    }

    private function saveState(string $id, array $state): void
    {
        DB::table('account_closures')->where('id', $id)->update(['purge_state' => json_encode($state), 'updated_at' => now()]);
    }
}
