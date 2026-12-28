<?php

namespace Tests\Feature\FirstStart;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Services\Flows\BoxClaim;
use App\Services\Flows\FlowRegistry;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\FirstStart\Concerns\OnTheFlowEngine;
use Tests\TestCase;

/**
 * The first start goes on, on a phone (BoxClaim: offer, takeOver, goOnHere). Runs on the sqlite
 * fixture connection with minimal users, settings and choices tables.
 */
class FirstStartHandoverTest extends TestCase
{
    use OnTheFlowEngine;

    private const LAN = 'http://192.168.1.20:8080';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['node_choices', 'operator_accounts', 'users', 'instance_settings'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->boolean('is_operator')->default(false);
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->default('Unnamed Instance');
            $t->integer('setup_step_completed')->default(0);
            $t->string('setup_mode')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        (require base_path('database/migrations/2026_12_17_100000_instance_settings_first_run.php'))->up();
        (require base_path('database/migrations/2027_01_09_130000_add_box_choices_to_instance_settings.php'))->up();
        (require base_path('database/migrations/2026_11_04_200000_create_node_choices_table.php'))->up();
        $this->fsTables();
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        $this->app->instance(FlowRegistry::class, new FlowRegistry(resource_path('flows')));
        config(['cga.lan_url' => self::LAN]);
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
        $this->withoutVite();
        $this->withCredentials();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function tearDown(): void
    {
        $this->fsDropTables();
        parent::tearDown();
    }

    private function offer(array $headers = []): ?string
    {
        $url = $this->postJson(self::FS.'/handover', [], $headers)->assertOk()->json('url');

        return $url === null ? null : Str::after($url, '#');
    }

    private function take(string $code, array $headers = []): TestResponse
    {
        return $this->postJson(self::FS.'/handover/take', ['code' => $code], $headers);
    }

    private function token(): string
    {
        return (string) $this->app['session']->get(BoxClaim::SESSION);
    }

    /** The next requests come from the device with this token (its cookie). */
    private function device(string $token): void
    {
        $this->fsSecondDevice();
        $this->withCookie(BoxClaim::COOKIE, $token);
    }

    public function test_the_holder_offers_a_code_and_a_home_device_takes_the_run_at_once(): void
    {
        $this->fsAnswer('look', ['theme' => 'dark'])->assertOk();
        $box = $this->token();
        $res = $this->postJson(self::FS.'/handover')->assertOk()->assertJsonPath('seconds', 600);
        $this->assertMatchesRegularExpression('~^'.preg_quote(self::LAN, '~').'/first-start#[2-9A-HJKMNP-Z]{8}$~', $res->json('url'));
        $code = Str::after($res->json('url'), '#');
        $row = $this->fsRun('box');
        $this->assertSame(hash('sha256', $code), $row->handover_hash, 'the run keeps the hash only');
        $this->assertSame(hash('sha256', $box), $row->claim_hash, 'an offer changes no claim');

        // The phone: held out before, in at once with the code (typed in small letters here).
        $this->fsSecondDevice();
        $this->fsState()->assertStatus(423);
        $this->take(strtolower($code))->assertOk();
        $this->fsState()->assertOk()->assertJsonPath('answers.look.theme', 'dark');
        $this->fsAnswer('look', ['theme' => 'light'])->assertOk();
        $phone = $this->token();
        // The phone offers no code of its own: the first screen keeps its way back.
        $this->assertNull($this->offer());

        // The code works once.
        $this->fsSecondDevice();
        $this->take($code)->assertStatus(422);
        $this->postJson(self::FS.'/handover/back')->assertStatus(423);
        $this->get('/first-start')->assertInertia(fn (Assert $p) => $p->component('Flows/Held', false)->where('go_on_here', false)->etc());

        // The screen of the box: it reads nothing, says where the setup goes on, and may take it back at once.
        $this->device($box);
        $this->fsState()->assertStatus(423);
        $this->fsAnswer('look', ['theme' => 'dark'])->assertStatus(423);
        $this->get('/first-start')->assertInertia(fn (Assert $p) => $p->component('Flows/Held', false)->where('go_on_here', true)->etc());
        $this->postJson(self::FS.'/handover/back')->assertOk();
        $this->fsState()->assertOk()->assertJsonPath('answers.look.theme', 'light');
        $again = $this->offer();
        $this->assertNotNull($again);

        // The phone is out until it scans the new code.
        $this->device($phone);
        $this->fsState()->assertStatus(423);
        $this->take($again)->assertOk();
        $this->fsState()->assertOk();
    }

    public function test_a_run_with_no_claim_is_offered_without_taking_it_and_the_offering_screen_may_go_on(): void
    {
        $code = $this->offer();
        $box = $this->token();
        $this->assertNull($this->fsRun('box')->claim_hash);

        // Another screen does not take the place of the first one while its code works.
        $this->fsSecondDevice();
        $this->assertNull($this->offer());

        // A phone that opened the plain address and began: the box's screen still has its way back.
        $this->fsAnswer('look', ['theme' => 'dark'])->assertOk();
        $this->device($box);
        $this->fsState()->assertStatus(423);
        $this->postJson(self::FS.'/handover/back')->assertOk();
        $this->fsState()->assertOk();
        $this->take((string) $code)->assertStatus(422);
    }

    public function test_the_offering_screen_keeps_its_way_back_when_it_makes_the_first_change_itself(): void
    {
        $code = (string) $this->offer();
        $box = $this->token();
        $this->fsAnswer('look', ['theme' => 'dark'])->assertOk();
        $this->assertSame($box, $this->token());
        $this->fsSecondDevice();
        $this->take($code)->assertOk();
        $this->device($box);
        $this->postJson(self::FS.'/handover/back')->assertOk();
    }

    public function test_a_wrong_or_old_code_and_a_device_outside_are_refused(): void
    {
        $code = (string) $this->offer();
        $before = (array) $this->fsRun('box');
        $this->fsSecondDevice();
        $this->take('AAAAAAAA')->assertStatus(422);
        $this->take($code, ['CF-Ray' => 'abc'])->assertStatus(422);
        $this->take($code, ['X-Forwarded-For' => '203.0.113.9'])->assertStatus(422);
        $this->assertSame($before, (array) $this->fsRun('box'), 'a refusal changes nothing');
        DB::table('flow_runs')->update(['handover_ends_at' => now()->subSecond()]);
        $this->take($code)->assertStatus(422);
        $this->assertNull($this->fsRun('box')->claim_hash);

        // A device outside gets no code, also when it holds the run.
        DB::table('flow_runs')->update(BoxClaim::cleared());
        $this->assertNull($this->offer(['CF-Ray' => 'abc']));
        $this->putJson(self::FS.'/answer', ['step' => 'look', 'answer' => (object) ['theme' => 'dark']], ['CF-Ray' => 'abc'])->assertOk();
        $this->assertNull($this->offer(['CF-Ray' => 'abc']));
    }

    public function test_a_box_with_no_home_network_address_shows_no_code(): void
    {
        config(['cga.lan_url' => '']);
        $this->assertNull($this->offer());
        $this->assertNull($this->fsRun('box')?->handover_hash);
    }

    public function test_the_migration_adds_the_columns_to_a_table_made_before(): void
    {
        $migration = require base_path('database/migrations/2026_12_28_160000_flow_runs_hand_over_to_a_phone.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('flow_runs', 'handover_hash'));
        // The setup itself works before the database update; only the code is missing.
        $this->fsAnswer('look', ['theme' => 'dark'])->assertOk();
        $this->assertNull($this->offer());
        $migration->up();
        $migration->up();
        $this->assertNotNull($this->offer());
    }
}
