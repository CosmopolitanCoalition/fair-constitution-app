<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Node\BundleCheck\BundleDeclarations;
use App\Services\Node\BundleCheck\InstallCheck;
use App\Services\Node\BundlePrograms;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane bundle-check (W-0747). The check before a bundle program or a host package is added, and
 * before one is removed. The install check is a pure function over the declaration, the box facts
 * and the score table. A low score holds the install until the node operator confirms it. The
 * removal check names what breaks and what data stays. Nothing here fetches or runs anything.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class BundleInstallCheckTest extends TestCase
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_140000_create_user_integrations_table', '2026_12_13_120000_create_households',
            '2026_12_16_120000_create_assistant_tool_switches', '2026_12_17_110000_create_node_bundles_table',
            '2026_12_17_160000_create_node_measure_samples', '2026_12_25_110000_create_node_bundle_requests',
            '2026_12_15_160000_create_routines', '2027_01_06_140000_create_bundle_checks'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function tearDown(): void
    {
        foreach (['bundle_checks', 'routine_runs', 'routines', 'node_bundle_requests', 'node_measure_samples'] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** The box facts of an empty node. */
    private function emptyBox(): array
    {
        return ['ports_in_use' => [8080], 'present' => ['app', 'nginx'], 'dependents' => [], 'verified' => []];
    }

    /** A pasted description of a program from an address this node does not know. */
    private function unknownProgram(): array
    {
        return [
            'name' => 'Remote helper', 'kind' => 'container',
            'image' => 'pkgs.example.invalid/helper:latest',
            'volumes' => ['/var/run/docker.sock:/var/run/docker.sock'],
            'ports' => ['9443:443'],
            'environment' => ['HELPER_MODE' => 'full'],
        ];
    }

    /** @return list<string> the codes of the findings of a check */
    private function codes(array $check): array
    {
        return array_column($check['findings'], 'code');
    }

    public function test_a_catalogue_program_pinned_by_digest_with_no_extra_rights_scores_high(): void
    {
        $declaration = [
            'id' => 'clock', 'name' => 'Clock', 'origin' => 'catalogue', 'kind' => 'container',
            'image' => 'ghcr.io/example/clock@sha256:'.str_repeat('ab', 32),
            'user' => '1000:1000', 'ports' => [], 'volumes' => [],
        ];
        $check = InstallCheck::run($declaration, $this->emptyBox(), (array) config('bundle_check'));

        $this->assertSame(100, $check['score']);
        $this->assertFalse($check['held']);
        foreach (['source.catalogue', 'pin.digest', 'sig.verified', 'perm.none', 'port.none', 'dep.none', 'data.none'] as $code) {
            $this->assertContains($code, $this->codes($check));
        }
        // Each finding carries a plain sentence and a colour with a text label.
        foreach ($check['findings'] as $finding) {
            $this->assertNotSame('', $finding['text']);
            $this->assertSame('good', $finding['level']);
            $this->assertSame('Fine', $finding['label']);
        }
        // The six parts are named in order.
        $this->assertSame(['source', 'sig', 'perm', 'port', 'dep', 'data'], array_column($check['parts'], 'id'));
    }

    public function test_an_unknown_package_scores_low_and_is_held_until_the_operator_confirms(): void
    {
        $operator = $this->person('op@example.test', true);
        $dana = $this->person('dana@example.test');

        $response = $this->actingAs($dana)->postJson('/node/bundles/checks/install', ['declaration' => json_encode($this->unknownProgram())])->assertOk();
        $check = $response->json('check');
        $this->assertLessThan($check['threshold'], $check['score']);
        $this->assertTrue($check['held']);
        foreach (['source.unknown', 'pin.moving', 'sig.absent', 'perm.docker_socket', 'port.public'] as $code) {
            $this->assertContains($code, $this->codes($check));
        }
        $socket = collect($check['findings'])->firstWhere('code', 'perm.docker_socket');
        $this->assertSame('danger', $socket['level']);
        $this->assertSame('Risk', $socket['label']);
        $this->assertStringContainsString('pkgs.example.invalid', collect($check['findings'])->firstWhere('code', 'source.unknown')['text']);
        // Only the names of its settings are kept, never their values.
        $this->assertSame(['HELPER_MODE'], $check['declaration']['environment']);
        $this->assertFalse($response->json('can_confirm'));
        $id = $response->json('id');
        $this->assertNotNull($id);
        // The stored declaration is the one the check read: the value of a setting is not kept.
        $this->assertStringNotContainsString('full', (string) DB::table('bundle_checks')->where('id', $id)->value('declaration'));
        // A pasted list where one value is expected reads as nothing. It never breaks the check.
        $this->actingAs($dana)->postJson('/node/bundles/checks/install', ['declaration' => json_encode([
            'name' => 'Odd', 'image' => 'x/y:1', 'network_mode' => ['host'], 'environment' => [['A' => 'b']],
            'ports' => [['published' => [1], 'target' => [2]]], 'cap_add' => [[1]], 'checksum' => ['value' => ['v']],
        ])])->assertOk();

        // A pasted description never counts as the catalogue, even when it says so.
        $forged = $this->actingAs($dana)->postJson('/node/bundles/checks/install', ['declaration' => json_encode(['origin' => 'catalogue'] + $this->unknownProgram())])->json('check');
        $this->assertNotContains('source.catalogue', $this->codes($forged));

        // The person who ran it cannot go on past the hold, and cannot confirm it.
        $this->actingAs($dana)->postJson("/node/bundles/checks/$id/decide", ['action' => 'proceed'])->assertStatus(422);
        $this->actingAs($dana)->postJson("/node/bundles/checks/$id/decide", ['action' => 'confirm'])->assertForbidden();
        // A guest on a shared display cannot confirm, even on the operator's account.
        $this->actingAs($operator)->withSession(['display' => ['mode' => 'guest']])->postJson("/node/bundles/checks/$id/decide", ['action' => 'confirm'])->assertForbidden();
        $this->assertSame('shown', DB::table('bundle_checks')->where('id', $id)->value('decision'));

        // The operator, signed in fully, confirms on the card. The decision is stored with the check result.
        $this->flushSession();
        $this->actingAs($operator)->postJson("/node/bundles/checks/$id/decide", ['action' => 'confirm'])->assertOk()->assertJsonPath('decision', 'confirmed');
        $row = DB::table('bundle_checks')->where('id', $id)->first();
        $this->assertSame('confirmed', $row->decision);
        $this->assertSame((string) $operator->id, (string) $row->decided_by);
        $this->assertSame('install', $row->kind);
        $this->assertSame('package', $row->subject_kind);
        $this->assertTrue((bool) $row->held);
        $this->assertSame($check['score'], (int) $row->score);
        $this->assertContains('perm.docker_socket', array_column(json_decode($row->result, true)['findings'], 'code'));
        // A decided check is not decided twice.
        $this->actingAs($operator)->postJson("/node/bundles/checks/$id/decide", ['action' => 'stop'])->assertStatus(422);
    }

    public function test_a_person_can_stop_at_the_check(): void
    {
        $dana = $this->person('dana@example.test');
        $id = $this->actingAs($dana)->postJson('/node/bundles/checks/install', ['declaration' => json_encode($this->unknownProgram())])->json('id');
        $this->actingAs($dana)->postJson("/node/bundles/checks/$id/decide", ['action' => 'stop'])->assertOk()->assertJsonPath('decision', 'stopped');
        $this->assertSame('stopped', DB::table('bundle_checks')->where('id', $id)->value('decision'));

        // Another person who is not the operator decides nothing on a check that is not theirs.
        $sam = $this->person('sam@example.test');
        $other = $this->actingAs($dana)->postJson('/node/bundles/checks/install', ['declaration' => json_encode($this->unknownProgram())])->json('id');
        $this->actingAs($sam)->postJson("/node/bundles/checks/$other/decide", ['action' => 'stop'])->assertForbidden();
    }

    public function test_a_held_catalogue_program_does_not_start_until_its_check_is_confirmed(): void
    {
        $operator = $this->person('op@example.test', true);

        // The stream server follows a moving tag, opens a port on every address and has no checksum. Its check holds it.
        $this->actingAs($operator)->postJson('/node/bundles/programs/request', ['program' => 'stream_server', 'action' => 'start'])->assertStatus(409);
        $this->assertSame(0, DB::table('node_bundle_requests')->count());
        // Stopping is never held.
        $this->actingAs($operator)->postJson('/node/bundles/programs/request', ['program' => 'stream_server', 'action' => 'stop'])->assertOk();
        DB::table('node_bundle_requests')->delete();

        $response = $this->actingAs($operator)->postJson('/node/bundles/checks/install', ['program' => 'stream_server'])->assertOk();
        $this->assertTrue($response->json('check.held'));
        $this->assertTrue($response->json('can_confirm'));
        $this->assertContains('pin.moving', $this->codes($response->json('check')));
        // What depends on it comes from the catalogue.
        $dependents = collect($response->json('check.findings'))->firstWhere('code', 'dep.dependents');
        $this->assertStringContainsString('the bundle Streaming', $dependents['text']);

        // The confirmation files the start for the host step.
        $this->actingAs($operator)->postJson('/node/bundles/checks/'.$response->json('id').'/decide', ['action' => 'confirm'])->assertOk();
        $this->assertSame(['stream_server', 'start', 'pending'], array_values((array) DB::table('node_bundle_requests')->first(['program', 'action', 'status'])));
        // The same declaration is now cleared for a later start.
        $this->actingAs($operator)->postJson('/node/bundles/programs/request', ['program' => 'stream_server', 'action' => 'start'])->assertOk();
    }

    public function test_the_removal_check_lists_a_dependent_routine_and_the_data_that_stays(): void
    {
        $operator = $this->person('op@example.test', true);
        $dana = $this->person('dana@example.test');
        DB::table('routines')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $dana->id, 'name' => 'Morning check', 'phrase' => null,
            'steps' => json_encode([['kind' => 'say', 'text' => 'Good morning'], ['kind' => 'tool', 'tool' => 'server_status']]),
            'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $response = $this->actingAs($dana)->postJson('/node/bundles/checks/remove', ['bundle' => 'node_care'])->assertOk();
        $check = $response->json('check');
        $this->assertSame('Morning check', $check['breaks']['routines'][0]['name']);
        $this->assertSame(1, $check['breaks']['routines'][0]['steps']);
        $this->assertTrue(collect($check['lines'])->contains(fn ($l) => str_contains($l, 'Morning check')));
        $this->assertContains('Server status', $check['breaks']['tools']);
        $this->assertContains('/node/health', array_column($check['breaks']['pages'], 'href'));
        $this->assertContains('storage/app/tunnel', $check['keeps']['places']);
        $this->assertStringContainsString('separate step', $check['keeps']['how']);
        $id = $response->json('id');
        $this->assertSame('remove', DB::table('bundle_checks')->where('id', $id)->value('kind'));

        // The operator's removal check of the program counts the routines of other people, without their names.
        $program = $this->actingAs($operator)->postJson('/node/bundles/checks/remove', ['program' => 'tunnel'])->assertOk();
        $this->assertSame([], $program->json('check.breaks.routines'));
        $this->assertSame(1, $program->json('check.breaks.other_routines.count'));
        $this->assertFalse(collect($program->json('check.lines'))->contains(fn ($l) => str_contains($l, 'Morning check')));
        $this->assertTrue(collect($program->json('check.lines'))->contains(fn ($l) => str_contains($l, 'routine of other people')));

        // Removing the data is a separate, named, confirmed act of the operator.
        $this->actingAs($dana)->postJson("/node/bundles/checks/$id/remove-data", ['name' => 'Node care'])->assertForbidden();
        $this->actingAs($operator)->postJson("/node/bundles/checks/$id/remove-data", ['name' => 'Something else'])->assertStatus(422);
        $removed = $this->actingAs($operator)->postJson("/node/bundles/checks/$id/remove-data", ['name' => 'Node care'])->assertOk();
        $this->assertSame(['storage/app/tunnel'], $removed->json('removed.places'));
        $this->assertSame('confirmed', DB::table('bundle_checks')->where('kind', 'remove_data')->value('decision'));
        // The removal itself changed nothing. The routine and the bundle choices stay.
        $this->assertSame(1, DB::table('routines')->count());
        $this->assertSame(0, DB::table('node_bundles')->count());
    }

    public function test_the_score_table_is_data_and_a_changed_table_changes_the_score(): void
    {
        $table = (array) config('bundle_check');
        $before = InstallCheck::run($this->unknownProgram(), $this->emptyBox(), $table);

        $changed = $table;
        $changed['points']['perm.docker_socket'] = 0;
        $changed['points']['source.unknown'] = 0;
        $changed['points']['pin.moving'] = 0;
        $changed['points']['sig.absent'] = 0;
        $changed['sentences']['source.unknown'] = 'Unknown place :address.';
        $after = InstallCheck::run($this->unknownProgram(), $this->emptyBox(), $changed);
        // Before: every risk counts and the score is 0. After: only the unset account (3) and the open port (10) count.
        $this->assertSame(0, $before['score']);
        $this->assertSame(87, $after['score']);
        $this->assertFalse($after['held']);
        $this->assertSame('Unknown place pkgs.example.invalid.', collect($after['findings'])->firstWhere('code', 'source.unknown')['text']);

        // The page reads the same table: a changed threshold changes the hold.
        $table['hold_below'] = 0;
        config(['bundle_check' => $table]);
        $dana = $this->person('dana@example.test');
        $this->actingAs($dana)->postJson('/node/bundles/checks/install', ['declaration' => json_encode($this->unknownProgram())])
            ->assertOk()->assertJsonPath('check.held', false)->assertJsonPath('check.threshold', 0);
    }

    public function test_a_host_package_reads_its_source_checksum_and_rights(): void
    {
        $package = [
            'kind' => 'package', 'name' => 'Disk tool',
            'source' => 'http://downloads.example.invalid/disk-tool.deb', 'version' => '2.1.0',
            'checksum' => 'sha256:'.str_repeat('0f', 32), 'runs_as' => 'root',
            'paths' => [['path' => '/etc/disk-tool', 'writable' => true], ['path' => '/srv/disk-tool', 'writable' => true]],
            'ports' => ['127.0.0.1:9100:9100'], 'data' => ['/srv/disk-tool'],
        ];
        $check = InstallCheck::run($package, $this->emptyBox(), (array) config('bundle_check'));
        foreach (['source.unknown', 'source.insecure', 'pin.version', 'sig.checksum', 'perm.system_path', 'perm.host_path_writable', 'perm.root', 'port.local', 'data.host'] as $code) {
            $this->assertContains($code, $this->codes($check));
        }
        $this->assertSame('package', $check['kind']);
        $this->assertStringContainsString('127.0.0.1', collect($check['findings'])->firstWhere('code', 'port.local')['text']);
    }

    public function test_every_catalogue_program_has_a_declaration_that_matches_docker_compose(): void
    {
        $compose = (string) file_get_contents(base_path('docker-compose.yml'));
        foreach (array_keys(BundlePrograms::PROGRAMS) as $id) {
            $declaration = BundleDeclarations::program($id);
            $this->assertNotNull($declaration, "$id has no declaration.");
            $this->assertStringContainsString((string) $declaration['image'], $compose, "$id names an image that is not in docker-compose.yml.");
            foreach ($declaration['volumes'] as $volume) {
                $this->assertStringContainsString((string) $volume, $compose, "$id names a volume that is not in docker-compose.yml.");
            }
            foreach (BundlePrograms::PROGRAMS[$id]['folders'] as $folder) {
                $this->assertContains('./'.$folder, $declaration['data'], "$id keeps a folder its declaration does not name.");
            }
        }
    }
}
