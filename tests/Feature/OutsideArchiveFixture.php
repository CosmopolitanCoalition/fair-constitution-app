<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\OutsideArchive\ArchiveReader;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1114: the tables, the people and the made-up export files of the archive tests. The export files
 * are made in the test. No real export and no real person is in them. No network call is made.
 */
trait OutsideArchiveFixture
{
    private string $tmp;

    private function bootArchive(): void
    {
        foreach (['users', 'organizations', 'org_memberships', 'org_staff_grants'] as $t) {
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
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('status')->default('active');
            $t->uuid('agent_user_id')->nullable();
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households',
            '2026_12_18_140000_create_feed_posts', '2026_12_26_150000_create_post_files_and_reach', '2027_01_06_170000_create_import_runs_and_items',
            '2027_02_02_140000_create_outside_archive'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        if (! Schema::hasColumn('import_runs', 'owner_kind')) {
            Schema::table('import_runs', function ($t) {
                $t->string('owner_kind', 16)->nullable();
                $t->uuid('owner_id')->nullable();
            });
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, ThrottleRequests::class]);
        Http::fake();
        $this->tmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'oa-'.Str::lower(Str::random(12));
        mkdir($this->tmp.'/disk', 0777, true);
        config(['filesystems.disks.oatest' => ['driver' => 'local', 'root' => $this->tmp.'/disk'], 'outside_archive.disk' => 'oatest', 'posts.files.disk' => 'oatest',
            'import_tools.keep_free_percent' => 0, 'import_tools.keep_free_min_mb' => 0]);
    }

    private function clearArchive(): void
    {
        $drop = function (string $dir) use (&$drop): void {
            foreach (scandir($dir) ?: [] as $n) {
                if ($n !== '.' && $n !== '..') {
                    is_dir("$dir/$n") ? $drop("$dir/$n") : @unlink("$dir/$n");
                }
            }
            @rmdir($dir);
        };
        is_dir($this->tmp) && $drop($this->tmp);
    }

    private function person(string $name): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst($name), 'email' => $name.'@example.test', 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function organization(User $agent, User ...$members): string
    {
        $id = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $id, 'name' => 'The Garden Club', 'agent_user_id' => $agent->id, 'created_at' => now(), 'updated_at' => now()]);
        foreach ($members as $m) {
            DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $id, 'user_id' => $m->id, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $id;
    }

    /** @param  array<string, mixed>  $files  name => text, or a value written as JSON */
    private function zip(array $files, string $name = 'export.zip'): string
    {
        $path = $this->tmp.'/'.$name;
        @unlink($path);
        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::CREATE);
        foreach ($files as $entry => $text) {
            $zip->addFromString($entry, is_string($text) ? $text : (string) json_encode($text));
        }
        $zip->close();

        return $path;
    }

    /** Sends a zip through the web in one piece. Returns the id of the export file. */
    private function send(User $user, string $path, array $choices = []): string
    {
        $made = $this->actingAs($user)->postJson('/posts/archive/uploads', $choices + ['name' => basename($path), 'bytes' => filesize($path)])->assertOk()->json();
        $this->actingAs($user)->post("/posts/archive/uploads/{$made['id']}/pieces", ['offset' => 0, 'piece' => new \Illuminate\Http\UploadedFile($path, 'piece', null, null, true)], ['Accept' => 'application/json'])
            ->assertOk()->assertJson(['state' => 'waiting']);

        return $made['id'];
    }

    /** Sends a zip and reads it to the end. Returns the state and the counts, with the reason and the problems. */
    private function bring(User $user, string $path, array $choices = []): array
    {
        $id = $this->send($user, $path, $choices);
        while (app(ArchiveReader::class)->work($id, 60) === 'reading');

        return collect($this->actingAs($user)->getJson('/posts/archive/uploads?owner='.($choices['owner'] ?? 'me'))->assertOk()->json('data'))->firstWhere('id', $id);
    }

    /** The archive of a person, newest first: [kind, text, date, names and states of the files]. */
    private function rows(User $user, string $query = ''): array
    {
        return array_map(fn ($p) => [$p['kind'], $p['text'], $p['posted_at'], array_map(fn ($f) => $f['state'] === 'kept' ? $f['name'] : $f['state'], $p['files'])],
            $this->actingAs($user)->getJson('/posts/archive?'.$query)->assertOk()->json('data'));
    }
}
