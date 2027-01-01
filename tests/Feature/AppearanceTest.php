<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Node\NodeChoices;
use App\Support\Appearance;
use App\Support\ThemeChoice;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane A0 - how the app looks: the person's choices, the box default, GET/PUT /settings/appearance,
 * the shared prop and the root attributes. Runs on the sqlite fixture connection with minimal tables.
 */
class AppearanceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('node_choices');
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
        Schema::dropIfExists('instance_settings');
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Test box', 'created_at' => now(), 'updated_at' => now()]);
        (require base_path('database/migrations/2026_11_04_200000_create_node_choices_table.php'))->up();
        (require base_path('database/migrations/2027_01_09_130000_add_box_choices_to_instance_settings.php'))->up();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('instance_settings');
        parent::tearDown();
    }

    private function person(string $email, bool $owner = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $owner, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** The shared props every page receives, worked out for one person or a guest. */
    private function shared(?User $user, array $session = []): array
    {
        $request = Request::create('/settings', 'GET');
        $store = new \Illuminate\Session\Store('test', new \Illuminate\Session\ArraySessionHandler(10));
        foreach ($session as $key => $value) {
            $store->put($key, $value);
        }
        $request->setLaravelSession($store);
        $request->setUserResolver(fn () => $user);
        $props = (new HandleInertiaRequests)->share($request);

        return ['theme' => value($props['theme']), 'appearance' => value($props['appearance'])];
    }

    public function test_a_person_starts_on_the_defaults_and_saves_each_field(): void
    {
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->getJson('/settings/appearance')->assertOk()
            ->assertJsonPath('chosen', [])
            ->assertJsonPath('values', Appearance::DEFAULTS)
            ->assertJsonPath('options.scheme', ['standard', 'blue-orange', 'magenta-teal', 'shades'])
            ->assertJsonPath('can_set_box', false);

        $this->actingAs($ann)->putJson('/settings/appearance', ['contrast' => 'high', 'scheme' => 'shades'])->assertOk()
            ->assertJsonPath('chosen', ['contrast' => 'high', 'scheme' => 'shades'])
            ->assertJsonPath('values.text', 'normal');
        $this->actingAs($ann)->putJson('/settings/appearance', ['text' => 'largest', 'theme' => 'light'])->assertOk();
        $this->assertSame(['theme' => 'light', 'contrast' => 'high', 'scheme' => 'shades', 'text' => 'largest', 'clock' => 'language', 'units' => 'metric'], Appearance::effective($ann->id));
        // One row holds every look choice, and the theme is the one ThemeChoice reads.
        $this->assertSame(1, DB::table('node_choices')->where('user_id', $ann->id)->where('key', 'display')->count());
        $this->assertSame('light', ThemeChoice::for($ann->id));

        // Null removes a choice: the default applies again.
        $this->actingAs($ann)->putJson('/settings/appearance', ['scheme' => null])->assertOk()->assertJsonPath('values.scheme', 'standard');
        $this->assertArrayNotHasKey('scheme', Appearance::personal($ann->id));
    }

    public function test_values_outside_the_lists_are_refused_and_nothing_is_saved(): void
    {
        $ann = $this->person('ann@example.test');
        foreach ([['theme' => 'blue'], ['contrast' => 'max'], ['scheme' => 'rg'], ['text' => 'huge'], ['text' => 2], []] as $body) {
            $this->actingAs($ann)->putJson('/settings/appearance', $body)->assertStatus(422);
        }
        $this->assertSame(0, DB::table('node_choices')->count());
    }

    public function test_the_time_zone_goes_on_the_record_and_only_the_owner_sets_the_clock_of_the_box(): void
    {
        $dir = sys_get_temp_dir().'/clock-'.Str::random(8);
        mkdir($dir);
        config(['box_control.dir' => $dir]);
        $engine = \Mockery::mock(\App\Domain\Engine\ConstitutionalEngine::class);
        $engine->shouldReceive('file')->twice()->andReturnUsing(function ($form, $user, $payload) {
            $this->assertSame('F-IND-002', $form);
            DB::table('users')->where('id', $user->id)->update($payload);

            return (new \ReflectionClass(\App\Domain\Engine\EngineResult::class))->newInstanceWithoutConstructor();
        });
        $this->app->instance(\App\Domain\Engine\ConstitutionalEngine::class, $engine);
        $url = '/settings/appearance/clock';
        $this->putJson($url, ['timezone' => 'Europe/Rome'])->assertUnauthorized();
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->putJson($url, ['timezone' => 'Europe/Nowhere'])->assertStatus(422);
        $this->actingAs($ann)->putJson($url, ['timezone' => 'Europe/Rome', 'box' => true])->assertForbidden();
        $this->actingAs($ann)->putJson($url, ['timezone' => 'Europe/Rome'])->assertOk()->assertJsonPath('zone', 'Europe/Rome')->assertJsonPath('box_zone', null);
        $this->assertFileDoesNotExist($dir.'/zone-ask.json');

        file_put_contents($dir.'/corner.json', json_encode(['zone' => 'Etc/UTC']));
        $op = $this->person('op@example.test', true);
        $this->actingAs($op)->putJson($url, ['timezone' => 'America/New_York', 'box' => true])->assertOk()->assertJsonPath('box_zone', 'Etc/UTC');
        $this->assertSame(['zone' => 'America/New_York'], json_decode((string) file_get_contents($dir.'/zone-ask.json'), true));
        array_map('unlink', glob($dir.'/*'));
        rmdir($dir);
    }

    public function test_a_guest_cannot_read_or_save(): void
    {
        $this->getJson('/settings/appearance')->assertUnauthorized();
        $this->putJson('/settings/appearance', ['scheme' => 'shades'])->assertUnauthorized();
        $this->putJson('/settings/appearance/box', ['scheme' => 'shades'])->assertUnauthorized();
        $this->assertSame([], Appearance::box());
    }

    public function test_each_person_has_their_own_choices(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $this->actingAs($ann)->putJson('/settings/appearance', ['scheme' => 'blue-orange', 'text' => 'large'])->assertOk();
        $this->actingAs($bo)->putJson('/settings/appearance', ['scheme' => 'magenta-teal'])->assertOk();

        $this->assertSame(['scheme' => 'blue-orange', 'text' => 'large'], Appearance::personal($ann->id));
        $this->assertSame(['scheme' => 'magenta-teal'], Appearance::personal($bo->id));
        $this->assertSame('large', $this->shared($ann)['appearance']['values']['text']);
        $this->assertSame('normal', $this->shared($bo)['appearance']['values']['text']);
        $this->actingAs($bo)->getJson('/settings/appearance')->assertJsonPath('chosen', ['scheme' => 'magenta-teal']);
    }

    public function test_the_box_default_is_set_by_the_owner_only_and_fills_what_a_person_did_not_choose(): void
    {
        $owner = $this->person('owner@example.test', true);
        $ann = $this->person('ann@example.test');

        $this->actingAs($ann)->putJson('/settings/appearance/box', ['text' => 'large'])->assertForbidden();
        $this->assertSame([], Appearance::box());

        $this->actingAs($owner)->getJson('/settings/appearance')->assertJsonPath('can_set_box', true);
        $this->actingAs($owner)->putJson('/settings/appearance/box', ['text' => 'large', 'theme' => 'light'])->assertOk()
            ->assertJsonPath('box', ['theme' => 'light', 'text' => 'large']);
        $this->actingAs($owner)->putJson('/settings/appearance/box', ['scheme' => 'nope'])->assertStatus(422);

        // A person with no choice gets the box default; a person's own choice wins over it.
        $this->assertSame('large', Appearance::effective($ann->id)['text']);
        $this->actingAs($ann)->putJson('/settings/appearance', ['text' => 'normal'])->assertOk();
        $this->assertSame('normal', Appearance::effective($ann->id)['text']);
        $this->assertSame('light', Appearance::effective($ann->id)['theme']);

        // A guest gets the box default too, and its theme as the shared theme prop.
        $guest = $this->shared(null);
        $this->assertSame('large', $guest['appearance']['values']['text']);
        $this->assertSame([], $guest['appearance']['chosen']);
        $this->assertSame('light', $guest['theme']);

        // Null clears a field of the box default.
        $this->actingAs($owner)->putJson('/settings/appearance/box', ['text' => null, 'theme' => null])->assertOk()->assertJsonPath('box', []);
        $this->assertNull($this->shared(null)['theme']);
        $this->assertSame([], Appearance::box());
    }

    public function test_a_shared_display_without_a_person_uses_the_box_default_and_stays_dark(): void
    {
        $owner = $this->person('owner@example.test', true);
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->putJson('/settings/appearance', ['scheme' => 'shades', 'theme' => 'light'])->assertOk();
        Appearance::saveBox(['contrast' => 'high']);

        // A guest on the display: the person's choices do not show.
        $display = $this->shared($ann, ['kiosk' => true, 'display.mode' => 'guest']);
        $this->assertTrue($display['appearance']['display']);
        $this->assertSame([], $display['appearance']['chosen']);
        $this->assertSame('standard', $display['appearance']['values']['scheme']);
        $this->assertSame('high', $display['appearance']['values']['contrast']);
        $this->assertSame('dark', $display['theme']);

        // The member who opened the display sees their own choices.
        $mine = $this->shared($ann, ['kiosk' => true]);
        $this->assertSame('shades', $mine['appearance']['values']['scheme']);
        $this->assertSame('light', $mine['theme']);
        $this->assertSame('dark', $this->shared($owner, ['kiosk' => true])['theme']);
    }

    public function test_the_root_attributes_carry_the_values_and_the_chosen_fields(): void
    {
        $attrs = Appearance::rootAttributes(['values' => ['theme' => 'light', 'contrast' => 'high', 'scheme' => 'shades', 'text' => 'largest'], 'chosen' => ['scheme' => 'shades'], 'display' => false]);
        $this->assertSame(['data-theme' => 'light', 'data-contrast' => 'high', 'data-scheme' => 'shades', 'data-text' => 'largest', 'data-appearance-chosen' => 'scheme'], $attrs);

        $plain = Appearance::rootAttributes(null);
        $this->assertArrayNotHasKey('data-theme', $plain);
        $this->assertSame('standard', $plain['data-scheme']);

        $display = Appearance::rootAttributes(['values' => ['scheme' => '"><script>'], 'display' => true]);
        $this->assertSame('standard', $display['data-scheme']);
        $this->assertSame('true', $display['data-appearance-display']);
    }

    public function test_other_display_values_are_kept_and_a_broken_saved_value_is_ignored(): void
    {
        $ann = $this->person('ann@example.test');
        app(NodeChoices::class)->put($ann->id, 'display', ['theme' => 'dark', 'scheme' => 'neon', 'other' => 'kept']);
        $this->assertSame(['theme' => 'dark'], Appearance::personal($ann->id));
        Appearance::savePersonal($ann->id, ['text' => 'large']);
        $this->assertSame(['theme' => 'dark', 'scheme' => 'neon', 'other' => 'kept', 'text' => 'large'], app(NodeChoices::class)->one($ann->id, 'display'));
    }

    public function test_a_box_without_the_tables_reads_the_defaults(): void
    {
        $ann = $this->person('ann@example.test');
        Schema::dropIfExists('node_choices');
        Schema::dropIfExists('instance_settings');
        $this->assertSame(Appearance::DEFAULTS, Appearance::effective($ann->id));
        $this->assertFalse(Appearance::saveBox(['text' => 'large']));
        $this->assertSame('device', $this->shared($ann)['theme']);
    }
}
