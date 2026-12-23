<?php

namespace App\Services\Auth;

use App\Services\Household\Households;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Closes a person's account, or marks the person as deceased. This is the one place that sets
 * either status. A closed or deceased account does not sign in; the sign-in pages read the status.
 *
 * Order of work:
 *   1. The person's households pass on. The named successor becomes head. See Households::accountClosing.
 *   2. The status is set on the account.
 *   3. Every signed-in session of the person is ended.
 *
 * The households step runs first, because the hand-over of a registered household is a filing in
 * the person's own name and needs the account as it was.
 */
class AccountClosure
{
    public const STATUSES = ['closed', 'deceased'];

    public function __construct(private readonly Households $households) {}

    /**
     * Returns what was done. "changed" is false when there is no such account, or it was already
     * closed. "households" is the report of Households::accountClosing.
     *
     * @return array{changed: bool, status: ?string, households: list<array<string, mixed>>, sessions_ended: int}
     */
    public function close(string $userId, string $status = 'closed'): array
    {
        if (! in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException(__('An account closes as closed or deceased.'));
        }
        $current = DB::table('users')->where('id', $userId)->whereNull('deleted_at')->value('status');
        if ($current === null || in_array((string) $current, self::STATUSES, true)) {
            return ['changed' => false, 'status' => $current !== null ? (string) $current : null, 'households' => [], 'sessions_ended' => 0];
        }

        $passed = DB::transaction(function () use ($userId, $status) {
            $passed = Schema::hasTable('households') ? $this->households->accountClosing($userId) : [];
            // The remember-me token changes too, so a saved cookie on a device with no listed session stops working.
            DB::table('users')->where('id', $userId)->update(['status' => $status, 'remember_token' => Str::random(60), 'updated_at' => now()]);

            return $passed;
        });
        $ended = Schema::hasTable('user_sessions') ? app(SessionRegistry::class)->revoke($userId) : 0;

        return ['changed' => true, 'status' => $status, 'households' => $passed, 'sessions_ended' => $ended];
    }
}
