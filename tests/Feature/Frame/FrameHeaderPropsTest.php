<?php

namespace Tests\Feature\Frame;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane F1 (the one frame): the header shows the person (name and initials), never a role.
 * HandleInertiaRequests::frameProps builds the shared `frame` prop. The owner flag follows
 * DisplaySession::operator: a PIN-opened or guest display is not the owner.
 */
class FrameHeaderPropsTest extends TestCase
{
    private function user(string $name, ?string $display, bool $operator): User
    {
        $u = new User;
        $u->forceFill(['id' => (string) Str::uuid(), 'name' => $name, 'display_name' => $display, 'email' => Str::random(6).'@example.test', 'is_operator' => $operator]);

        return $u;
    }

    private function request(?User $user, array $session = []): Request
    {
        $request = Request::create('/workspace');
        $store = $this->app['session']->driver();
        foreach ($session as $k => $v) {
            $store->put($k, $v);
        }
        $request->setLaravelSession($store);
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    public function test_the_header_carries_the_person_and_no_role(): void
    {
        $user = $this->user('Maya Ortiz', null, false);
        $frame = HandleInertiaRequests::frameProps($this->request($user), $user);

        $this->assertSame(['person', 'owner'], array_keys($frame));
        $this->assertSame(['id', 'name', 'initials', 'picture'], array_keys($frame['person']));
        $this->assertSame('Maya Ortiz', $frame['person']['name']);
        $this->assertSame('MO', $frame['person']['initials']);
        $this->assertNull($frame['person']['picture']);
        $this->assertFalse($frame['owner']);
        $flat = json_encode($frame);
        $this->assertStringNotContainsString('role', $flat);
        $this->assertStringNotContainsString('R-0', $flat);
    }

    public function test_the_display_name_wins_and_the_owner_is_marked(): void
    {
        $user = $this->user('Samuel Ortiz', 'Sam', true);
        $frame = HandleInertiaRequests::frameProps($this->request($user), $user);
        $this->assertSame('Sam', $frame['person']['name']);
        $this->assertSame('S', $frame['person']['initials']);
        $this->assertTrue($frame['owner']);
    }

    public function test_a_guest_display_is_not_the_owner_and_a_visitor_has_no_frame(): void
    {
        $user = $this->user('Samuel Ortiz', null, true);
        $this->assertFalse(HandleInertiaRequests::frameProps($this->request($user, ['display.mode' => 'guest']), $user)['owner']);
        $this->assertNull(HandleInertiaRequests::frameProps($this->request(null), null));
    }
}
