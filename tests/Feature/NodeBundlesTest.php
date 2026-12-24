<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\ToolCatalog;
use App\Services\Integrations\Integrations;
use App\Services\Node\Bundles;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * W-0526 - install, remove and check bundles. Installing switches the bundle's tools on through the
 * tool catalog. Removing switches them off and deletes nothing. The check names what is missing.
 * The node's choice beats a person's. Runs on the sqlite fixture connection with a minimal users table.
 */
class NodeBundlesTest extends TestCase
{
    use \Tests\Support\MadeUpLanguage;

    /** What the pretend connected service answers to a test call. */
    public static array $pingAnswer = ['ok' => true, 'message' => 'Folder is readable.'];

    /** The services the pretend was asked about. */
    public static array $pinged = [];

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
            $t->boolean('is_operator')->default(false);
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_140000_create_user_integrations_table', '2026_12_13_120000_create_households',
            '2026_12_16_120000_create_assistant_tool_switches', '2026_12_17_110000_create_node_bundles_table'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);

        // A pretend for the outside services. No test here calls a real address.
        self::$pingAnswer = ['ok' => true, 'message' => 'Folder is readable.'];
        self::$pinged = [];
        $this->app->bind(Integrations::class, fn () => new class extends Integrations
        {
            public function ping(string $userId, string $provider): array
            {
                NodeBundlesTest::$pinged[] = $provider;

                return NodeBundlesTest::$pingAnswer;
            }
        });
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** One bundle action as this person. */
    private function act(User $u, string $bundle, string $action, string $scope = 'me')
    {
        return $this->actingAs($u)->postJson('/node/bundles/set', ['bundle' => $bundle, 'scope' => $scope, 'action' => $action]);
    }

    /** Is the tool on for this person right now, and who switched it off. A new catalog reads the saved switches. */
    private function tool(User $u, string $toolId): array
    {
        return app(ToolCatalog::class)->state($toolId, (string) $u->id);
    }

    private function installed(User $u, string $bundle): bool
    {
        return app(Bundles::class)->installed((string) $u->id, $bundle);
    }

    /** The lines of one list of a check, as text. */
    private function texts(array $check, string $list): array
    {
        return array_map(fn ($line) => is_array($line) ? $line['text'] : $line, $check[$list]);
    }

    public function test_every_bundle_names_real_toolkits_and_services_and_a_toolkit_is_in_one_bundle(): void
    {
        $seen = [];
        foreach (Bundles::CATALOG as $id => $bundle) {
            $this->assertNotSame('', $bundle['name'].$bundle['note'].$bundle['keeps'], $id);
            $this->assertNotEmpty($bundle['pages'], $id);
            foreach ($bundle['toolkits'] as $toolkit) {
                $this->assertArrayHasKey($toolkit, ToolCatalog::TOOLKITS, "$id names an unknown toolkit.");
                $this->assertArrayNotHasKey($toolkit, $seen, "The toolkit $toolkit is in two bundles.");
                $seen[$toolkit] = $id;
            }
            foreach ($bundle['connections'] as $group) {
                foreach ($group['providers'] as $provider) {
                    $this->assertNotNull(Integrations::provider($provider), "$id names an unknown service: $provider.");
                }
            }
        }
        foreach (Bundles::GUIDED as $provider) {
            $this->assertNotNull(Integrations::provider($provider));
        }
    }

    public function test_installing_a_bundle_switches_its_tools_on(): void
    {
        $dana = $this->person('dana@example.test');
        $uid = (string) $dana->id;
        // Dana switched the tasks toolkit and the journal tool off before.
        $catalog = app(ToolCatalog::class);
        $this->assertNull($catalog->setPerson($uid, 'toolkit', 'tasks', false));
        $this->assertNull($catalog->setPerson($uid, 'tool', 'journal', false));
        $this->assertSame(['on' => false, 'by' => 'person'], $this->tool($dana, 'tasks'));
        $this->assertSame(['on' => false, 'by' => 'person'], $this->tool($dana, 'journal'));
        $this->assertFalse($this->installed($dana, 'tasks_notes'));

        $this->act($dana, 'tasks_notes', 'install')->assertOk()->assertJsonPath('keeps', null);

        $this->assertTrue($this->installed($dana, 'tasks_notes'));
        $this->assertSame(['on' => true, 'by' => null], $this->tool($dana, 'tasks'));
        $this->assertSame(['on' => true, 'by' => null], $this->tool($dana, 'journal'));
        // The page shows the bundle as added, with its tools on and its pages.
        $this->get('/node/bundles')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Node/Bundles')
            ->has('sets', count(Bundles::CATALOG))
            ->where('sets.1.id', 'tasks_notes')->where('sets.1.installed', true)->where('sets.1.mine', 'installed')->where('sets.1.node', 'open')
            ->where('sets.1.tools.0.on', true)->where('sets.1.pages.0.href', '/workspace/tasks')
            ->where('sets.0.id', 'mail_calendar')->where('sets.0.installed', false));
        // Another person is not changed.
        $this->assertFalse($this->installed($this->person('sam@example.test'), 'tasks_notes'));
    }

    public function test_removing_a_bundle_switches_its_tools_off_and_keeps_the_data(): void
    {
        $dana = $this->person('dana@example.test');
        $uid = (string) $dana->id;
        $this->act($dana, 'mail_calendar', 'install')->assertOk();
        DB::table('personal_calendars')->insert(['id' => (string) Str::uuid(), 'user_id' => $uid, 'name' => 'Home', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $uid, 'provider' => 'media', 'enabled' => true,
            'config' => json_encode(['root_path' => '/srv/media']), 'created_at' => now(), 'updated_at' => now()]);
        $this->assertTrue($this->tool($dana, 'agenda')['on']);

        $this->act($dana, 'mail_calendar', 'remove')->assertOk()
            ->assertJsonPath('keeps', Bundles::CATALOG['mail_calendar']['keeps'])
            ->assertJsonPath('sets.0.installed', false)->assertJsonPath('sets.0.by', 'person');

        $this->assertFalse($this->installed($dana, 'mail_calendar'));
        $this->assertSame(['on' => false, 'by' => 'person'], $this->tool($dana, 'agenda'));
        $this->assertSame(['on' => false, 'by' => 'person'], $this->tool($dana, 'contacts'));
        // A tool of another bundle is not changed.
        $this->assertTrue($this->tool($dana, 'journal')['on']);
        // Nothing was deleted.
        $this->assertSame(1, DB::table('personal_calendars')->where('user_id', $uid)->count());
        $this->assertSame(1, DB::table('user_integrations')->where('user_id', $uid)->count());

        // Adding it again switches the tools back on.
        $this->act($dana, 'mail_calendar', 'install')->assertOk();
        $this->assertTrue($this->tool($dana, 'agenda')['on']);
    }

    public function test_the_check_names_a_missing_connection_and_a_service_that_does_not_answer(): void
    {
        $dana = $this->person('dana@example.test');
        $uid = (string) $dana->id;
        $this->act($dana, 'home_media', 'install')->assertOk();

        // No media folder is connected yet.
        $check = $this->actingAs($dana)->postJson('/node/bundles/check', ['bundle' => 'home_media'])->assertOk()->assertJsonCount(1, 'checks')->json('checks.0');
        $this->assertSame('home_media', $check['id']);
        $this->assertTrue($check['installed']);
        $this->assertFalse($check['ok']);
        $missing = collect($check['missing'])->firstWhere('kind', 'connection');
        $this->assertNotNull($missing);
        $this->assertStringContainsString('A media folder is not connected.', $missing['text']);
        // Lane setup-recipes (W-0561): every service has a guided setup, so the link opens it.
        $this->assertSame('/connections/services/media/setup', $missing['links'][0]['href']);
        // An optional connection is a note, not a fault.
        $this->assertStringContainsString('A screen or speaker is not connected.', implode(' ', $this->texts($check, 'notes')));
        $this->assertSame([], self::$pinged);

        // The folder is connected and answers.
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $uid, 'provider' => 'media', 'enabled' => true,
            'config' => json_encode(['root_path' => '/srv/media']), 'created_at' => now(), 'updated_at' => now()]);
        $check = $this->postJson('/node/bundles/check', ['bundle' => 'home_media'])->assertOk()->json('checks.0');
        $this->assertTrue($check['ok']);
        $this->assertSame([], $check['missing']);
        $this->assertContains('Media library answers.', $check['works']);
        $this->assertSame(['media'], self::$pinged);
        $this->assertSame('ok', DB::table('user_integrations')->where('user_id', $uid)->value('last_status'));

        // The folder stops answering.
        self::$pingAnswer = ['ok' => false, 'message' => 'That folder is not readable by the app.'];
        $check = $this->postJson('/node/bundles/check', ['bundle' => 'home_media'])->assertOk()->json('checks.0');
        $this->assertFalse($check['ok']);
        $service = collect($check['missing'])->firstWhere('kind', 'service');
        $this->assertSame('Media library does not answer. That folder is not readable by the app.', $service['text']);
        $this->assertSame('failed', DB::table('user_integrations')->where('user_id', $uid)->value('last_status'));

        // A check of every bundle answers for each one. A bundle that is not added says so and asks no service.
        self::$pinged = [];
        $all = $this->postJson('/node/bundles/check', [])->assertOk()->assertJsonCount(count(Bundles::CATALOG), 'checks')->json('checks');
        $care = collect($all)->firstWhere('id', 'node_care');
        $this->assertFalse($care['installed']);
        $this->assertSame('not-added', $care['missing'][0]['kind']);
        // A service with a guided setup links to it.
        $this->assertSame('/connections/services/zabbix/setup', collect($care['notes'])->firstWhere('kind', 'connection')['links'][0]['href']);
        $this->assertSame(['media'], self::$pinged);

        $this->postJson('/node/bundles/check', ['bundle' => 'no_such_bundle'])->assertNotFound();
    }

    public function test_the_node_limit_beats_a_persons_install(): void
    {
        $operator = $this->person('op@example.test', true);
        $dana = $this->person('dana@example.test');
        $sam = $this->person('sam@example.test');
        $this->act($dana, 'tasks_notes', 'install')->assertOk();
        $this->assertTrue($this->installed($dana, 'tasks_notes'));

        // Only the operator chooses for the node.
        $this->act($dana, 'tasks_notes', 'block', 'node')->assertForbidden();
        $this->act($operator, 'tasks_notes', 'block', 'node')->assertOk();

        // Dana's own install stays saved, and the node's block wins.
        $this->assertSame('installed', DB::table('node_bundles')->where(['owner' => (string) $dana->id, 'bundle' => 'tasks_notes'])->value('state'));
        $this->assertFalse($this->installed($dana, 'tasks_notes'));
        $this->assertSame(['on' => false, 'by' => 'node'], $this->tool($dana, 'tasks'));
        $this->assertSame(['on' => false, 'by' => 'node'], $this->tool($dana, 'journal'));
        $this->act($dana, 'tasks_notes', 'install')->assertStatus(422)->assertJsonPath('message', 'This box does not allow this bundle.');
        $this->act($sam, 'tasks_notes', 'install')->assertStatus(422);
        $check = $this->actingAs($dana)->postJson('/node/bundles/check', ['bundle' => 'tasks_notes'])->assertOk()->json('checks.0');
        $this->assertFalse($check['ok']);
        $this->assertSame('node', $check['missing'][0]['kind']);

        // The operator leaves the choice to each person again. Dana's install counts again.
        $this->act($operator, 'tasks_notes', 'open', 'node')->assertOk();
        $this->assertTrue($this->installed($dana, 'tasks_notes'));
        $this->assertTrue($this->tool($dana, 'tasks')['on']);
        $this->assertFalse($this->installed($sam, 'tasks_notes'));

        // The operator adds it for everyone. A person who made no choice has it. A person may still remove it.
        $this->act($operator, 'tasks_notes', 'install', 'node')->assertOk();
        $this->assertTrue($this->installed($sam, 'tasks_notes'));
        $this->act($sam, 'tasks_notes', 'remove')->assertOk();
        $this->assertFalse($this->installed($sam, 'tasks_notes'));
        $this->assertSame(['on' => false, 'by' => 'person'], $this->tool($sam, 'tasks'));
        $this->assertTrue($this->installed($dana, 'tasks_notes'));
    }

    public function test_a_guest_and_a_wrong_request_change_nothing(): void
    {
        $this->postJson('/node/bundles/set', ['bundle' => 'tasks_notes', 'scope' => 'me', 'action' => 'install'])->assertUnauthorized();
        $this->postJson('/node/bundles/check', [])->assertUnauthorized();

        $dana = $this->person('dana@example.test');
        $this->act($dana, 'no_such_bundle', 'install')->assertNotFound();
        $this->act($dana, 'tasks_notes', 'block')->assertStatus(422);
        $this->act($dana, 'tasks_notes', 'destroy')->assertStatus(422);
        $this->assertSame(0, DB::table('node_bundles')->count());
    }

    /** Wave R: each line of the check is a sentence in the language of the reader. */
    public function test_the_check_answers_in_the_language_of_the_reader(): void
    {
        $dana = $this->person('dana@example.test');
        $uid = (string) $dana->id;
        $this->act($dana, 'home_media', 'install')->assertOk();
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $uid, 'provider' => 'media', 'enabled' => true,
            'config' => json_encode(['root_path' => '/srv/media']), 'created_at' => now(), 'updated_at' => now()]);
        self::$pingAnswer = ['ok' => true, 'message' => ''];
        $this->inXx();
        $check = app(\App\Services\Node\Bundles::class)->check($uid, 'home_media')[0];
        $this->assertContains('xx xx Media library answers.', $check['works']);
        foreach ($check['works'] as $line) {
            $this->assertStringStartsWith('xx ', $line);
        }
        self::$pingAnswer = ['ok' => false, 'message' => ''];
        $check = app(\App\Services\Node\Bundles::class)->check($uid, 'home_media')[0];
        $this->assertSame('xx Connected services', collect($check['missing'])->firstWhere('kind', 'service')['links'][0]['name']);
    }
}
