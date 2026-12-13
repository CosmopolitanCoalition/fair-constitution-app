<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Node\NodeChoices;
use App\Support\ThemeChoice;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0583 - the theme choice of a person: light, dark, or follow the device.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class ThemeChoiceTest extends TestCase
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
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        (require base_path('database/migrations/2026_11_04_200000_create_node_choices_table.php'))->up();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** The "theme" prop every page receives, worked out for one person or for a guest. */
    private function sharedTheme(?User $user): ?string
    {
        $request = Request::create('/settings', 'GET');
        $request->setUserResolver(fn () => $user);
        // The test switches the middleware off for requests, so the class is made by hand here.
        $props = (new HandleInertiaRequests)->share($request);
        $this->assertArrayHasKey('theme', $props);

        return value($props['theme']);
    }

    public function test_a_person_starts_on_follow_the_device_and_saves_a_choice(): void
    {
        $ann = $this->person('ann@example.test');
        $this->assertSame('device', ThemeChoice::for($ann->id));

        $this->actingAs($ann)->putJson('/settings/theme', ['theme' => 'light'])->assertOk()->assertJson(['theme' => 'light']);
        $this->assertSame('light', ThemeChoice::for($ann->id));

        $this->actingAs($ann)->putJson('/settings/theme', ['theme' => 'dark'])->assertOk();
        $this->assertSame('dark', ThemeChoice::for($ann->id));
        // One row holds the choice, however many times it changes.
        $this->assertSame(1, DB::table('node_choices')->where('user_id', $ann->id)->where('key', 'display')->count());

        $this->actingAs($ann)->putJson('/settings/theme', ['theme' => 'device'])->assertOk();
        $this->assertSame('device', ThemeChoice::for($ann->id));
    }

    public function test_a_value_that_is_not_one_of_the_three_is_refused(): void
    {
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->putJson('/settings/theme', ['theme' => 'blue'])->assertStatus(422);
        $this->actingAs($ann)->putJson('/settings/theme', [])->assertStatus(422);
        $this->assertSame('device', ThemeChoice::for($ann->id));
        $this->assertSame(0, DB::table('node_choices')->count());
    }

    public function test_a_page_form_save_goes_back_to_the_page(): void
    {
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->from('/settings')->put('/settings/theme', ['theme' => 'light'])->assertStatus(303)->assertRedirect('/settings');
        $this->assertSame('light', ThemeChoice::for($ann->id));
    }

    public function test_the_choice_is_shared_on_every_page_and_each_person_has_their_own(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $this->actingAs($ann)->putJson('/settings/theme', ['theme' => 'light'])->assertOk();

        $this->assertSame('light', $this->sharedTheme($ann));
        $this->assertSame('device', $this->sharedTheme($bo));
        // The page root gets the chosen theme. Follow the device writes nothing.
        $this->assertSame('light', ThemeChoice::stamp($this->sharedTheme($ann)));
        $this->assertNull(ThemeChoice::stamp($this->sharedTheme($bo)));
        $this->assertSame('dark', ThemeChoice::stamp('dark'));
        $this->assertNull(ThemeChoice::stamp('device'));
        $this->assertNull(ThemeChoice::stamp('blue'));
    }

    public function test_the_choice_survives_sign_out_and_sign_in(): void
    {
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->putJson('/settings/theme', ['theme' => 'light'])->assertOk();

        // Sign out: the next request has nobody.
        app('auth')->forgetGuards();
        $this->putJson('/settings/theme', ['theme' => 'dark'])->assertUnauthorized();
        $this->assertNull($this->sharedTheme(null));

        // Sign in again, as on a second device: the choice is still there.
        $again = User::query()->findOrFail($ann->id);
        $this->assertSame('light', $this->sharedTheme($again));
        $this->actingAs($again)->putJson('/settings/theme', ['theme' => 'light'])->assertOk()->assertJson(['theme' => 'light']);
        $this->assertSame('light', ThemeChoice::for($ann->id));
    }

    public function test_a_guest_gets_no_choice_and_cannot_save_one(): void
    {
        $this->assertNull($this->sharedTheme(null));
        $this->assertNull(ThemeChoice::shared(null));
        $this->assertNull(ThemeChoice::stamp(null));
        $this->assertSame('device', ThemeChoice::for(null));

        $this->putJson('/settings/theme', ['theme' => 'light'])->assertUnauthorized();
        $this->put('/settings/theme', ['theme' => 'light'])->assertRedirect('/login');
        $this->assertSame(0, DB::table('node_choices')->count());
    }

    public function test_a_broken_saved_value_reads_as_follow_the_device_and_other_display_values_are_kept(): void
    {
        $ann = $this->person('ann@example.test');
        $choices = app(NodeChoices::class);
        $choices->put($ann->id, 'display', ['theme' => 'neon', 'other' => 'kept']);
        $this->assertSame('device', ThemeChoice::for($ann->id));

        ThemeChoice::save($ann->id, 'dark');
        $this->assertSame(['theme' => 'dark', 'other' => 'kept'], $choices->one($ann->id, 'display'));
        $this->assertNull($choices->one($ann->id, 'voice'));
    }

    public function test_a_box_with_no_choices_table_follows_the_device(): void
    {
        $ann = $this->person('ann@example.test');
        Schema::dropIfExists('node_choices');
        $this->assertSame('device', ThemeChoice::for($ann->id));
        $this->assertSame('device', $this->sharedTheme($ann));
    }
}
