<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\Network\BoxPortTools;
use App\Services\Node\BoxFirewall;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * W-1112 - the page "What is open" and the firewall of the box. The app writes plan.json, and this test
 * plays the helper on the host with seen.json. No firewall is touched. Runs on the sqlite fixture connection.
 */
class NodeExposedTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('users');
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->boolean('is_operator')->default(false);
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('node_firewall');
        (require base_path('database/migrations/2027_02_03_100000_create_node_firewall.php'))->up();
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->dir = sys_get_temp_dir().'/firewall-'.Str::random(10);
        config(['exposed.dir' => $this->dir, 'exposed.ports.web' => 8080, 'exposed.ports.remote_login' => 22]);
        $this->travelTo(now()->startOfSecond());
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        Schema::dropIfExists('node_firewall');
        parent::tearDown();
    }

    private function person(bool $operator): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'Sample', 'email' => $id.'@example.org', 'password' => 'x', 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function plan(): array
    {
        return json_decode((string) file_get_contents($this->dir.'/plan.json'), true);
    }

    /** The helper writes what it sees and does. */
    private function helper(array $over = []): void
    {
        @mkdir($this->dir, 0775, true);
        $in = fn ($port, $program, $service = null) => ['proto' => 'tcp', 'port' => $port, 'bind' => 'net', 'program' => $program, 'service' => $service, 'short' => false];
        file_put_contents($this->dir.'/seen.json', json_encode($over + ['version' => 1, 'at' => now()->getTimestamp(), 'phase' => 'watch', 'revision' => 'start', 'returned' => null, 'until' => null, 'said' => '',
            'tool' => true, 'listeners' => [$in(8080, null, 'nginx'), $in(22, 'sshd'), $in(9999, 'sample-program')], 'tried' => []]));
    }

    public function test_everybody_reads_the_list_and_only_the_owner_sees_what_is_open_and_acts(): void
    {
        $this->helper();
        $this->actingAs($this->person(false));
        $this->get('/node/exposed')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Node/Exposed', false)->where('can_manage', false)->where('unlisted', [])->where('services.0.seen', 'unknown'));
        $this->assertStringNotContainsString('sample-program', $this->getJson('/node/exposed/data')->assertOk()->getContent());
        $this->postJson('/node/exposed/firewall', ['action' => 'close'])->assertForbidden();
        $this->postJson('/node/exposed/reach', ['service' => 'web', 'reach' => 'internet'])->assertForbidden();
        $this->assertFileDoesNotExist($this->dir.'/plan.json');

        $this->actingAs($this->person(true));
        $this->getJson('/node/exposed/data')->assertOk()->assertJsonPath('can_manage', true)->assertJsonPath('helper', 'on')->assertJsonPath('phase', 'watch')
            ->assertJsonPath('unlisted.0.port', 9999)->assertJsonPath('unlisted.0.who', 'sample-program');
    }

    public function test_the_box_is_never_closed_when_no_helper_can_open_it_again(): void
    {
        $this->actingAs($this->person(true));
        $this->postJson('/node/exposed/firewall', ['action' => 'close'])->assertStatus(422);
        $this->helper(['at' => now()->getTimestamp() - BoxFirewall::SILENT_AFTER - 1]);
        $this->getJson('/node/exposed/data')->assertJsonPath('helper', 'silent');
        $this->postJson('/node/exposed/firewall', ['action' => 'close'])->assertStatus(422);
        $this->helper(['tool' => false]);
        $this->postJson('/node/exposed/firewall', ['action' => 'close'])->assertStatus(422);
        $this->assertFileDoesNotExist($this->dir.'/plan.json');
        $this->postJson('/node/exposed/firewall', ['action' => 'erase'])->assertStatus(422);
        // Back to watching is never refused.
        $this->postJson('/node/exposed/firewall', ['action' => 'open'])->assertOk();
        $this->assertSame('watch', $this->plan()['mode']);
    }

    public function test_a_closed_box_is_kept_in_the_two_minutes(): void
    {
        $this->actingAs($this->person(true));
        $this->helper();
        $this->postJson('/node/exposed/firewall', ['action' => 'keep'])->assertStatus(422);
        $this->postJson('/node/exposed/firewall', ['action' => 'close'])->assertOk()->assertJsonPath('asked', true);
        $plan = $this->plan();
        $this->assertSame(['closed', null], [$plan['mode'], $plan['kept']]);
        $this->assertMatchesRegularExpression('/^[a-z0-9-]{1,40}$/', $plan['revision']);
        $this->assertContains(['proto' => 'tcp', 'port' => 8080, 'reach' => 'mesh'], $plan['allow']);
        $this->assertNotContains(9999, array_column($plan['allow'], 'port'));
        // The box is not closed yet, so nobody can have seen that it works.
        $this->postJson('/node/exposed/firewall', ['action' => 'keep'])->assertStatus(422);

        $this->helper(['phase' => 'trial', 'revision' => $plan['revision'], 'until' => now()->getTimestamp() + 100]);
        $this->getJson('/node/exposed/data')->assertJsonPath('left', 100)->assertJsonPath('asked', false);
        $this->postJson('/node/exposed/firewall', ['action' => 'keep'])->assertOk()->assertJsonPath('kept', true);
        $this->assertSame($plan['revision'], $this->plan()['kept']);
        $this->helper(['phase' => 'closed', 'revision' => $plan['revision']]);
        $this->getJson('/node/exposed/data')->assertJsonPath('phase', 'closed');
        $this->assertNull(DB::table('node_firewall')->value('before'));
        $this->assertSame(1, DB::table('node_firewall')->count());
    }

    public function test_after_the_two_minutes_the_choice_is_not_kept_and_the_old_one_comes_back(): void
    {
        $this->actingAs($this->person(true));
        $this->helper();
        $this->postJson('/node/exposed/firewall', ['action' => 'close'])->assertOk();
        $first = $this->plan()['revision'];
        $this->helper(['phase' => 'trial', 'revision' => $first, 'until' => now()->getTimestamp()]);
        $this->postJson('/node/exposed/firewall', ['action' => 'keep'])->assertStatus(422);
        $this->helper(['returned' => $first, 'said' => 'not_kept']);
        $this->getJson('/node/exposed/data')->assertJsonPath('phase', 'watch')->assertJsonPath('asked', false)->assertJsonPath('said', 'not_kept');
        $this->assertSame(['watch', 'start'], [$this->plan()['mode'], $this->plan()['revision']]);
    }

    public function test_a_wider_reach_on_a_closed_box_is_a_new_test_and_falls_back_to_the_kept_one(): void
    {
        $this->actingAs($this->person(true));
        $this->helper();
        // While it only watches, a reach is saved at once.
        $this->postJson('/node/exposed/reach', ['service' => 'stream', 'reach' => 'home'])->assertOk()->assertJsonPath('asked', true);
        $this->assertContains(['proto' => 'tcp', 'port' => 1935, 'reach' => 'home'], $this->plan()['allow']);
        $this->postJson('/node/exposed/reach', ['service' => 'database', 'reach' => 'internet'])->assertStatus(422);
        $this->postJson('/node/exposed/reach', ['service' => 'none', 'reach' => 'home'])->assertStatus(422);

        $this->postJson('/node/exposed/firewall', ['action' => 'close'])->assertOk();
        $kept = $this->plan()['revision'];
        $this->helper(['phase' => 'trial', 'revision' => $kept, 'until' => now()->getTimestamp() + 60]);
        $this->postJson('/node/exposed/firewall', ['action' => 'keep'])->assertOk();
        $this->helper(['phase' => 'closed', 'revision' => $kept]);

        $this->postJson('/node/exposed/reach', ['service' => 'remote_login', 'reach' => 'box'])->assertOk();
        $new = $this->plan();
        $this->assertNotSame($kept, $new['revision']);
        $this->assertNotContains(22, array_column($new['allow'], 'port'));
        $this->helper(['phase' => 'closed', 'revision' => $kept, 'returned' => $new['revision'], 'said' => 'not_kept']);
        $this->getJson('/node/exposed/data')->assertJsonPath('phase', 'closed')->assertJsonPath('asked', false);
        $this->assertSame([$kept, $kept, 'closed'], [$this->plan()['revision'], $this->plan()['kept'], $this->plan()['mode']]);
        $this->assertContains(22, array_column($this->plan()['allow'], 'port'));
    }

    public function test_a_box_opened_by_hand_stays_open_until_a_new_choice(): void
    {
        $this->actingAs($op = $this->person(true));
        $this->helper();
        $this->postJson('/node/exposed/firewall', ['action' => 'close'])->assertOk();
        $rev = $this->plan()['revision'];
        $this->helper(['phase' => 'trial', 'revision' => $rev, 'until' => now()->getTimestamp() + 60]);
        $this->postJson('/node/exposed/firewall', ['action' => 'keep'])->assertOk();
        $this->helper(['phase' => 'closed', 'revision' => $rev]);
        $this->getJson('/node/exposed/data')->assertOk();
        $this->helper(['phase' => 'none', 'revision' => 'start', 'returned' => $rev, 'said' => 'opened_at_box']);
        $this->getJson('/node/exposed/data')->assertJsonPath('asked', false)->assertJsonPath('said', 'opened_at_box');
        $this->postJson('/node/exposed/firewall', ['action' => 'close'])->assertOk()->assertJsonPath('asked', true);
        $this->assertSame('watch', json_decode(DB::table('node_firewall')->value('before'), true)['mode'], 'not keeping the new choice leaves the box open');
    }

    public function test_the_command_writes_the_list_with_the_ports_of_the_settings_and_a_strange_file_does_no_harm(): void
    {
        config(['exposed.ports.web' => 8181]);
        $this->artisan('node:firewall-plan')->assertSuccessful();
        $this->assertSame(['watch', 'start'], [$this->plan()['mode'], $this->plan()['revision']]);
        $this->assertContains(8181, array_column($this->plan()['allow'], 'port'));
        $this->assertSame(['.', '..', 'plan.json'], scandir($this->dir));

        foreach (['', '[]', '{"at":"x"}', '{"at":'.now()->getTimestamp().',"tool":true,"listeners":[1,{"proto":"tcp","port":"8080"},{"proto":"tcp","port":99999}],"tried":"no","phase":[]}'] as $text) {
            file_put_contents($this->dir.'/seen.json', $text);
            $this->assertSame([], app(BoxFirewall::class)->state()['unlisted']);
        }
    }

    public function test_the_assistant_says_it_and_acts_for_the_owner_only(): void
    {
        $op = (string) $this->person(true)->id;
        $other = (string) $this->person(false)->id;
        $tools = app(BoxPortTools::class);
        $this->helper();
        $text = $tools->run($op, 'nbx_ports', [])['text'];
        $this->assertStringContainsString('9999', $text);
        $this->assertStringContainsString('sample-program', $text);
        foreach (BoxPortTools::TOOLS as $id) {
            $this->assertNotNull($tools->missing($other, $id, ['service' => 'web', 'reach' => 'home']), $id);
            $this->assertStringNotContainsString('9999', $tools->run($other, $id, ['service' => 'web', 'reach' => 'internet'])['text']);
        }
        $this->assertFileDoesNotExist($this->dir.'/plan.json');

        $this->assertSame(['service' => 'remote_login', 'reach' => 'home'], BoxPortTools::words('Open remote sign-in only at home'));
        $this->assertSame(['service' => 'stream', 'reach' => 'internet'], BoxPortTools::words('Let the stream server answer from everywhere'));
        $this->assertSame([], BoxPortTools::words('Good morning'));
        $this->assertNotNull($tools->missing($op, 'nbx_port_reach', ['service' => 'remote_login']));
        $this->assertNotNull($tools->missing($op, 'nbx_port_reach', ['service' => 'database', 'reach' => 'internet']));
        $tools->run($op, 'nbx_port_reach', ['service' => 'remote_login', 'reach' => 'mesh']);
        $this->assertContains(['proto' => 'tcp', 'port' => 22, 'reach' => 'mesh'], $this->plan()['allow']);
        $tools->run($op, 'nbx_close', []);
        $this->assertSame('closed', $this->plan()['mode']);
        $tools->run($op, 'nbx_open', []);
        $this->assertSame('watch', $this->plan()['mode']);
    }
}
