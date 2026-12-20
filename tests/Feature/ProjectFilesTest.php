<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Media\Worker\FakeMediaRunner;
use App\Services\Media\Worker\MediaJobText;
use App\Services\Media\Worker\MediaRunner;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane project-files: the files of a content project.
 *
 * The one file route gives an item's file to the owner and to a member of the owning
 * organization, and a 404 to a stranger. A path that leaves the owner's folder is refused. A
 * Range request gets the part it asked for. A recording sent in three pieces becomes one item of
 * the right size, and a file longer than its stated size is refused. The text of a failed job, as
 * a member reads it, holds no absolute server path.
 *
 * Runs on the sqlite fixture connection with hand-made users. No real program runs.
 */
class ProjectFilesTest extends TestCase
{
    /** The folders made for one test, removed after it. */
    private array $folders = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['media_project_uploads', 'media_jobs', 'media_project_items', 'media_projects', 'media_worker_switch', 'organization_files', 'organization_media_libraries', 'org_staff_grants', 'org_memberships', 'organizations', 'users'] as $table) {
            Schema::dropIfExists($table);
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_13_120000_create_households', '2026_12_18_100000_create_item_audiences', '2026_12_24_100000_organizations_own_assets',
            '2026_12_29_100000_create_media_worker_and_content_projects', '2026_12_29_180000_create_media_project_uploads'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The organization tables, with only the columns the ownership facts read.
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('status')->default('active');
            $t->uuid('agent_user_id')->nullable();
            $t->uuid('parent_organization_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('org_memberships', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('user_id');
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('org_staff_grants', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('grantee_user_id');
            $t->string('task');
            $t->string('status')->default('active');
            $t->uuid('granted_by_user_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Storage::fake('local');
        Queue::fake();
        $this->app->instance(MediaRunner::class, new FakeMediaRunner);
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->folders) as $dir) {
            $this->wipe($dir);
        }
        parent::tearDown();
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────────────

    private function wipe(string $dir): void
    {
        foreach (@scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir.DIRECTORY_SEPARATOR.$name;
            is_dir($path) && ! is_link($path) ? $this->wipe($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'),
            'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A connected media folder for the person, with a file beside it (outside it). Returns the real folder. */
    private function mediaFolder(User $u): string
    {
        $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pjf-'.Str::lower(Str::random(10));
        mkdir($base);
        $this->folders[] = $base;
        $dir = $base.DIRECTORY_SEPARATOR.'media';
        mkdir($dir);
        file_put_contents($base.DIRECTORY_SEPARATOR.'secret.mp4', 'outside');
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => 'media', 'config' => json_encode(['root_path' => $dir]),
            'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);

        return (string) realpath($dir);
    }

    private function organization(string $name, User $agent): string
    {
        $id = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $id, 'name' => $name, 'status' => 'active', 'agent_user_id' => $agent->id, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function join(string $organizationId, User $u): void
    {
        DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $organizationId, 'user_id' => $u->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Puts a file in the folder and an item that points to it. Returns the item id. */
    private function item(string $pid, string $root, string $kind, string $rel, string $content, ?string $name = null): string
    {
        $full = $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $rel);
        @mkdir(dirname($full), 0775, true);
        file_put_contents($full, $content);

        return $this->row($pid, $kind, $rel, $name ?? basename($rel));
    }

    /** An item row only. Returns its id. */
    private function row(string $pid, string $kind, string $path, string $name): string
    {
        $id = (string) Str::uuid();
        DB::table('media_project_items')->insert(['id' => $id, 'project_id' => $pid, 'kind' => $kind, 'name' => $name, 'path' => $path,
            'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function piece(string $content): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('piece', $content);
    }

    // ── The file route ───────────────────────────────────────────────────────────────────────

    public function test_the_file_route_gives_the_file_to_the_owner_and_to_a_member_and_404_to_a_stranger(): void
    {
        $ann = $this->person('ann@example.test');
        $cy = $this->person('cy@example.test');
        $root = $this->mediaFolder($ann);
        $pid = $this->actingAs($ann)->postJson('/workspace/content', ['name' => 'Talk'])->assertOk()->json('id');
        $master = $this->item($pid, $root, 'master', 'Masters/talk master.mp4', 'video bytes');
        $thumb = $this->item($pid, $root, 'thumbnail', 'Masters/talk master 01.jpg', 'jpeg bytes');
        $sound = $this->item($pid, $root, 'audio', 'Masters/talk master audio.m4a', 'sound bytes');

        $this->get("/workspace/content/$pid/items/$master/file")->assertOk()->assertHeader('Content-Type', 'video/mp4');
        $this->get("/workspace/content/$pid/items/$thumb/file")->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get("/workspace/content/$pid/items/$sound/file")->assertOk()->assertHeader('Content-Type', 'audio/mp4');

        $this->actingAs($cy)->get("/workspace/content/$pid/items/$master/file")->assertNotFound();
        $this->get("/workspace/content/$pid/items/$thumb/file")->assertNotFound();

        // An organization's project: a member plays its file, a stranger does not.
        $agent = $this->person('agent@example.test');
        $mo = $this->person('mo@example.test');
        $org = $this->organization('Film Club', $agent);
        $this->join($org, $mo);
        $opid = $this->actingAs($agent)->postJson('/workspace/content', ['name' => 'Club film', 'organization_id' => $org])->assertOk()->json('id');
        Storage::disk('local')->put("organizations/$org/Projects/Club/rehearsal.mp4", 'club video');
        $clip = $this->row($opid, 'cut', 'Projects/Club/rehearsal.mp4', 'rehearsal.mp4');

        $this->actingAs($mo)->get("/workspace/content/$opid/items/$clip/file")->assertOk()->assertHeader('Content-Type', 'video/mp4');
        $this->actingAs($cy)->get("/workspace/content/$opid/items/$clip/file")->assertNotFound();
        // An item of one project is not read through another project.
        $this->actingAs($ann)->get("/workspace/content/$pid/items/$clip/file")->assertNotFound();
    }

    public function test_a_path_that_leaves_the_owner_folder_is_refused(): void
    {
        $ann = $this->person('ann@example.test');
        $root = $this->mediaFolder($ann);
        $pid = $this->actingAs($ann)->postJson('/workspace/content', ['name' => 'Talk'])->assertOk()->json('id');
        $secret = dirname($root).DIRECTORY_SEPARATOR.'secret.mp4';
        $this->assertFileExists($secret);

        foreach (['../secret.mp4', '..\\secret.mp4', 'Masters/../../secret.mp4', $secret] as $path) {
            $id = $this->row($pid, 'master', $path, 'secret.mp4');
            $this->get("/workspace/content/$pid/items/$id/file")->assertNotFound();
        }
        // A folder is not a file, and a file of an unknown type is not served.
        @mkdir($root.DIRECTORY_SEPARATOR.'Masters');
        $folder = $this->row($pid, 'master', 'Masters', 'Masters.mp4');
        $this->get("/workspace/content/$pid/items/$folder/file")->assertNotFound();
        $page = $this->item($pid, $root, 'master', 'Masters/page.html', '<script>alert(1)</script>');
        $this->get("/workspace/content/$pid/items/$page/file")->assertNotFound();
        // A transcript has no file to play here.
        $text = $this->item($pid, $root, 'transcript', 'Masters/talk.json', '{}');
        $this->get("/workspace/content/$pid/items/$text/file")->assertNotFound();
    }

    public function test_a_range_request_returns_the_part(): void
    {
        $ann = $this->person('ann@example.test');
        $root = $this->mediaFolder($ann);
        $pid = $this->actingAs($ann)->postJson('/workspace/content', ['name' => 'Talk'])->assertOk()->json('id');
        $master = $this->item($pid, $root, 'master', 'Masters/talk.mp4', '0123456789abcdef');

        $res = $this->withHeaders(['Range' => 'bytes=2-5'])->get("/workspace/content/$pid/items/$master/file");
        $res->assertStatus(206);
        $res->assertHeader('Content-Range', 'bytes 2-5/16');
        $this->assertSame('4', (string) $res->headers->get('Content-Length'));
        ob_start();
        $res->baseResponse->sendContent();
        $this->assertSame('2345', ob_get_clean());
    }

    // ── The upload in pieces ─────────────────────────────────────────────────────────────────

    public function test_a_chunked_upload_of_three_chunks_makes_one_item_with_the_right_size(): void
    {
        $ann = $this->person('ann@example.test');
        $root = $this->mediaFolder($ann);
        $pid = $this->actingAs($ann)->postJson('/workspace/content', ['name' => 'Talk'])->assertOk()->json('id');

        $up = $this->postJson("/workspace/content/$pid/uploads", ['name' => 'long talk.mp4', 'total_bytes' => 10])->assertOk()->json('upload');
        $this->assertSame(0, $up['received_bytes']);
        $this->assertGreaterThan(0, $up['chunk_bytes']);
        $url = "/workspace/content/$pid/uploads/{$up['id']}";

        $this->post("$url/chunk", ['offset' => 0, 'chunk' => $this->piece('abcd')], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('done', false)->assertJsonPath('upload.received_bytes', 4);
        // After a dropped connection the sender reads the count and goes on from there.
        $this->getJson($url)->assertOk()->assertJsonPath('upload.received_bytes', 4);
        $this->postJson("/workspace/content/$pid/uploads", ['name' => 'long talk.mp4', 'total_bytes' => 10])->assertOk()
            ->assertJsonPath('upload.id', $up['id'])->assertJsonPath('upload.received_bytes', 4);
        // A piece from the wrong byte is refused with the byte the node waits for.
        $this->post("$url/chunk", ['offset' => 0, 'chunk' => $this->piece('abcd')], ['Accept' => 'application/json'])
            ->assertStatus(409)->assertJsonPath('received_bytes', 4);
        $this->post("$url/chunk", ['offset' => 4, 'chunk' => $this->piece('efgh')], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('done', false);
        $this->assertSame(0, DB::table('media_project_items')->where('project_id', $pid)->count());
        $this->post("$url/chunk", ['offset' => 8, 'chunk' => $this->piece('ij')], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('done', true)->assertJsonPath('upload.status', 'done')->assertJsonCount(1, 'project.items');

        $items = DB::table('media_project_items')->where('project_id', $pid)->get();
        $this->assertCount(1, $items);
        $this->assertSame('recording', $items[0]->kind);
        $this->assertSame(10, (int) $items[0]->bytes);
        $folder = (string) DB::table('media_projects')->where('id', $pid)->value('folder');
        $this->assertSame($folder.'/Recordings/long talk.mp4', $items[0]->path);
        $this->assertSame('abcdefghij', file_get_contents($root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $items[0]->path)));
        $this->assertSame((string) $items[0]->id, (string) DB::table('media_project_uploads')->where('id', $up['id'])->value('item_id'));
        // The waiting file is gone, and a closed upload takes no more pieces.
        $this->assertFileDoesNotExist($root.DIRECTORY_SEPARATOR.'.statecraft-work'.DIRECTORY_SEPARATOR.'uploads'.DIRECTORY_SEPARATOR.$up['id'].'.part');
        $this->post("$url/chunk", ['offset' => 10, 'chunk' => $this->piece('k')], ['Accept' => 'application/json'])->assertStatus(409);
        // The new item plays from the file route.
        $this->get("/workspace/content/$pid/items/{$items[0]->id}/file")->assertOk()->assertHeader('Content-Type', 'video/mp4');
    }

    public function test_a_wrong_final_size_is_refused(): void
    {
        $ann = $this->person('ann@example.test');
        $cy = $this->person('cy@example.test');
        $this->mediaFolder($ann);
        $pid = $this->actingAs($ann)->postJson('/workspace/content', ['name' => 'Talk'])->assertOk()->json('id');

        $up = $this->postJson("/workspace/content/$pid/uploads", ['name' => 'talk.mp4', 'total_bytes' => 10])->assertOk()->json('upload');
        $url = "/workspace/content/$pid/uploads/{$up['id']}";
        $this->post("$url/chunk", ['offset' => 0, 'chunk' => $this->piece('abcd')], ['Accept' => 'application/json'])->assertOk();
        $this->post("$url/chunk", ['offset' => 4, 'chunk' => $this->piece('efgh')], ['Accept' => 'application/json'])->assertOk();
        // The third piece would make 12 bytes of a stated 10.
        $this->post("$url/chunk", ['offset' => 8, 'chunk' => $this->piece('ijkl')], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('reason', 'too_long');
        $this->assertSame(0, DB::table('media_project_items')->where('project_id', $pid)->count());
        $this->assertSame(8, (int) DB::table('media_project_uploads')->where('id', $up['id'])->value('received_bytes'));

        // Only a sound or video file, and only a person who changes the project.
        $this->postJson("/workspace/content/$pid/uploads", ['name' => 'notes.txt', 'total_bytes' => 10])->assertStatus(422);
        $this->actingAs($cy)->postJson("/workspace/content/$pid/uploads", ['name' => 'talk.mp4', 'total_bytes' => 10])->assertNotFound();
        $this->post("$url/chunk", ['offset' => 8, 'chunk' => $this->piece('ij')], ['Accept' => 'application/json'])->assertNotFound();

        // Stop ends the upload and deletes the bytes that arrived.
        $this->actingAs($ann)->deleteJson($url)->assertOk();
        $this->assertSame('stopped', DB::table('media_project_uploads')->where('id', $up['id'])->value('status'));
    }

    // ── The text of a failed job ─────────────────────────────────────────────────────────────

    public function test_a_failed_job_tail_shown_to_a_member_has_no_absolute_path(): void
    {
        $agent = $this->person('agent@example.test', operator: true);
        $mo = $this->person('mo@example.test');
        $org = $this->organization('Film Club', $agent);
        $this->join($org, $mo);
        $pid = $this->actingAs($agent)->postJson('/workspace/content', ['name' => 'Club film', 'organization_id' => $org])->assertOk()->json('id');
        $tail = "/srv/media/organizations/x/Projects/Club/talk.mp4: No such file or directory\n"
            ."Error opening input file '/srv/media/My Videos/a b.mp4'.\n"
            ."C:\\Users\\someone\\media\\talk.mp4 failed\n"
            ."size=  1024kB time=00:00:01 bitrate= 128.0kbits/s speed=1x\n"
            ."#0 /var/www/html/app/Services/Thing.php(12): go()";
        DB::table('media_jobs')->insert([
            'id' => (string) Str::uuid(), 'kind' => 'master', 'owner_kind' => 'organization', 'owner_id' => $org, 'project_id' => $pid,
            'input' => json_encode([]), 'state' => 'failed', 'steps_done' => 1, 'steps_total' => 3, 'step_ms_total' => 0, 'steps_measured' => 0,
            'resume' => json_encode([]), 'attempts' => 1, 'error' => 'A step stopped with an error.', 'output_tail' => $tail,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $shown = (string) $this->actingAs($mo)->getJson("/workspace/content/$pid/data")->assertOk()->json('project.jobs.0.output_tail');
        $this->assertDoesNotMatchRegularExpression('~(^|[\s\'"])/[^\s/]~m', $shown, 'no Unix path');
        $this->assertDoesNotMatchRegularExpression('~[A-Za-z]:\\\\~', $shown, 'no drive path');
        foreach (['/srv', 'organizations/x', 'My Videos', 'Users', 'someone', '/var/www'] as $part) {
            $this->assertStringNotContainsString($part, $shown);
        }
        $this->assertStringContainsString('talk.mp4: No such file or directory', $shown);
        $this->assertStringContainsString("'a b.mp4'", $shown);
        $this->assertStringContainsString('128.0kbits/s', $shown);
        $this->assertStringContainsString('Thing.php(12): go()', $shown);

        // The node operator reads the text as the program wrote it.
        $this->actingAs($agent)->getJson("/workspace/content/$pid/data")->assertOk()->assertJsonPath('project.jobs.0.output_tail', $tail);
        $this->assertSame('a.mp4 and b.mp4', MediaJobText::stripPaths('/x/a.mp4 and C:\\y\\b.mp4'));
        // A path right after a colon, and a file address, lose their folders too. A web address stays.
        $this->assertSame('input:a.mp4 q.mp4 https://example.com/a/b', MediaJobText::stripPaths('input:/srv/a.mp4 file:///srv/q.mp4 https://example.com/a/b'));
    }
}
