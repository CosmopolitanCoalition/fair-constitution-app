<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * W-0610 - the installer and the first run do not ask for a map-data folder.
 *
 * The installer scripts carry no question about a map-data folder. Every page of the personal
 * first run, and the first two pages of the community path, carry no folder field. The map data
 * comes from the map data section of the "What runs where" page (MapSourcesTest).
 * Runs on the sqlite fixture connection with the same tables as PersonalFirstRunTest.
 */
class MapSourcesFirstRunTest extends TestCase
{
    /** True when this test made the migrations table, so it removes it again. */
    private bool $madeMigrationsTable = false;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('jurisdictions');
        Schema::dropIfExists('operator_accounts');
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
            $t->string('locale')->default('en');
            $t->timestampTz('terms_accepted_at')->nullable();
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('instance_settings');
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->default('Unnamed Instance');
            $t->string('map_mode')->nullable();
            $t->string('time_mode')->nullable();
            $t->integer('setup_step_completed')->default(0);
            $t->string('setup_mode')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->text('setup_completion_notes')->nullable();
            $t->text('hosted_node_types')->nullable();
            $t->text('node_scopes')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        (require base_path('database/migrations/2026_12_17_100000_instance_settings_first_run.php'))->up();

        // The setup entry page first asks whether every database update is applied. Record them all as applied.
        $repository = app('migrator')->getRepository();
        if (! $repository->repositoryExists()) {
            $repository->createRepository();
            $this->madeMigrationsTable = true;
        }
        DB::table('migrations')->delete();
        foreach (array_keys(app('migrator')->getMigrationFiles([database_path('migrations')])) as $name) {
            $repository->log($name, 1);
        }

        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function tearDown(): void
    {
        if ($this->madeMigrationsTable) {
            Schema::dropIfExists('migrations');
        }
        parent::tearDown();
    }

    /**
     * Every prop name of a page, at every depth.
     *
     * @return list<string>
     */
    private function propNames(array $props): array
    {
        $names = [];
        foreach ($props as $key => $value) {
            if (is_string($key)) {
                $names[] = $key;
            }
            if (is_array($value)) {
                $names = array_merge($names, $this->propNames($value));
            }
        }

        return $names;
    }

    /** The page has no prop that asks for a map-data folder. */
    private function assertNoFolderProp(string $url): void
    {
        $props = $this->get($url)->assertOk()->viewData('page')['props'];
        foreach ($this->propNames($props) as $name) {
            $this->assertDoesNotMatchRegularExpression('/archive|folder|map_data|data_root|geodata/i', $name, "$url has the prop $name");
        }
    }

    public function test_the_personal_first_run_never_asks_for_a_map_data_folder(): void
    {
        $this->assertNoFolderProp('/setup/personal/purpose');
        $this->postJson('/api/setup/personal/purpose', ['uses' => [], 'community' => false])->assertOk();
        $this->assertNoFolderProp('/setup/personal/check');
        $this->assertNoFolderProp('/setup/personal/owner');
        $this->postJson('/api/setup/personal/owner', [
            'name' => 'Olive Owner', 'email' => 'owner@example.test', 'password' => 'a-long-test-phrase', 'password_confirmation' => 'a-long-test-phrase',
        ])->assertOk();
        $this->actingAs(User::query()->where('email', 'owner@example.test')->firstOrFail());
        $this->assertNoFolderProp('/setup/personal/profile');
        $this->postJson('/api/setup/personal/profile', ['node_name' => 'Home', 'timezone' => 'UTC', 'locale' => 'en'])->assertOk();
        $this->assertNoFolderProp('/setup/personal/finish');
        $this->postJson('/api/setup/personal/finish')->assertOk();
        $this->assertNotNull(DB::table('instance_settings')->value('setup_completed_at'));
    }

    public function test_the_community_choice_reaches_its_check_page_with_no_folder_question(): void
    {
        $this->postJson('/api/setup/personal/purpose', ['uses' => [], 'community' => true])->assertOk();
        $this->assertNoFolderProp('/setup/personal/check');
    }

    public function test_the_installers_do_not_ask_for_a_map_data_folder(): void
    {
        $sh = file_get_contents(base_path('get-started.sh'));
        $ps = file_get_contents(base_path('get-started.ps1'));
        $this->assertIsString($sh);
        $this->assertIsString($ps);

        // The question and its prompt are gone from both scripts.
        foreach ([$sh, $ps] as $script) {
            $this->assertStringNotContainsStringIgnoringCase('Map data folder', $script);
            $this->assertStringNotContainsString('tell me the', $script);
        }
        // The function that set the folder asks nothing: no prompt call inside it.
        $this->assertMatchesRegularExpression('/configure_map_data\(\) \{(.*?)\n\}/s', $sh);
        preg_match('/configure_map_data\(\) \{(.*?)\n\}/s', $sh, $m);
        $this->assertStringNotContainsString('ask ', $m[1]);
        $this->assertStringNotContainsString('/dev/tty', $m[1]);
        preg_match('/function Configure-MapData\(\[bool\]\$firstRun\) \{(.*?)\r?\n\}/s', $ps, $m);
        $this->assertNotEmpty($m);
        $this->assertDoesNotMatchRegularExpression('/\bAsk\b|Read-Host/', $m[1]);
        // The installer names the map data section instead.
        $this->assertStringContainsString('What runs where, Map data', $sh);
        $this->assertStringContainsString('What runs where, Map data', $ps);
    }
}
