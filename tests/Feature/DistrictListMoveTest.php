<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Work row W-0931: the list way to move a child place from one district to another files the same
 * act as the desktop editor (PATCH /api/legislatures/{id}/districts/{district}/members with "add"),
 * so the same server checks run: the map editor gate first, then the handler.
 *
 * Runs on the sqlite fixture connection with minimal tables. The seat numbers of a filed move are
 * worked out by the handler with PostGIS (LegislatureController::recomputeDistrict), so that part
 * is not run here. The list, its keys and its seat effect are pinned in tests/js/districtMoves.test.mjs.
 */
class DistrictListMoveTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['users', 'legislatures', 'election_boards', 'legislature_districts'] as $t) {
            Schema::dropIfExists($t);
        }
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
        Schema::create('legislatures', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('election_boards', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('legislature_districts', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id');
            $t->softDeletesTz();
        });
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'),
            'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    public function test_a_move_from_the_list_passes_the_same_server_checks_as_the_desktop_editor(): void
    {
        $legislature = (string) Str::uuid();
        DB::table('legislatures')->insert(['id' => $legislature, 'jurisdiction_id' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        $district = (string) Str::uuid();
        $place = (string) Str::uuid();
        // The body the list editor sends (lib/districtMoves.js moveRequest).
        $body = ['add' => [$place], 'remove' => [], 'label_scope_id' => null, 'map_id' => null];
        $url = "/api/legislatures/$legislature/districts/$district/members";

        // The act is the one route of the desktop editor, behind the map editor gate.
        $route = Route::getRoutes()->getByName('legislatures.districts.members');
        $this->assertSame(['PATCH'], $route->methods());
        $this->assertSame('api/legislatures/{legislature_id}/districts/{district_id}/members', $route->uri());
        $this->assertContains('map.editor', $route->gatherMiddleware());
        $this->assertStringEndsWith('LegislatureController@updateDistrictMembers', $route->getActionName());

        // A guest is refused. A signed-in person who is not the operator and holds no board seat is refused.
        $this->patchJson($url, $body)->assertUnauthorized();
        $this->actingAs($this->person('dana@example.test'))->patchJson($url, $body)->assertForbidden();

        // The operator passes the gate and reaches the checks of the handler: a district that is not there is refused.
        $operator = $this->person('root@example.test', true);
        $this->actingAs($operator)->patchJson($url, $body)->assertNotFound()->assertJson(['error' => 'District not found']);
        $this->actingAs($operator)->patchJson('/api/legislatures/'.Str::uuid()."/districts/$district/members", $body)->assertNotFound();
    }
}
