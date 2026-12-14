<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Node\NodeKits;
use App\Support\LightInstall;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Light install (light-install lane, W-0722): on a box the light installer set up, the
 * community part is dormant. Its page says so in one sentence and lists how to wake it on a
 * bigger computer; the node page's community row says the same. A full install says nothing
 * of the kind. Runs on the sqlite fixture connection with a minimal users table.
 */
class LightInstallDormantTest extends TestCase
{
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
        // The one settings row of the node, with only the columns the node profile reads.
        Schema::dropIfExists('instance_settings');
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->text('hosted_node_types')->nullable();
            $t->text('node_scopes')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    public function test_the_dormant_community_page_renders_its_sentence_on_a_light_install(): void
    {
        config(['light_install.profile' => 'light', 'light_install.bound_mb' => '8760', 'light_install.version' => '1.4.0']);

        $this->actingAs($this->person('ann@example.test'))->get('/node/community-dormant')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Node/CommunityDormant')
                ->where('dormant', true)
                ->where('sentence', LightInstall::SENTENCE)
                ->where('wake_gb', 9)
                ->where('version', '1.4.0')
                ->where('steps.1.command', './get-started.sh')
                ->where('steps.3.command', './get-started.sh --full'));

        $this->assertStringContainsString('Hosting a community is dormant on this box.', LightInstall::SENTENCE);
    }

    public function test_a_full_install_says_the_community_part_is_not_dormant(): void
    {
        config(['light_install.profile' => 'full']);

        $this->actingAs($this->person('bo@example.test'))->get('/node/community-dormant')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Node/CommunityDormant')
                ->where('dormant', false)
                ->where('sentence', '')
                ->where('steps', []));
    }

    public function test_the_page_needs_a_signed_in_person(): void
    {
        config(['light_install.profile' => 'light']);

        $this->get('/node/community-dormant')->assertRedirect();
    }

    public function test_the_node_page_row_of_the_community_kit_says_it_is_dormant(): void
    {
        config(['light_install.profile' => 'light']);
        $rows = collect(app(NodeKits::class)->rows())->keyBy('id');

        $this->assertTrue($rows['community']['dormant']);
        $this->assertSame(LightInstall::SENTENCE, $rows['community']['note']);
        $this->assertSame('/node/community-dormant', $rows['community']['wake_href']);
        $this->assertSame([], $rows['community']['services'], 'no chat or voice container step on a light box');
        $this->assertFalse($rows['household']['dormant']);

        config(['light_install.profile' => 'full']);
        $this->assertFalse(collect(app(NodeKits::class)->rows())->keyBy('id')['community']['dormant']);
    }
}
