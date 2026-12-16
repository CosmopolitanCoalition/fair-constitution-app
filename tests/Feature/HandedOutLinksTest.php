<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Household\Households;
use App\Services\Node\PublicAccess;
use App\Services\Notifications\AppNotificationService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0777 (lane address). A household invite link and an invite made through POST /invites start
 * with the box address: the saved reach address first, then the home-network address from the
 * installer, then the page address. Each link carries the note code. Saving a reach address changes
 * the next link at once. Runs on the sqlite fixture connection with a minimal users table and a
 * hand-made invites table. The audit chain and the push notices are replaced by stand-ins.
 */
class HandedOutLinksTest extends TestCase
{
    private const LAN = 'http://192.168.1.20:8080';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('users');
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->string('timezone')->default('UTC');
            $t->uuid('invited_by_user_id')->nullable();
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('invites');
        Schema::create('invites', function ($t) {
            $t->uuid('id')->primary();
            $t->string('handle', 40)->unique();
            $t->boolean('is_custom')->default(false);
            $t->uuid('inviter_user_id')->nullable();
            $t->string('kind', 32);
            $t->text('destination');
            $t->string('label', 160)->nullable();
            $t->integer('max_uses')->nullable();
            $t->integer('uses')->default(0);
            $t->timestampTz('expires_at')->nullable();
            $t->timestampTz('revoked_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households',
            '2026_12_14_100000_household_decision_rule_and_successor', '2026_12_15_110000_household_relationship_roles_and_link_invites',
            '2026_12_17_140000_create_node_public_access'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        config(['cga.lan_url' => null]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->mock(AuditService::class, function ($m) {
            $m->shouldIgnoreMissing();
            $m->shouldReceive('append')->andReturn(new AuditEntry);
        });
        $this->mock(AppNotificationService::class, fn ($m) => $m->shouldIgnoreMissing());
    }

    private function user(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function saveReach(string $host): void
    {
        DB::table('node_public_access')->insert(['id' => (string) Str::uuid(), 'method' => 'tunnel', 'public_host' => $host, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** The head makes a household link from a page at $root. Returns the link as the page shows it. */
    private function householdLink(User $head, string $root, string $email): array
    {
        $hid = app(Households::class)->home($head->id)->id;
        $view = $this->actingAs($head)->postJson("$root/household/$hid/links", ['name' => 'New Person', 'email' => $email, 'role' => 'adult'])->assertOk()->json();
        $link = collect(collect($view['households'])->firstWhere('id', $hid)['link_invites'])->firstWhere('email', $email);
        $this->assertNotNull($link, 'The head sees the new link.');
        $this->assertArrayHasKey('note', $link);

        return $link;
    }

    /** An invite made through InviteController from a page at $root. */
    private function invite(User $who, string $root): array
    {
        return $this->actingAs($who)->postJson("$root/invites", ['kind' => 'proceeding', 'path' => '/bills/one'])->assertOk()->json();
    }

    private function code(string $url): string
    {
        return basename((string) parse_url($url, PHP_URL_PATH));
    }

    public function test_a_saved_reach_address_starts_every_link(): void
    {
        $this->saveReach('home.example.org');
        config(['cga.lan_url' => self::LAN]);
        $a = $this->user('ann@example.test');

        foreach (['http://localhost', 'http://box.example.net'] as $i => $root) {
            $link = $this->householdLink($a, $root, "new$i@example.test");
            $this->assertStringStartsWith('https://home.example.org/i/', $link['url'], $root);
            $this->assertNull($link['note'], $root);
            $this->assertSame(DB::table('invites')->where('id', DB::table('household_link_invites')->where('id', $link['id'])->value('invite_id'))->value('handle'), $this->code($link['url']));

            $made = $this->invite($a, $root);
            $this->assertStringStartsWith('https://home.example.org/i/', $made['url'], $root);
            $this->assertSame($made['code'], $this->code($made['url']));
            $this->assertNull($made['note'], $root);
        }

        // No link is built from a Host header while a saved address exists.
        $made = $this->actingAs($a)->withHeaders(['Host' => 'evil.example.com'])->postJson('/invites', ['kind' => 'proceeding', 'path' => '/bills/two'])->assertOk()->json();
        $this->assertStringStartsWith('https://home.example.org/i/', $made['url']);
    }

    public function test_the_home_network_address_at_localhost_carries_the_lan_note(): void
    {
        config(['cga.lan_url' => self::LAN]);
        $a = $this->user('ann@example.test');

        $link = $this->householdLink($a, 'http://localhost', 'new@example.test');
        $this->assertStringStartsWith(self::LAN.'/i/', $link['url']);
        $this->assertSame('lan', $link['note']);

        $made = $this->invite($a, 'http://localhost');
        $this->assertStringStartsWith(self::LAN.'/i/', $made['url']);
        $this->assertSame('lan', $made['note']);

        // Opened at another address, the link still uses the home-network address, with no note.
        $made = $this->invite($a, 'http://box.example.net');
        $this->assertStringStartsWith(self::LAN.'/i/', $made['url']);
        $this->assertNull($made['note']);
    }

    public function test_with_neither_the_link_uses_the_page_address(): void
    {
        $a = $this->user('ann@example.test');

        $link = $this->householdLink($a, 'http://localhost', 'new@example.test');
        $this->assertStringStartsWith('http://localhost/i/', $link['url']);
        $this->assertSame('localhost_only', $link['note']);
        $made = $this->invite($a, 'http://localhost');
        $this->assertStringStartsWith('http://localhost/i/', $made['url']);
        $this->assertSame('localhost_only', $made['note']);

        $link = $this->householdLink($a, 'http://box.example.net', 'other@example.test');
        $this->assertStringStartsWith('http://box.example.net/i/', $link['url']);
        $this->assertNull($link['note']);
        $made = $this->invite($a, 'http://box.example.net');
        $this->assertStringStartsWith('http://box.example.net/i/', $made['url']);
        $this->assertNull($made['note']);
    }

    public function test_saving_a_reach_address_changes_the_next_link(): void
    {
        config(['cga.lan_url' => self::LAN]);
        $a = $this->user('ann@example.test');
        $this->assertStringStartsWith(self::LAN.'/i/', $this->invite($a, 'http://localhost')['url']);

        // The reach page saves the address. Nothing is written to the settings file.
        app(PublicAccess::class)->save($a->id, ['method' => 'address', 'host' => '203.0.113.7']);

        $made = $this->invite($a, 'http://localhost');
        $this->assertStringStartsWith('https://203.0.113.7/i/', $made['url']);
        $this->assertNull($made['note']);
        // The household link already made follows the new address too: it is built when the page is read.
        $hid = app(Households::class)->home($a->id)->id;
        $this->householdLink($a, 'http://localhost', 'new@example.test');
        $links = collect(app(Households::class)->view($a->id)['households'])->firstWhere('id', $hid)['link_invites'];
        foreach ($links as $link) {
            $this->assertStringStartsWith('https://203.0.113.7/i/', $link['url']);
        }
    }
}
