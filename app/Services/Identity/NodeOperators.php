<?php

namespace App\Services\Identity;

use App\Models\OperatorAccount;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Residency\ResidentVerification;
use App\Support\RealPeople;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0666 (operator order of 2026-12-23): ONE sign-in. A person signs in once at /login. What the
 * account may do on this node comes from its node-operator permission (users.is_operator). The
 * first owner is the person who set the node up. An owner gives the permission to another account
 * of the node, or takes it, with one recorded act.
 *
 * The operator account (operator_accounts) is no second sign-in. It is the record of a person's
 * operator work: the signing devices, the consents, the mesh identity. This class is the one place
 * that finds the operator account of a person:
 *   1. the row whose user_id is the person;
 *   2. else a row of this node with no person yet whose user name is the person's email. This is
 *      how every node made before this change kept its link: the founder's operator account was
 *      registered under the founder's email. The row gets its user_id then (one row, on use);
 *   3. else, for the person who set the node up (instance_settings.first_run_owner_id): the
 *      oldest operator account of this node, when it has no person yet and its user name is the
 *      email of no account. That is the account made at setup, for an owner whose email changed
 *      since (seen on a real box, 2026-12-23);
 *   4. else a new row for the person. Its stored hash belongs to a random phrase nobody holds.
 * Before the update that brings user_id has run, steps 2 and 3 are read and nothing is written.
 * A suspended or closed operator account still refuses: the permission alone does not reopen it.
 */
class NodeOperators
{
    public const NOT_OWNER = 'Only an operator of this box gives or ends the operator permission.';

    public const NO_PERSON = 'That account is not an open account of this box.';

    public const OWN = 'You cannot end your own operator permission. Another operator of this box can end it.';

    public const FIRST_OWNER = 'The person who set this box up keeps the operator permission.';

    /** True once the link field was seen. A "not ready" answer is asked again on the next call. */
    private static bool $linkReady = false;

    public function __construct(
        private readonly AuditService $audit,
        private readonly InstanceIdentityService $instance,
    ) {}

    /** True when operator_accounts carries the person field. */
    public static function linkReady(): bool
    {
        if (self::$linkReady) {
            return true;
        }
        try {
            return self::$linkReady = Schema::hasTable('operator_accounts') && Schema::hasColumn('operator_accounts', 'user_id');
        } catch (\Throwable) {
            return false;
        }
    }

    /** For tests that build and drop the table in one process. */
    public static function forget(): void
    {
        self::$linkReady = false;
    }

    /** True when the person holds the node-operator permission and the account is open. */
    public static function holds(?User $person): bool
    {
        return $person !== null && (bool) $person->is_operator
            && ! in_array((string) ($person->status ?? ''), ['closed', 'deceased'], true);
    }

    /**
     * The operator account of a person with the permission, or null. Null also when the account
     * is suspended, closed or removed: those states still refuse.
     */
    public function accountOf(?User $person): ?OperatorAccount
    {
        if (! self::holds($person)) {
            return null;
        }
        try {
            $account = $this->find($person);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }

        return $account !== null && $account->isActive() ? $account : null;
    }

    /**
     * First start calls this inside the transaction that makes the owner: the owner gets the
     * operator account at once, whatever the way of signing in. A fault is not hidden here.
     */
    public function open(User $owner): ?OperatorAccount
    {
        return self::holds($owner) ? $this->find($owner) : null;
    }

    private function find(User $person): ?OperatorAccount
    {
        if (! Schema::hasTable('operator_accounts')) {
            return null;
        }
        $server = $this->instance->serverId();
        $email = mb_strtolower(trim((string) $person->email));
        $byName = fn () => OperatorAccount::withTrashed()->where('server_id', $server)
            ->whereRaw('lower(username) = ?', [$email])->orderBy('created_at')->first();

        // The account made at setup, for the person who set the node up, when the email changed since.
        $atSetup = function () use ($server, $person): ?OperatorAccount {
            if (! ResidentVerification::isFirstOwner($person)) {
                return null;
            }
            $first = OperatorAccount::withTrashed()->where('server_id', $server)->orderBy('created_at')->orderBy('id')->first();
            if ($first === null || (self::linkReady() && $first->user_id !== null)) {
                return null;
            }
            $name = mb_strtolower(trim((string) $first->username));
            $taken = User::query()->where('email', $name)->exists() || User::query()->whereRaw('lower(email) = ?', [$name])->exists();

            return $taken ? null : $first;
        };

        // The update that brings the field has not run yet: read, write nothing.
        if (! self::linkReady()) {
            return $byName() ?? $atSetup();
        }

        $own = OperatorAccount::withTrashed()->where('server_id', $server)->where('user_id', (string) $person->id)
            ->orderBy('created_at')->first();
        if ($own !== null) {
            return $own;
        }

        $old = $byName();
        if ($old !== null && $old->user_id !== null) {
            return null; // the name belongs to the operator account of another person
        }
        $how = $old !== null ? 'user_name' : 'set_the_node_up';
        $old ??= $atSetup();
        if ($old !== null) {
            // Only the request that finds the field empty writes it.
            $won = DB::table('operator_accounts')->where('id', $old->id)->whereNull('user_id')
                ->update(['user_id' => (string) $person->id]) === 1;
            if (! $won) {
                return null;
            }
            $this->audit->append('operator_identity', 'account.linked',
                ['operator_account_id' => $old->id, 'user_id' => (string) $person->id, 'found_by' => $how], 'WF-JUR-06', (string) $person->id);

            return $old->refresh();
        }

        $account = new OperatorAccount([
            'server_id' => $server,
            'username' => $email,
            'password' => Str::random(64), // hashed by the model cast; nobody holds the phrase
            'status' => OperatorAccount::STATUS_ACTIVE,
        ]);
        $account->user_id = (string) $person->id;
        $account->save();
        $this->audit->append('operator_identity', 'account.registered',
            ['operator_account_id' => $account->id, 'username' => $email, 'user_id' => (string) $person->id], 'WF-JUR-06', (string) $person->id);

        return $account;
    }

    /**
     * An owner gives the node-operator permission to another account of this node. One recorded act.
     * Returns null when done, else the sentence that says why not.
     */
    public function give(User $by, string $personId): ?string
    {
        if (! self::holds($by)) {
            return self::NOT_OWNER;
        }
        $person = $this->person($personId);
        if ($person === null) {
            return __(self::NO_PERSON);
        }
        if ((bool) $person->is_operator) {
            return null;
        }

        DB::transaction(function () use ($by, $person) {
            $person->is_operator = true;
            $person->save();
            $this->audit->append('operator_identity', 'permission.given',
                ['user_id' => (string) $person->id, 'by' => (string) $by->id], 'users', (string) $by->id);
        });

        return null;
    }

    /**
     * An owner takes the permission from another account. Nobody takes their own, so one owner
     * always stays. The person who set the node up keeps it.
     */
    public function take(User $by, string $personId): ?string
    {
        if (! self::holds($by)) {
            return self::NOT_OWNER;
        }
        if ((string) $by->id === $personId) {
            return __(self::OWN);
        }
        if (ResidentVerification::isFirstOwner($personId)) {
            return __(self::FIRST_OWNER);
        }
        $person = User::query()->whereKey($personId)->first();
        if ($person === null) {
            return __(self::NO_PERSON);
        }
        if (! (bool) $person->is_operator) {
            return null;
        }

        DB::transaction(function () use ($by, $person) {
            $person->is_operator = false;
            $person->save();
            $this->audit->append('operator_identity', 'permission.taken',
                ['user_id' => (string) $person->id, 'by' => (string) $by->id], 'users', (string) $by->id);
        });

        return null;
    }

    /** An open account of a real person of this node (never a simulated person, never a visitor of another node). */
    private function person(string $id): ?User
    {
        if (! Str::isUuid($id)) {
            return null;
        }
        $person = User::query()->whereKey($id)->first();
        if ($person === null || ! RealPeople::isReal((string) $person->email)
            || in_array((string) ($person->status ?? ''), ['closed', 'deceased'], true)
            || ($person->home_server_id ?? null) !== null) {
            return null;
        }

        return $person;
    }
}
