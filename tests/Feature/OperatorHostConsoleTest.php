<?php

namespace Tests\Feature;

use App\Models\ClusterJoinKey;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LivePgConnection;
use Tests\TestCase;

/**
 * Phase G (G3c) — the host adoption console over HTTP: a person with the node
 * operator permission, signed in once at /login (W-0666), mints an invite key in
 * the browser (no hand-passed handle.secret). Pins the gate (a mint by a guest or
 * by a person without the permission is refused) and the once-only contract (the
 * plaintext rides a flash, not a prop).
 *
 * Live-pg posture, one rolled-back transaction.
 */
class OperatorHostConsoleTest extends TestCase
{
    use LivePgConnection;

    private const LIVE_CONNECTION = 'pgsql_op_console';

    public function test_the_one_sign_in_gates_the_host_console_and_mints_a_key(): void
    {
        $this->onLivePg(function () {
            // Web-group POSTs run ValidateCsrfToken; disable it for the test client
            // (the gate under test is the operator guard, not CSRF).
            $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);

            $person = fn (bool $operator) => User::create(['name' => 'Host console test', 'email' => 'hostop_'.Str::lower(Str::random(10)).'@example.test',
                'password' => Str::random(40), 'terms_accepted_at' => now(), 'is_operator' => $operator]);
            $owner = $person(true);
            $member = $person(false);
            $before = ClusterJoinKey::query()->count();

            // A guest is sent to the one sign-in — no key created.
            $this->post('/federation/host/keys', ['max_uses' => 1])->assertRedirect('/login');
            // A signed-in person without the node operator permission is refused — no key created.
            $this->actingAs($member, 'web')->post('/federation/host/keys', ['max_uses' => 1])->assertForbidden();
            $this->assertSame($before, ClusterJoinKey::query()->count(), 'a mint without the permission is refused');

            // The owner's one sign-in reaches the host console — minting succeeds, and the
            // plaintext is flashed ONCE (handle.secret), never a persisted prop.
            $this->app['auth']->forgetGuards();
            $resp = $this->actingAs($owner, 'web')->post('/federation/host/keys', ['max_uses' => 1]);
            $resp->assertRedirect()->assertSessionHas('minted_key');
            $this->assertStringContainsString('.', (string) $resp->getSession()->get('minted_key'));
            $this->assertSame($before + 1, ClusterJoinKey::query()->count(), 'the key is minted via the browser endpoint');

            // The old address takes no name and no password.
            $this->post('/operator/login', ['username' => $owner->email, 'password' => 'nope'])->assertStatus(405);
        });
    }

    private function onLivePg(callable $body): void
    {
        $conn = $this->livePg(self::LIVE_CONNECTION);
        $original = DB::getDefaultConnection();
        DB::setDefaultConnection(self::LIVE_CONNECTION);
        $conn->beginTransaction();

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
