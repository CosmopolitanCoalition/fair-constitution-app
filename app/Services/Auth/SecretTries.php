<?php

namespace App\Services\Auth;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane sec-signin (W-0655): the one count of wrong secrets for every place a secret is tried.
 *
 * A "kind" names the place (password, second_factor, api_key and so on). A "subject" is the account
 * or the code that was typed, as typed: an unknown account counts exactly like a known one, so the
 * answer never says which was wrong. The subject is hashed before it is used in a cache key or a row.
 *
 * Four counts, with numbers from config/signin.php:
 *   pair     one subject from one address
 *   subject  one subject from every address, fed at most "share" tries by one address
 *   address  every subject from one address
 * A hold ends by time, or at once by release() (the operator's console command signin:release).
 * Wrong tries and refusals are recorded in sign_in_tries for the owner and the operator to read.
 */
class SecretTries
{
    /** Seconds to wait before this subject may be tried from this address. 0 means no hold. */
    public function wait(string $kind, ?string $subject, Request $request): int
    {
        $wait = 0;
        foreach ($this->counts($kind, $subject, $request) as [$key, $tries]) {
            if (RateLimiter::tooManyAttempts($key, $tries)) {
                $wait = max($wait, max(1, RateLimiter::availableIn($key)));
            }
        }

        return $wait;
    }

    /** True when a hold is on. A refusal is recorded once a minute for each subject and address. */
    public function held(string $kind, ?string $subject, Request $request, ?string $userId = null): bool
    {
        if ($this->wait($kind, $subject, $request) === 0) {
            return false;
        }
        if (Cache::add('secret-tries-held:'.$kind.':'.$this->hashOf($subject).':'.$this->hashOf((string) $request->ip()), 1, 60)) {
            $this->record($kind, 'held', $subject, $request, $userId);
        }

        return true;
    }

    /** Counts one wrong try and records it. $userId names the account when it exists, for the owner's list. */
    public function fail(string $kind, ?string $subject, Request $request, ?string $userId = null): void
    {
        $limits = $this->limits($kind);
        $ip = $this->hashOf((string) $request->ip());
        if ($subject !== null && $subject !== '') {
            $s = $this->hashOf($subject);
            RateLimiter::hit($this->key($kind, 'p', $s.':'.$ip), $limits['pair']['seconds']);
            // One address feeds the subject count at most "share" times in one subject window.
            $share = RateLimiter::hit($this->key($kind, 'c', $s.':'.$ip), $limits['subject']['seconds']);
            if ($share <= $limits['share']['tries']) {
                RateLimiter::hit($this->key($kind, 's', $s), $limits['subject']['seconds']);
            }
        }
        RateLimiter::hit($this->key($kind, 'a', $ip), $limits['address']['seconds']);
        $this->record($kind, 'wrong', $subject, $request, $userId);
    }

    /** A right secret clears the count of this subject from this address. The other counts end by time. */
    public function pass(string $kind, ?string $subject, Request $request): void
    {
        if ($subject !== null && $subject !== '') {
            RateLimiter::clear($this->key($kind, 'p', $this->hashOf($subject).':'.$this->hashOf((string) $request->ip())));
        }
    }

    /** The operator ends the hold on one subject at once, from every address. */
    public function release(string $kind, string $subject): void
    {
        $s = $this->hashOf($subject);
        RateLimiter::clear($this->key($kind, 's', $s));
        // The pair and share counts are keyed by address too. They end within their own windows.
    }

    /**
     * The account password asked again inside a signed-in session (before a secret is shown, before the
     * second factor is changed). Wrong tries are counted per person and address. Refuses with 429 or 422.
     */
    public function checkPassword(Request $request, string $password): void
    {
        $user = $request->user();
        $uid = (string) $user->getKey();
        abort_if($this->held('password_check', $uid, $request, $uid), 429, __('Too many wrong tries. Wait, then try again.'));
        if (! Hash::check($password, (string) $user->password)) {
            $this->fail('password_check', $uid, $request, $uid);
            abort(422, __('Password is not correct.'));
        }
        $this->pass('password_check', $uid, $request);
    }

    /** Writes one row. A missing table (a box that has not migrated) never blocks a sign-in. */
    public function record(string $kind, string $outcome, ?string $subject, Request $request, ?string $userId = null): void
    {
        try {
            if (! Schema::hasTable('sign_in_tries')) {
                return;
            }
            DB::table('sign_in_tries')->insert([
                'id' => (string) Str::uuid(), 'kind' => mb_substr($kind, 0, 32), 'outcome' => mb_substr($outcome, 0, 16),
                'user_id' => $userId !== null && Str::isUuid($userId) ? $userId : null,
                'subject_hash' => $subject !== null && $subject !== '' ? $this->hashOf($subject) : null,
                'ip' => mb_substr((string) $request->ip(), 0, 45) ?: null,
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255) ?: null,
                'created_at' => now(),
            ]);
            // About one write in a hundred removes up to 500 old rows, found by the created_at index.
            if (random_int(1, 100) === 1) {
                $old = DB::table('sign_in_tries')->where('created_at', '<', now()->subDays((int) config('signin.keep_days', 90)))
                    ->orderBy('created_at')->limit(500)->pluck('id')->all();
                if ($old !== []) {
                    DB::table('sign_in_tries')->whereIn('id', $old)->delete();
                }
            }
        } catch (\Throwable) {
            // The record is for reading later. A write that fails does not change the answer.
        }
    }

    /** @return list<array<string, mixed>> the latest tries on one person's account */
    public function recentFor(string $userId, int $limit = 20): array
    {
        if (! Schema::hasTable('sign_in_tries')) {
            return [];
        }

        return DB::table('sign_in_tries')->where('user_id', $userId)->orderByDesc('created_at')->limit($limit)
            ->get(['kind', 'outcome', 'ip', 'user_agent', 'created_at'])
            ->map(fn ($r) => ['kind' => $r->kind, 'outcome' => $r->outcome, 'ip' => $r->ip,
                'device' => SessionRegistry::device((string) $r->user_agent), 'at' => $r->created_at])->all();
    }

    /** @return list<array<string, mixed>> the latest tries on the whole node, for the operator */
    public function recent(int $limit = 50): array
    {
        if (! Schema::hasTable('sign_in_tries')) {
            return [];
        }

        return DB::table('sign_in_tries')->orderByDesc('created_at')->limit($limit)
            ->get(['kind', 'outcome', 'user_id', 'ip', 'user_agent', 'created_at'])
            ->map(fn ($r) => ['kind' => $r->kind, 'outcome' => $r->outcome, 'known_account' => $r->user_id !== null, 'ip' => $r->ip,
                'device' => SessionRegistry::device((string) $r->user_agent), 'at' => $r->created_at])->all();
    }

    /** @return array{pair: array{tries:int, seconds:int}, subject: array{tries:int, seconds:int}, share: array{tries:int}, address: array{tries:int, seconds:int}} */
    public function limits(string $kind): array
    {
        $base = (array) config('signin.defaults', []);
        $over = (array) config('signin.kinds.'.$kind, []);
        $pick = fn (string $count, string $field, int $default): int => max(1, (int) ($over[$count][$field] ?? $base[$count][$field] ?? $default));

        return [
            'pair' => ['tries' => $pick('pair', 'tries', 5), 'seconds' => $pick('pair', 'seconds', 60)],
            'subject' => ['tries' => $pick('subject', 'tries', 20), 'seconds' => $pick('subject', 'seconds', 900)],
            'share' => ['tries' => $pick('share', 'tries', 5)],
            'address' => ['tries' => $pick('address', 'tries', 50), 'seconds' => $pick('address', 'seconds', 900)],
        ];
    }

    /** @return list<array{0: string, 1: int}> the cache keys that apply, with their limits */
    private function counts(string $kind, ?string $subject, Request $request): array
    {
        $limits = $this->limits($kind);
        $ip = $this->hashOf((string) $request->ip());
        $out = [[$this->key($kind, 'a', $ip), $limits['address']['tries']]];
        if ($subject !== null && $subject !== '') {
            $s = $this->hashOf($subject);
            $out[] = [$this->key($kind, 'p', $s.':'.$ip), $limits['pair']['tries']];
            $out[] = [$this->key($kind, 's', $s), $limits['subject']['tries']];
        }

        return $out;
    }

    private function key(string $kind, string $count, string $rest): string
    {
        return 'secret-tries:'.$kind.':'.$count.':'.$rest;
    }

    /**
     * Subjects are compared lower case and without outer spaces, so "Ann@x" and "ann@x " are one account.
     * The hash is keyed with the node's app key, so a stored hash cannot be matched against a list of emails.
     */
    private function hashOf(?string $value): string
    {
        return hash_hmac('sha256', mb_strtolower(trim((string) $value)), (string) config('app.key'));
    }
}
