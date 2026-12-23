<?php

namespace Tests\Feature;

use App\Models\OperatorAccount;
use App\Models\User;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Identity\OperatorIdentityService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\FederationSyncSupport;
use Tests\TestCase;

/**
 * Phase G (G-OP) — operator-account security + lifecycle invariants. The stored
 * hash must never serialize (it never federates). W-0666 (one sign-in): the
 * operator plane has no sign-in and no sign-out of its own, and a suspended
 * operator account gives no operator session even to a person with the permission.
 *
 * Live-pg posture.
 */
class OperatorAccountSecurityTest extends TestCase
{
    use FederationSyncSupport;

    private const LIVE_CONNECTION = 'pgsql_operator_security';

    public function test_operator_password_never_serializes(): void
    {
        $this->onLivePg(function () {
            $op = $this->operator('correct horse battery');

            $this->assertArrayNotHasKey('password', $op->toArray(), 'password is hidden from toArray');

            $hash = (string) $op->getRawOriginal('password');
            $this->assertNotSame('', $hash);
            $this->assertStringNotContainsString($hash, json_encode($op), 'the password hash never appears in JSON');
            $this->assertStringNotContainsString('password', json_encode($op), 'no password key in JSON');
        });
    }

    public function test_the_operator_plane_has_no_sign_in_and_no_sign_out_of_its_own(): void
    {
        $writes = [];
        foreach (\Illuminate\Support\Facades\Route::getRoutes()->getRoutes() as $route) {
            if (in_array($route->uri(), ['operator/login', 'operator/logout'], true)) {
                $writes = array_merge($writes, array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']));
            }
        }
        $this->assertSame([], $writes, 'The one sign-in is /login and the one sign-out is /logout.');

        $this->onLivePg(function () {
            $citizen = User::query()->whereNull('deleted_at')->firstOrFail();
            $citizen->is_operator = true; // in memory only
            $op = $this->operator('correct horse battery');
            $op->user_id = $citizen->id;
            $op->save();

            $this->be($citizen, 'web');
            $this->assertSame((string) $op->id, (string) auth('operator')->id(), 'the operator guard reads the signed-in person');
            auth('web')->logout();
            $this->app['auth']->forgetGuards();
            $this->assertNull(auth('operator')->user(), 'the one sign-out ends the operator access');
        });
    }

    public function test_a_suspended_operator_account_gives_no_operator_session(): void
    {
        $this->onLivePg(function () {
            $citizen = User::query()->whereNull('deleted_at')->firstOrFail();
            $citizen->is_operator = true; // in memory only
            $op = $this->operator('correct horse battery', 'suspendop_'.Str::lower(Str::random(8)));
            $op->user_id = $citizen->id;
            $op->save();
            $operators = app(\App\Services\Identity\NodeOperators::class);
            $this->assertSame((string) $op->id, (string) $operators->accountOf($citizen)?->id);

            $op->status = OperatorAccount::STATUS_SUSPENDED;
            $op->save();

            $this->assertNull($operators->accountOf($citizen), 'a suspended operator account fails closed, whatever the permission');
        });
    }

    private function operator(string $password, ?string $username = null): OperatorAccount
    {
        app(InstanceIdentityService::class)->ensureIdentity();

        return app(OperatorIdentityService::class)->register($username ?? 'secop_'.Str::lower(Str::random(8)), $password);
    }

    private function onLivePg(callable $body): void
    {
        $conn = $this->livePg(self::LIVE_CONNECTION);
        $original = DB::getDefaultConnection();
        DB::setDefaultConnection(self::LIVE_CONNECTION);
        $conn->beginTransaction();
        $this->withoutMiddleware(ValidateCsrfToken::class);

        try {
            $body();
        } finally {
            while ($conn->transactionLevel() > 0) {
                $conn->rollBack();
            }
            DB::setDefaultConnection($original);
        }
    }
}
