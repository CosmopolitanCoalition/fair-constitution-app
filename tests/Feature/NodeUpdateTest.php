<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Node\Update\NodeVersion;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * W-0650, lane node-update. The update page of the node. Only the node owner uses it; the newest
 * release is read only on Check; Update and Roll back ask for the password or the second factor again;
 * one run at a time; the steps the box reports are recorded in order; a failed step shows the
 * automatic rollback; a rollback sends the owner's choice about the data. The box service and the code
 * source are fakes on the HTTP client: no request leaves the machine. The step logic of the box itself
 * is pinned in device-control/test_node_update.py.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class NodeUpdateTest extends TestCase
{
    private const NEW = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private const OLD = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** The fake box service: its lock, its state, and every call it received. */
    private object $box;

    /** The release file the fake code source serves, or null for none. */
    private ?array $releaseFile;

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
        Schema::dropIfExists('user_two_factor');
        Schema::create('user_two_factor', function ($t) {
            $t->uuid('user_id')->primary();
            $t->text('secret_encrypted');
            $t->timestampTz('confirmed_at')->nullable();
            $t->text('recovery_codes')->nullable();
            $t->unsignedBigInteger('last_step')->default(0);
            $t->timestampsTz();
        });
        foreach (['node_update_runs', 'node_update_checks', 'node_update_settings'] as $table) {
            Schema::dropIfExists($table);
        }
        (require base_path('database/migrations/2027_01_06_120000_create_node_update_tables.php'))->up();
        config(['services.device.url' => 'http://box.test:8765', 'services.device.token' => 'box-token-for-tests',
            'node_update.repository' => 'example/node', 'node_update.releases_url' => 'https://code.test/repos/%s/releases',
            'node_update.release_file_url' => 'https://files.test/%s/%s/RELEASE.json']);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);

        $this->releaseFile = ['version' => '2027.2.0', 'migrations' => ['2027_02_01_000000_add_x.php', '2027_02_01_000001_drop_y.php'],
            'irreversible' => ['2027_02_01_000001_drop_y.php'], 'assets' => ['name' => 'interface-build-2027.2.0.tar.gz', 'sha256' => str_repeat('c', 64)]];
        $this->box = new class
        {
            public array $calls = [];

            /** The start calls the box accepted. A start it refused started nothing. */
            public array $accepted = [];

            public bool $busy = false;

            public ?array $state = null;

            public ?array $previous = null;

            public function answer(array $body): array
            {
                $this->calls[] = $body;
                if (($body['verb'] ?? null) === 'state') {
                    return [200, ['state' => $this->state, 'history' => [], 'busy' => $this->busy, 'commit' => NodeUpdateTest::oldCommit(),
                        'previous' => $this->previous, 'memory_mb' => 4000, 'build_min_mb' => 3072, 'signed_tags' => false]];
                }
                if ($this->busy) {
                    return [409, ['error' => 'Another update or rollback is running.']];
                }
                if (($body['kind'] ?? null) === 'rollback' && $this->previous === null) {
                    return [409, ['error' => 'There is no update to roll back.']];
                }
                $this->busy = true;
                $this->accepted[] = $body;
                $id = bin2hex(random_bytes(16));
                $this->state = ['run_id' => $id, 'kind' => $body['kind'], 'status' => 'starting', 'steps' => [], 'error' => null,
                    'from' => null, 'to' => null, 'tag' => $body['tag'] ?? null, 'restore_data' => (bool) ($body['restore_data'] ?? false)];

                return [202, ['run_id' => $id]];
            }

            /** The box worker moves on: the named steps with their status, then the run ends with $status. */
            public function worked(array $steps, string $status, ?string $error = null): void
            {
                $rows = [];
                foreach ($steps as $name => $st) {
                    $rows[] = ['name' => $name, 'status' => $st, 'started_at' => '2027-01-06T12:00:00Z', 'ended_at' => '2027-01-06T12:00:05Z', 'detail' => $name.' '.$st];
                }
                $this->state = array_merge($this->state, ['status' => $status, 'steps' => $rows, 'error' => $error,
                    'from' => ['commit' => NodeUpdateTest::oldCommit(), 'version' => null], 'to' => ['commit' => NodeUpdateTest::newCommit(), 'version' => '2027.2.0']]);
                $this->busy = in_array($status, ['starting', 'running'], true);
                if ($status === 'done' && $this->state['kind'] === 'update') {
                    $this->previous = ['tag' => 'v2027.2.0', 'from' => ['commit' => NodeUpdateTest::oldCommit(), 'version' => '2027.1.0'], 'to' => ['commit' => NodeUpdateTest::newCommit()], 'migrations' => 2];
                }
                if ($status === 'done' && $this->state['kind'] === 'rollback') {
                    $this->previous = null;
                }
            }

            public function starts(): array
            {
                return $this->accepted;
            }
        };
        $box = $this->box;
        Http::preventStrayRequests();
        Http::fake([
            'http://box.test:8765/update' => function (HttpRequest $req) use ($box) {
                $this->assertSame('box-token-for-tests', $req->header('X-Device-Token')[0] ?? null);
                [$status, $json] = $box->answer($req->data());

                return Http::response($json, $status);
            },
            'https://code.test/repos/example/node/releases*' => Http::response([
                ['tag_name' => 'v2027.3.0-test', 'draft' => false, 'prerelease' => true, 'name' => 'Test', 'body' => 'not this one'],
                ['tag_name' => 'v2027.2.0', 'draft' => false, 'prerelease' => false, 'name' => 'February', 'body' => "Calendar fixes.\n<script>alert(1)</script>",
                    'html_url' => 'https://code.test/example/node/releases/tag/v2027.2.0', 'published_at' => '2027-02-01T10:00:00Z'],
            ], 200),
            'https://files.test/example/node/v2027.2.0/RELEASE.json' => fn () => $this->releaseFile === null ? Http::response('Not Found', 404) : Http::response($this->releaseFile, 200),
        ]);
    }

    public static function oldCommit(): string
    {
        return self::OLD;
    }

    public static function newCommit(): string
    {
        return self::NEW;
    }

    private function person(string $email, bool $owner = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('right-words'), 'is_operator' => $owner, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** The owner checks for the newest version and starts the update to it. Returns the run row id. */
    private function updatedBy(User $owner): string
    {
        $this->actingAs($owner)->postJson('/node/update/check')->assertOk();

        return (string) $this->postJson('/node/update/start', ['password' => 'right-words'])->assertOk()->json('run');
    }

    public function test_the_page_is_refused_to_a_person_who_is_not_the_owner(): void
    {
        $dana = $this->person('dana@example.test');
        $owner = $this->person('op@example.test', true);

        $this->actingAs($dana);
        $this->get('/node/update')->assertForbidden();
        $this->getJson('/node/update/data')->assertForbidden();
        $this->postJson('/node/update/check')->assertForbidden();
        $this->postJson('/node/update/settings', ['daily_check' => true])->assertForbidden();
        $this->postJson('/node/update/start', ['password' => 'right-words'])->assertForbidden();
        $this->postJson('/node/update/rollback', ['restore_data' => false, 'password' => 'right-words'])->assertForbidden();

        // The owner on a shared display is refused too.
        $this->actingAs($owner)->withSession(['kiosk' => true]);
        $this->get('/node/update')->assertForbidden();
        $this->postJson('/node/update/start', ['password' => 'right-words'])->assertForbidden();

        $this->assertSame([], $this->box->calls);
        $this->assertSame(0, DB::table('node_update_checks')->count());
        $this->assertSame(0, DB::table('node_update_runs')->count());
    }

    public function test_the_owner_sees_the_version_and_the_newest_release_only_after_check(): void
    {
        $owner = $this->person('op@example.test', true);
        $this->actingAs($owner)->get('/node/update')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Node/Update')
            ->where('check', null)->where('newer', false)->where('box.reached', true)->where('daily_check', false));
        Http::assertNotSent(fn (HttpRequest $r) => str_starts_with($r->url(), 'https://code.test') || str_starts_with($r->url(), 'https://files.test'));

        $res = $this->postJson('/node/update/check')->assertOk();
        $this->assertSame('v2027.2.0', $res->json('check.tag'), 'A test release is never offered.');
        $this->assertSame('2027.2.0', $res->json('check.version'));
        $this->assertTrue($res->json('newer'));
        $this->assertSame("Calendar fixes.\n<script>alert(1)</script>", $res->json('check.notes'), 'The notes are kept as text; the page shows them as text.');
        $this->assertSame(['2027_02_01_000001_drop_y.php'], $res->json('check.irreversible'));
        $this->assertCount(2, $res->json('check.migrations'));
        $this->assertTrue($res->json('check.assets'));
        $this->assertSame([], $this->box->starts(), 'A check never installs.');
    }

    public function test_an_update_runs_its_steps_in_order_and_records_them(): void
    {
        $owner = $this->person('op@example.test', true);
        $id = $this->updatedBy($owner);
        $this->assertSame([['verb' => 'start', 'kind' => 'update', 'tag' => 'v2027.2.0']], $this->box->starts());
        $this->assertSame('starting', DB::table('node_update_runs')->where('id', $id)->value('status'));

        $order = ['check_tree', 'record', 'fetch', 'verify', 'backup', 'switch', 'packages', 'interface', 'migrate', 'restart', 'health'];
        $this->box->worked(array_fill_keys(array_slice($order, 0, 5), 'done') + ['switch' => 'running'], 'running');
        $mid = $this->getJson('/node/update/data')->assertOk();
        $this->assertTrue($mid->json('busy'));
        $this->assertSame('running', $mid->json('run.status'));
        $this->assertSame(array_slice($order, 0, 6), array_column($mid->json('run.steps'), 'name'));

        $this->box->worked(array_fill_keys($order, 'done'), 'done');
        $end = $this->getJson('/node/update/data')->assertOk();
        $this->assertFalse($end->json('busy'));
        $this->assertSame('done', $end->json('run.status'));
        $this->assertSame($order, array_column($end->json('run.steps'), 'name'));
        $this->assertSame('2027.2.0', $end->json('run.to_version'));
        $this->assertSame('v2027.2.0', $end->json('box.previous.tag'));
        $row = DB::table('node_update_runs')->where('id', $id)->first();
        $this->assertSame('done', $row->status);
        $this->assertSame(self::NEW, $row->to_commit);
        $this->assertNotNull($row->finished_at);
        $this->assertSame($order, array_column(json_decode($row->steps, true), 'name'));
        $this->assertSame(1, count($end->json('history')));
    }

    public function test_a_failed_migration_shows_the_automatic_rollback(): void
    {
        $owner = $this->person('op@example.test', true);
        $id = $this->updatedBy($owner);
        $this->box->worked(['check_tree' => 'done', 'record' => 'done', 'fetch' => 'done', 'verify' => 'done', 'backup' => 'done', 'switch' => 'done',
            'packages' => 'skipped', 'interface' => 'done', 'migrate' => 'failed', 'back_switch' => 'done', 'back_packages' => 'skipped',
            'back_interface' => 'done', 'back_data' => 'done', 'back_restart' => 'done', 'back_health' => 'done'], 'rolled_back',
            'The update failed: The database update failed. The old version runs again.');

        $res = $this->getJson('/node/update/data')->assertOk();
        $this->assertSame('rolled_back', $res->json('run.status'));
        $this->assertStringContainsString('The old version runs again', $res->json('run.error'));
        $steps = collect($res->json('run.steps'));
        $this->assertSame('failed', $steps->firstWhere('name', 'migrate')['status']);
        $this->assertSame('done', $steps->firstWhere('name', 'back_data')['status']);
        $this->assertSame('rolled_back', DB::table('node_update_runs')->where('id', $id)->value('status'));
        $this->assertNull($res->json('box.previous'), 'A rolled back update leaves nothing to roll back.');
    }

    public function test_a_release_without_its_release_file_is_refused_before_the_box_is_asked(): void
    {
        $this->releaseFile = null;
        $owner = $this->person('op@example.test', true);
        $res = $this->actingAs($owner)->postJson('/node/update/check')->assertOk();
        $this->assertFalse($res->json('check.ok'));
        $this->assertFalse($res->json('newer'));
        $this->assertStringContainsString('cannot install it', $res->json('check.error'));
        $this->postJson('/node/update/start', ['password' => 'right-words'])->assertStatus(409);

        // A release file of another version is refused the same way.
        $this->releaseFile = ['version' => '2027.9.9'];
        $this->postJson('/node/update/check')->assertOk();
        $this->postJson('/node/update/start', ['password' => 'right-words'])->assertStatus(409);
        $this->assertSame([], $this->box->starts());
        $this->assertSame(0, DB::table('node_update_runs')->count());
    }

    public function test_two_updates_cannot_run_together(): void
    {
        $owner = $this->person('op@example.test', true);
        $this->updatedBy($owner);
        $this->postJson('/node/update/start', ['password' => 'right-words'])->assertStatus(409);
        $this->postJson('/node/update/rollback', ['restore_data' => false, 'password' => 'right-words'])->assertStatus(409);
        $this->assertCount(1, $this->box->starts());

        // The box holds its own lock too: a run the node does not know about still blocks a start.
        DB::table('node_update_runs')->delete();
        $this->postJson('/node/update/start', ['password' => 'right-words'])->assertStatus(409);
        $this->assertCount(1, $this->box->starts());
    }

    public function test_a_run_the_box_lost_does_not_block_the_next_one(): void
    {
        $owner = $this->person('op@example.test', true);
        $id = $this->updatedBy($owner);
        // The box restarted: it holds no lock and has no record of the run.
        $this->box->busy = false;
        $this->box->state = null;
        $this->getJson('/node/update/data')->assertOk();
        $this->assertSame('failed', DB::table('node_update_runs')->where('id', $id)->value('status'));
        $this->postJson('/node/update/start', ['password' => 'right-words'])->assertOk();
        $this->assertCount(2, $this->box->starts());
    }

    public function test_update_and_roll_back_ask_for_the_password_or_the_second_factor_again(): void
    {
        $owner = $this->person('op@example.test', true);
        $this->actingAs($owner)->postJson('/node/update/check')->assertOk();
        $this->postJson('/node/update/start')->assertStatus(422);
        $this->postJson('/node/update/start', ['password' => 'wrong-words'])->assertStatus(422);
        $this->assertSame([], $this->box->starts());

        DB::table('user_two_factor')->insert(['user_id' => $owner->id, 'secret_encrypted' => Crypt::encryptString('JBSWY3DPEHPK3PXP'), 'confirmed_at' => now(),
            'last_step' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson('/node/update/start', ['password' => 'right-words'])->assertStatus(422);
        $this->postJson('/node/update/start', ['code' => '000000'])->assertStatus(422);
        $this->postJson('/node/update/rollback', ['restore_data' => false, 'code' => '000000'])->assertStatus(422);
        $this->assertSame([], $this->box->starts());
    }

    public function test_an_owner_with_no_password_reads_how_to_make_one_and_then_updates(): void
    {
        // The first start of a box makes this email when the owner chose a sign-in with no password.
        $email = 'owner-abc123@'.\App\Services\FirstStart\OwnerAccount::PLACEHOLDER_DOMAIN;
        $owner = $this->person($email, true);
        $this->actingAs($owner)->getJson('/node/update/data')->assertOk()
            ->assertJsonPath('password_command', 'docker compose exec app php artisan user:reset-password '.$email);
        $this->postJson('/node/update/check')->assertOk();
        $this->postJson('/node/update/start')->assertStatus(422);

        \Illuminate\Support\Facades\Artisan::call('user:reset-password', ['email' => $email, '--password' => 'made-on-the-box']);
        $this->actingAs($owner->fresh())->postJson('/node/update/start', ['password' => 'made-on-the-box'])->assertOk();

        $other = $this->person('named@example.test', true);
        $this->actingAs($other)->getJson('/node/update/data')->assertOk()->assertJsonPath('password_command', null);
    }

    public function test_roll_back_keeps_the_data_by_default_and_restores_it_only_when_asked(): void
    {
        $owner = $this->person('op@example.test', true);
        $this->postJson('/node/update/rollback', ['restore_data' => false, 'password' => 'right-words'])->assertStatus(401);
        $this->actingAs($owner)->postJson('/node/update/rollback', ['restore_data' => false, 'password' => 'right-words'])->assertStatus(409);
        $this->assertSame([], $this->box->starts(), 'With no update to roll back, the box refuses and nothing runs.');

        $this->updatedBy($owner);
        $this->box->worked(['health' => 'done'], 'done');
        $this->getJson('/node/update/data')->assertOk();

        $this->postJson('/node/update/rollback', ['password' => 'right-words'])->assertStatus(422);
        $id = $this->postJson('/node/update/rollback', ['restore_data' => false, 'password' => 'right-words'])->assertOk()->json('run');
        $this->assertSame(['verb' => 'start', 'kind' => 'rollback', 'restore_data' => false], $this->box->starts()[1]);
        $this->box->worked(['check_tree' => 'done', 'record' => 'done', 'unmigrate' => 'done', 'switch' => 'done', 'packages' => 'skipped',
            'interface' => 'done', 'restart' => 'done', 'health' => 'done'], 'done');
        $res = $this->getJson('/node/update/data')->assertOk();
        $this->assertSame('rollback', $res->json('run.kind'));
        $this->assertFalse($res->json('run.restore_data'));
        $this->assertSame('done', DB::table('node_update_runs')->where('id', $id)->value('status'));

        // A second update, then a rollback that puts the database copy back.
        $this->updatedBy($owner);
        $this->box->worked(['health' => 'done'], 'done');
        $this->getJson('/node/update/data')->assertOk();
        $this->postJson('/node/update/rollback', ['restore_data' => true, 'password' => 'right-words'])->assertOk();
        $this->assertSame(['verb' => 'start', 'kind' => 'rollback', 'restore_data' => true], $this->box->starts()[3]);
        $this->assertTrue((bool) DB::table('node_update_runs')->where('kind', 'rollback')->orderByDesc('seq')->value('restore_data'));
    }

    public function test_the_daily_check_reads_only_when_switched_on_and_never_installs(): void
    {
        $owner = $this->person('op@example.test', true);
        $this->artisan('node:update-check')->assertSuccessful();
        $this->assertSame(0, DB::table('node_update_checks')->count());

        $this->actingAs($owner)->postJson('/node/update/settings', ['daily_check' => true])->assertOk()->assertJsonPath('daily_check', true);
        $this->artisan('node:update-check')->assertSuccessful();
        $this->assertSame('daily', DB::table('node_update_checks')->value('via'));
        $this->assertSame([], $this->box->starts());
    }

    public function test_a_node_with_no_box_service_says_so_and_starts_nothing(): void
    {
        config(['services.device.url' => null]);
        $owner = $this->person('op@example.test', true);
        $this->actingAs($owner)->get('/node/update')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Node/Update')
            ->where('box.set_up', false)->where('box.reached', false));
        $this->postJson('/node/update/check')->assertOk();
        $this->postJson('/node/update/start', ['password' => 'right-words'])->assertStatus(503);
        $this->assertSame([], $this->box->calls);
    }

    public function test_the_running_version_is_read_from_the_release_file_and_the_git_files(): void
    {
        $root = sys_get_temp_dir().'/nup-'.Str::random(8);
        mkdir($root.'/.git/refs/heads', 0777, true);
        file_put_contents($root.'/RELEASE.json', json_encode(['version' => '2027.2.0']));
        file_put_contents($root.'/.git/HEAD', "ref: refs/heads/main\n");
        file_put_contents($root.'/.git/packed-refs', "# pack-refs\n".self::NEW." refs/heads/main\n");
        $this->assertSame(['version' => '2027.2.0', 'commit' => self::NEW], (new NodeVersion($root))->current());

        file_put_contents($root.'/.git/HEAD', self::OLD."\n");
        file_put_contents($root.'/RELEASE.json', json_encode(['version' => '../../etc']));
        $this->assertSame(['version' => null, 'commit' => self::OLD], (new NodeVersion($root))->current());
    }
}
