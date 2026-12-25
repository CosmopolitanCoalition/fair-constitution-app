<?php

namespace App\Services\OpenSocial;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1114. Brings the messages of the open profiles to the servers of their followers.
 *
 * Three bounded steps, each saved as it goes, so a stopped run goes on from its place: a changed post
 * becomes a message, a message is spread over the followers in batches (one delivery for each server that
 * takes messages for all its people), and each delivery is tried until the server takes it or the waits
 * are used up. A server that does not answer is left alone for the rest of the run.
 */
class SocialSender
{
    private const BATCH = 200;

    public function __construct(private readonly SocialPosts $posts, private readonly SocialWire $wire) {}

    /** True while something is due. The scheduler asks this before it starts a run. */
    public static function waits(): bool
    {
        return Schema::hasTable('open_social_sends') && config('open_social.enabled', true)
            && (DB::table(SocialPosts::TABLE)->where('due_at', '<=', now())->exists() || DB::table('open_social_activities')->where('spread_at', '<=', now())->exists()
                || DB::table('open_social_sends')->where('next_at', '<=', now())->exists());
    }

    // ── Writing a message ────────────────────────────────────────────────────────────────────

    /** @param  bool  $past  also to the accounts that left: a delete goes to every server that may hold the post */
    public function toFollowers(object $profile, array $activity, bool $past = false): void
    {
        $this->keep($profile, $activity, ['past' => $past, 'spread_at' => now()]);
    }

    public function toOne(object $profile, string $inbox, array $activity): void
    {
        $id = $this->keep($profile, $activity, []);
        $this->queue($id, (string) $profile->id, [$inbox]);
    }

    private function keep(object $profile, array $activity, array $set): string
    {
        $id = (string) Str::uuid();
        DB::table('open_social_activities')->insert($set + [
            'id' => $id, 'profile_id' => $profile->id, 'kind' => $activity['type'], 'created_at' => now(),
            'body' => json_encode(['@context' => 'https://www.w3.org/ns/activitystreams', 'actor' => $profile->base.'/ap/profiles/'.$profile->id] + $activity, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);

        return $id;
    }

    /** @param  list<string>  $inboxes */
    private function queue(string $activityId, string $profileId, array $inboxes): void
    {
        DB::table('open_social_sends')->insertOrIgnore(array_map(fn ($inbox) => [
            'id' => (string) Str::uuid(), 'activity_id' => $activityId, 'profile_id' => $profileId, 'inbox' => $inbox, 'next_at' => now(), 'created_at' => now(),
        ], array_values(array_unique($inboxes))));
    }

    // ── One run ──────────────────────────────────────────────────────────────────────────────

    /** @return array{posts: int, spread: int, sent: int, failed: int} */
    public function run(float $seconds): array
    {
        $out = ['posts' => 0, 'spread' => 0, 'sent' => 0, 'failed' => 0];
        if (! Schema::hasTable('open_social_sends') || ! config('open_social.enabled', true)) {
            return $out;
        }
        $until = microtime(true) + $seconds;
        while (microtime(true) < $until && ($row = DB::table(SocialPosts::TABLE)->where('due_at', '<=', now())->orderBy('due_at')->first()) !== null) {
            // A change that comes while the post is looked at sets the time again and is not lost.
            DB::table(SocialPosts::TABLE)->where('id', $row->id)->update(['due_at' => null]);
            try {
                $this->posts->settle($row);
            } catch (\Throwable $e) {
                report($e);
                DB::table(SocialPosts::TABLE)->where('id', $row->id)->whereNull('due_at')->update(['due_at' => now()->addMinutes(10)]);
            }
            $out['posts']++;
        }
        while (microtime(true) < $until && ($a = DB::table('open_social_activities')->where('spread_at', '<=', now())->orderBy('spread_at')->first()) !== null) {
            $out['spread'] += $this->spread($a);
        }
        [$out['sent'], $out['failed']] = $this->deliver($until);

        return $out;
    }

    /** One batch of the followers of one message. */
    private function spread(object $a): int
    {
        $rows = DB::table('open_social_followers')->where('profile_id', $a->profile_id)->whereIn('state', $a->past ? ['on', 'left'] : ['on'])
            ->when($a->spread_after !== null, fn ($q) => $q->where('id', '>', $a->spread_after))->orderBy('id')->limit(self::BATCH)->get(['id', 'inbox', 'shared_inbox']);
        DB::transaction(function () use ($a, $rows) {
            if ($rows->isNotEmpty()) {
                $this->queue((string) $a->id, (string) $a->profile_id, $rows->map(fn ($f) => (string) ($f->shared_inbox ?? $f->inbox))->all());
            }
            DB::table('open_social_activities')->where('id', $a->id)->update($rows->count() < self::BATCH ? ['spread_at' => null] : ['spread_after' => $rows->last()->id]);
        });

        return $rows->count();
    }

    /** @return array{0: int, 1: int} delivered, and not taken in this run */
    private function deliver(float $until): array
    {
        $sent = $failed = 0;
        $silent = [];
        while (microtime(true) < $until) {
            $rows = DB::table('open_social_sends as s')->join('open_social_activities as a', 'a.id', '=', 's.activity_id')->join('open_social_profiles as p', 'p.id', '=', 's.profile_id')
                ->where('s.next_at', '<=', now())->orderBy('s.next_at')->orderBy('s.id')->limit(50)
                ->get(['s.id as send_id', 's.inbox', 's.tries', 'a.body', 'p.id', 'p.base', 'p.private_pem_encrypted']);
            if ($rows->isEmpty()) {
                break;
            }
            foreach ($rows as $row) {
                if (microtime(true) >= $until) {
                    break 2;
                }
                $host = strtolower((string) parse_url((string) $row->inbox, PHP_URL_HOST));
                $status = 0;
                if (! isset($silent[$host])) {
                    try {
                        $status = $this->wire->deliver((string) $row->inbox, (string) $row->body, $row);
                    } catch (\Throwable $e) {
                        report($e);
                        $status = 400; // a message that cannot be made will not be made later
                    }
                    $silent += $status === 0 ? [$host => true] : [];
                }
                if ($status >= 200 && $status < 300) {
                    DB::table('open_social_sends')->where('id', $row->send_id)->delete();
                    $sent++;

                    continue;
                }
                $failed++;
                $waits = array_values((array) config('open_social.retry_seconds', [60, 300, 1800, 7200, 28800, 86400, 172800]));
                // A clear refusal does not change. Silence, a busy server, a fault, and a key it could not read yet may.
                $later = $status === 0 || $status >= 300 && $status < 400 || in_array($status, [401, 408, 425, 429], true) || $status >= 500;
                if (! $later || ! isset($waits[(int) $row->tries])) {
                    DB::table('open_social_sends')->where('id', $row->send_id)->delete();
                } else {
                    DB::table('open_social_sends')->where('id', $row->send_id)->update(['tries' => (int) $row->tries + 1, 'next_at' => now()->addSeconds((int) $waits[(int) $row->tries])]);
                }
            }
        }

        return [$sent, $failed];
    }

    // ── The daily tidy ───────────────────────────────────────────────────────────────────────

    /** Removes what is no longer needed, in bounded steps. Returns how many rows went. */
    public function sweep(float $seconds): int
    {
        if (! Schema::hasTable('open_social_sends')) {
            return 0;
        }
        $until = microtime(true) + $seconds;
        $n = 0;
        $drop = function (string $table, callable $which) use ($until, &$n): bool {
            do {
                $ids = $which(DB::table($table.' as t'))->orderBy('t.id')->limit(500)->pluck('t.id')->all();
                $n += $ids === [] ? 0 : DB::table($table)->whereIn('id', $ids)->delete();
            } while (count($ids) === 500 && microtime(true) < $until);

            return count($ids) < 500;
        };
        // An owner that is gone has no open profile.
        foreach (DB::table('open_social_profiles')->whereNull('ended_at')->orderBy('id')->cursor() as $p) {
            if (! OpenSocial::ownerStands((string) $p->owner_type, (string) $p->owner_id)) {
                app(OpenSocial::class)->end($p);
            }
        }
        $drop('open_social_activities', fn ($q) => $q->whereNull('t.spread_at')->where('t.created_at', '<', now()->subHour())
            ->whereNotExists(fn ($s) => $s->selectRaw('1')->from('open_social_sends as s')->whereColumn('s.activity_id', 't.id')));
        $drop('open_social_followers', fn ($q) => $q->where('t.state', 'left')->where('t.updated_at', '<', now()->subDays(max(1, (int) config('open_social.keep_left_days', 90)))));
        $drop('open_social_remote', fn ($q) => $q->where('t.read_at', '<', now()->subDays(max(1, (int) config('open_social.keep_key_days', 30))))
            ->whereNotExists(fn ($s) => $s->selectRaw('1')->from('open_social_followers as f')->whereColumn('f.actor', 't.actor')->where('f.state', '!=', 'left')));
        // A profile that ended goes with its signing key when its last message is out.
        $ended = DB::table('open_social_profiles')->whereNotNull('ended_at')->where('ended_at', '<', Carbon::now()->subHour())->orderBy('id')->limit(100)->pluck('id');
        foreach ($ended as $id) {
            if (DB::table('open_social_activities')->where('profile_id', $id)->whereNotNull('spread_at')->exists() || DB::table('open_social_sends')->where('profile_id', $id)->exists()) {
                continue;
            }
            $all = true;
            foreach (['open_social_activities', 'open_social_followers', 'open_social_blocks', SocialPosts::TABLE] as $table) {
                $all = $drop($table, fn ($q) => $q->where('t.profile_id', $id)) && $all;
            }
            $n += $all ? DB::table('open_social_profiles')->where('id', $id)->delete() : 0;
        }

        return $n;
    }
}
