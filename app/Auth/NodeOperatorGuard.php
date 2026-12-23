<?php

namespace App\Auth;

use App\Models\User;
use App\Services\Identity\NodeOperators;
use App\Support\DisplaySession;
use Illuminate\Auth\GuardHelpers;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Contracts\Auth\Guard;

/**
 * W-0666 (one sign-in): the `operator` guard. It holds no sign-in of its own. Its user is the
 * operator account of the person who is signed in at /login, when that person holds the
 * node-operator permission (App\Services\Identity\NodeOperators).
 *
 * It answers "no operator" for: a guest; a person without the permission; a closed account; a
 * suspended or closed operator account; a display that a short PIN opened, a guest uses or a lock
 * holds (the same rule as App\Support\DisplaySession::operator). The second factor of an account
 * applies at /login: the session opens only after the code.
 */
class NodeOperatorGuard implements Guard
{
    use GuardHelpers;

    /** Session key: the id of the person a development switch signed in without a password. */
    public const SWITCHED = 'dev.switched_to';

    public function __construct(private readonly Factory $auth) {}

    public function user(): ?Authenticatable
    {
        // Set directly (a test, a console run): that account is the operator.
        if ($this->user !== null) {
            return $this->user;
        }

        $request = request();
        $person = $this->auth->guard('web')->user();
        if (! $person instanceof User) {
            return null;
        }
        if (DisplaySession::openedByPin($request) || DisplaySession::mode($request) !== null) {
            return null;
        }
        // The development switch opened this session with no password (/dev/login-as, /dev/assume). It never opens
        // the operator plane, as before: the person signs in at /login for that.
        if ($request->hasSession() && $request->session()->get(self::SWITCHED) === (string) $person->getAuthIdentifier()) {
            return null;
        }

        // One read per request and person.
        $key = 'node_operator.'.$person->getAuthIdentifier().'.'.(int) $person->is_operator;
        if ($request->attributes->has($key)) {
            return $request->attributes->get($key);
        }
        $account = app(NodeOperators::class)->accountOf($person);
        $request->attributes->set($key, $account);

        return $account;
    }

    /** No secret is tried here. The one sign-in is /login. */
    public function validate(array $credentials = []): bool
    {
        return false;
    }

    /** Kept for callers of the session guard this replaced. The account is the operator of this request. */
    public function login(Authenticatable $account, bool $remember = false): void
    {
        $this->setUser($account);
    }

    public function logout(): void
    {
        $this->user = null;
    }
}
