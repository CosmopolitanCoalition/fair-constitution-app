<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\EngineResult;
use App\Listeners\KeepGuestCallSeat;
use App\Models\AuditEntry;
use App\Models\GuestCallSeat;
use App\Models\Invite;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Feature\Rooms\GuestCallFixture;
use Tests\TestCase;

/**
 * Setup flow 20 (W-0785, step G10): a guest makes an account during the call. The seat keeps its
 * place, the typed name and the call identity; the guest link is recorded on the new account. The
 * registration mode of the box still applies: on a box that takes new accounts by invite or not at
 * all, the guest page shows no form. Runs on the sqlite fixture connection (GuestCallFixture).
 */
class GuestRegisterTest extends TestCase
{
    use GuestCallFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGuestCalls();
    }

    public function test_the_listener_is_wired_to_sign_in_and_sign_up(): void
    {
        $this->assertTrue(Event::hasListeners(Login::class));
        $this->assertTrue(Event::hasListeners(Registered::class));
        $listeners = array_merge(Event::getRawListeners()[Login::class] ?? [], Event::getRawListeners()[Registered::class] ?? []);
        $this->assertNotEmpty(array_filter($listeners, fn ($l) => is_string($l) && str_starts_with($l, KeepGuestCallSeat::class)
            || is_array($l) && ($l[0] ?? null) === KeepGuestCallSeat::class));
    }

    public function test_a_sign_up_during_the_call_keeps_the_seat_and_records_the_link(): void
    {
        $host = $this->person('Hana');
        $room = $this->aRoom('legislature', [], [$host]);
        $link = $this->makeLink($host, $room);
        $this->joinAs($this->codeOf($link), 'Ana')->assertOk();
        $seat = $this->seatOf('Ana');

        // The registration controller fires Registered with the new person, inside the call's request.
        $this->app['router']->middleware('web')->post('/_fixture/registered', function () {
            $user = $this->person('Ana');
            event(new Registered($user));

            return response()->json(['id' => (string) $user->id]);
        });
        $id = $this->postJson('/_fixture/registered')->assertOk()->json('id');

        $seat->refresh();
        $this->assertSame($id, (string) $seat->user_id);
        $this->assertSame(GuestCallSeat::STATUS_ADMITTED, $seat->status);
        $this->assertSame(1, (int) Invite::query()->findOrFail($link['id'])->uses);
        $this->assertSame((string) $host->id, (string) \App\Models\User::query()->findOrFail($id)->invited_by_user_id);
        // The name shows plainly once the guest has an account.
        $this->assertSame('Ana', $seat->display_name);
    }

    public function test_an_existing_account_that_signs_in_keeps_the_seat_and_changes_nothing_else(): void
    {
        $host = $this->person('Hana');
        $owner = $this->person('Owen');
        \Illuminate\Support\Facades\DB::table('users')->where('id', $owner->id)->update(['created_at' => now()->subDay()]);
        $link = $this->makeLink($host, $this->aRoom('legislature', [], [$host]));
        $this->joinAs($this->codeOf($link), 'Ana')->assertOk();
        $seat = $this->seatOf('Ana');

        $this->app['router']->middleware('web')->post('/_fixture/login', function () use ($owner) {
            event(new Login('web', \App\Models\User::query()->findOrFail($owner->id), false));

            return response()->json(['ok' => true]);
        });
        $this->postJson('/_fixture/login')->assertOk();

        $this->assertSame((string) $owner->id, (string) $seat->fresh()->user_id, 'The seat stays with the person.');
        $this->assertSame(0, (int) Invite::query()->findOrFail($link['id'])->uses, 'An old account does not spend the link.');
        $this->assertNull(\App\Models\User::query()->findOrFail($owner->id)->invited_by_user_id, 'An old account gets no inviter.');
    }

    public function test_a_seat_that_ended_is_not_linked(): void
    {
        $host = $this->person('Hana');
        $this->joinAs($this->codeOf($this->makeLink($host, $this->aRoom('legislature', [], [$host]))), 'Ana');
        $seat = $this->seatOf('Ana');
        $this->postJson('/guest-call/leave')->assertOk();

        $this->app['router']->middleware('web')->post('/_fixture/registered', function () {
            event(new Registered($this->person('Ana')));

            return response()->json(['ok' => true]);
        });
        $this->postJson('/_fixture/registered')->assertOk();
        $this->assertNull($seat->fresh()->user_id);
    }

    public function test_the_account_offer_follows_the_registration_mode(): void
    {
        $host = $this->person('Hana');
        $this->joinAs($this->codeOf($this->makeLink($host, $this->aRoom('legislature', [], [$host]))), 'Ana');

        $open = $this->get('/guest-call', ['X-Inertia' => 'true'])->assertOk()->json('props');
        $this->assertSame(['mode' => 'open', 'form' => true], $open['register']);
        $this->assertSame('seat', $open['mode']);
        $this->assertSame('/guest-call', session('url.intended'), 'A sign-up returns to the call page.');

        config(['cga.registration' => 'invite']);
        $invite = $this->get('/guest-call', ['X-Inertia' => 'true'])->assertOk()->json('props');
        $this->assertSame(['mode' => 'invite', 'form' => false], $invite['register']);
        $this->assertNull(session('pending_invite'), 'A guest link never opens an invite-only sign-up.');

        config(['cga.registration' => 'closed']);
        $closed = $this->get('/guest-call/after', ['X-Inertia' => 'true'])->assertOk()->json('props');
        $this->assertSame(['mode' => 'closed', 'form' => false], $closed['register']);
        // The owner's stored choice (S6.1) comes before the settings file, both ways.
        (require base_path('database/migrations/2027_01_09_130000_add_box_choices_to_instance_settings.php'))->up();
        $this->assertTrue(\App\Support\BoxChoices::setRegistrationMode('open'));
        $stored = $this->get('/guest-call/after', ['X-Inertia' => 'true'])->assertOk()->json('props');
        $this->assertSame(['mode' => 'open', 'form' => true], $stored['register']);
        config(['cga.registration' => 'open']);
        $this->assertTrue(\App\Support\BoxChoices::setRegistrationMode('closed'));
        $stored = $this->get('/guest-call/after', ['X-Inertia' => 'true'])->assertOk()->json('props');
        $this->assertSame(['mode' => 'closed', 'form' => false], $stored['register']);
    }

    public function test_the_sign_up_page_sends_the_registered_event_and_the_seat_is_linked_once(): void
    {
        $host = $this->person('Hana');
        $link = $this->makeLink($host, $this->aRoom('legislature', [], [$host]));
        $this->joinAs($this->codeOf($link), 'Ana')->assertOk();
        $seat = $this->seatOf('Ana');

        // The engine files F-IND-001; here it only makes the account row, as its handler does.
        $this->mock(ConstitutionalEngine::class, function ($m) {
            $m->shouldReceive('file')->once()->andReturnUsing(function (string $form, $actor, array $payload) {
                $id = (string) Str::uuid();
                DB::table('users')->insert(['id' => $id, 'name' => $payload['name'], 'email' => $payload['email'],
                    'password' => $payload['password_hash'], 'created_at' => now(), 'updated_at' => now()]);

                return new EngineResult('F-IND-001', new AuditEntry, ['user_id' => $id]);
            });
        });
        $heard = [];
        Event::listen(Registered::class, function (Registered $event) use (&$heard) {
            $heard[] = (string) $event->user->getKey();
        });

        $this->post('/register', ['name' => 'Ana', 'email' => 'ana.new@example.test', 'password' => 'correct horse battery staple',
            'password_confirmation' => 'correct horse battery staple', 'terms' => '1'])->assertRedirect();

        $id = (string) DB::table('users')->where('email', 'ana.new@example.test')->value('id');
        $this->assertNotSame('', $id);
        $this->assertSame([$id], $heard, 'The sign-up page sends Registered once, with the new person.');
        $this->assertSame($id, (string) $seat->fresh()->user_id, 'The seat is kept.');
        $this->assertSame(1, (int) Invite::query()->findOrFail($link['id'])->uses, 'The link is spent once, not once per event.');
    }
}
