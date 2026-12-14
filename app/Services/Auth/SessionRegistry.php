<?php

namespace App\Services\Auth;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The list of places a person is signed in, and the means to sign one out.
 *
 * Sessions live in the session store, which cannot be listed by person. This registry keeps one row
 * per session, keyed by the hash of the session id. Signing a session out marks the row and sets a
 * short-lived flag the request path checks without a database read. The person's "remember me"
 * token is changed too, so a signed-out browser cannot sign itself back in.
 */
class SessionRegistry
{
    private const SEEN_EVERY_SECONDS = 300;

    public static function hash(Request $request): string
    {
        return hash('sha256', $request->session()->getId());
    }

    private function lifetime(): int
    {
        return max(1, (int) config('session.lifetime', 120)) * 60;
    }

    public function revoked(string $hash): bool
    {
        return (bool) Cache::get('session-revoked:'.$hash, false);
    }

    /**
     * Record this request's session. One write at sign-in, then at most one every five minutes.
     * Returns false when the row says the session was signed out. Lane sec-signin (W-0655): this is the
     * second check behind the cache flag, so a signed-out session stays out after the cache is cleared.
     */
    public function touch(Request $request, string $userId): bool
    {
        $hash = self::hash($request);
        $mark = $request->session()->get('session_registry');
        if (is_array($mark) && ($mark['hash'] ?? null) === $hash && time() - (int) ($mark['at'] ?? 0) < self::SEEN_EVERY_SECONDS) {
            return true;
        }
        $now = now();
        $updated = DB::table('user_sessions')->where('session_hash', $hash)->where('user_id', $userId)->whereNull('revoked_at')->update(['last_seen_at' => $now, 'ip' => $request->ip()]);
        if (! $updated && DB::table('user_sessions')->where('session_hash', $hash)->whereNotNull('revoked_at')->exists()) {
            return false;
        }
        if (! $updated) {
            DB::table('user_sessions')->insertOrIgnore([
                'id' => (string) Str::uuid(), 'user_id' => $userId, 'session_hash' => $hash,
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255) ?: null, 'ip' => $request->ip(),
                'created_at' => $now, 'last_seen_at' => $now,
            ]);
        }
        $request->session()->put('session_registry', ['hash' => $hash, 'at' => time()]);

        return true;
    }

    /** @return list<array<string, mixed>> */
    public function list(string $userId, string $currentHash): array
    {
        DB::table('user_sessions')->where('user_id', $userId)->where('last_seen_at', '<', now()->subSeconds($this->lifetime()))->delete();

        return DB::table('user_sessions')->where('user_id', $userId)->whereNull('revoked_at')->orderByDesc('last_seen_at')->limit(50)->get()
            ->map(fn ($s) => [
                'id' => $s->id, 'device' => self::device((string) $s->user_agent), 'ip' => $s->ip,
                'created_at' => $s->created_at, 'last_seen_at' => $s->last_seen_at, 'current' => hash_equals($s->session_hash, $currentHash),
            ])->all();
    }

    /** Sign out one session, every other session, or every session of a person. Returns how many. */
    public function revoke(string $userId, ?string $id = null, ?string $exceptHash = null): int
    {
        $rows = DB::table('user_sessions')->where('user_id', $userId)->whereNull('revoked_at')
            ->when($id !== null, fn ($q) => $q->where('id', $id))
            ->when($exceptHash !== null, fn ($q) => $q->where('session_hash', '<>', $exceptHash))
            ->get(['id', 'session_hash']);
        foreach ($rows as $row) {
            Cache::put('session-revoked:'.$row->session_hash, true, $this->lifetime());
        }
        if ($rows->isNotEmpty()) {
            DB::table('user_sessions')->whereIn('id', $rows->pluck('id'))->update(['revoked_at' => now()]);
        }
        // Lane sec-signin (W-0655): "sign out everywhere" changes the remember-me token even when no session
        // row is listed, so a copied remember-me cookie of a browser that was never listed stops working too.
        if ($rows->isNotEmpty() || $id === null) {
            DB::table('users')->where('id', $userId)->update(['remember_token' => Str::random(60)]);
        }

        return $rows->count();
    }

    /** A short, plain name for a browser and system. No library: a few known words are enough for a list. */
    public static function device(string $agent): string
    {
        $browser = match (true) {
            $agent === '' => 'Unknown',
            str_contains($agent, 'Edg/') => 'Edge',
            str_contains($agent, 'OPR/') => 'Opera',
            str_contains($agent, 'Firefox/') => 'Firefox',
            str_contains($agent, 'Chrome/') => 'Chrome',
            str_contains($agent, 'Safari/') => 'Safari',
            default => 'Browser',
        };
        $system = match (true) {
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'iPhone'), str_contains($agent, 'iPad') => 'iOS',
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'Mac OS') => 'macOS',
            str_contains($agent, 'CrOS') => 'ChromeOS',
            str_contains($agent, 'Linux') => 'Linux',
            default => '',
        };

        return trim($browser.($system !== '' ? ' on '.$system : ''));
    }
}
