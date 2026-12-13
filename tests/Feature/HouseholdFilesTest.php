<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Household\HouseholdFiles;
use App\Services\Household\Households;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Household files: members read and download, guests do not add, outsiders find nothing,
 * and a file name never becomes part of a path. Runs on the sqlite fixture connection.
 */
class HouseholdFilesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('household_files');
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households', '2026_12_14_110000_create_household_files'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Storage::fake('local');
    }

    private function user(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** Head $a with $b joined in the given role. Returns the household id. */
    private function pair(User $a, User $b, string $role = 'adult'): string
    {
        $h = app(Households::class)->home($a->id);
        $this->actingAs($a)->postJson("/household/{$h->id}/invite", ['email' => $b->email, 'role' => $role])->assertOk();
        $this->actingAs($b)->postJson("/household/{$h->id}/respond", ['accept' => true])->assertOk();

        return $h->id;
    }

    /** Send one file to the household as $u. */
    private function send(User $u, string $hid, string $name, int $kilobytes = 4, array $extra = [])
    {
        return $this->actingAs($u)->post("/household/$hid/files", ['file' => UploadedFile::fake()->create($name, $kilobytes)] + $extra, ['Accept' => 'application/json']);
    }

    public function test_a_member_adds_a_file_and_another_member_reads_and_downloads_it(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $hid = $this->pair($a, $b);

        $file = UploadedFile::fake()->createWithContent('Lease 2027.pdf', str_repeat('x', 4 * 1024));
        $list = $this->actingAs($a)->post("/household/$hid/files", ['file' => $file], ['Accept' => 'application/json'])->assertOk()->json();
        $this->assertSame(['Lease 2027.pdf'], array_column($list['data'], 'name'));
        $this->assertTrue($list['can_add']);
        $row = DB::table('household_files')->where('household_id', $hid)->first();
        $this->assertSame("households/$hid/{$row->id}", $row->path);
        $this->assertSame('application/pdf', $row->mime);
        Storage::disk('local')->assertExists($row->path);

        $seen = $this->actingAs($b)->getJson("/household/$hid/files")->assertOk()->json('data');
        $this->assertSame('Lease 2027.pdf', $seen[0]['name']);
        $this->assertSame('Ann', $seen[0]['added_by']);
        $this->assertFalse($seen[0]['can_change'], 'A member who did not add the file and is not the head does not change it.');

        $down = $this->actingAs($b)->get("/household/$hid/files/{$row->id}")->assertOk();
        $this->assertStringContainsString('attachment', (string) $down->headers->get('content-disposition'));
        $this->assertStringContainsString('Lease 2027.pdf', (string) $down->headers->get('content-disposition'));
        $this->assertStringStartsWith('application/pdf', (string) $down->headers->get('content-type'));
        $this->assertSame('nosniff', $down->headers->get('x-content-type-options'));
        $this->assertSame(4 * 1024, strlen($down->streamedContent()));
    }

    public function test_a_guest_reads_and_downloads_and_does_not_add_rename_or_delete(): void
    {
        $a = $this->user('ann@example.test');
        $g = $this->user('gus@example.test');
        $hid = $this->pair($a, $g, 'guest');
        $this->send($a, $hid, 'plan.txt')->assertOk();
        $id = DB::table('household_files')->where('household_id', $hid)->value('id');

        $list = $this->actingAs($g)->getJson("/household/$hid/files")->assertOk()->json();
        $this->assertFalse($list['can_add']);
        $this->assertSame(['plan.txt'], array_column($list['data'], 'name'));
        $this->actingAs($g)->get("/household/$hid/files/$id")->assertOk();

        $this->send($g, $hid, 'mine.pdf')->assertStatus(403);
        $this->actingAs($g)->patchJson("/household/$hid/files/$id", ['name' => 'other.txt'])->assertStatus(403);
        $this->actingAs($g)->deleteJson("/household/$hid/files/$id")->assertStatus(403);
        $this->assertSame(1, DB::table('household_files')->whereNull('deleted_at')->count());
        $this->assertSame('plan.txt', DB::table('household_files')->where('id', $id)->value('name'));
    }

    public function test_a_person_outside_the_household_finds_nothing(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $c = $this->user('cy@example.test');
        $hid = $this->pair($a, $b);
        $this->send($a, $hid, 'plan.pdf')->assertOk();
        $id = DB::table('household_files')->where('household_id', $hid)->value('id');

        $this->actingAs($c)->getJson("/household/$hid/files")->assertNotFound();
        $this->actingAs($c)->get("/household/$hid/files/$id")->assertNotFound();
        $this->send($c, $hid, 'x.pdf')->assertNotFound();
        $this->actingAs($c)->patchJson("/household/$hid/files/$id", ['name' => 'x.pdf'])->assertNotFound();
        $this->actingAs($c)->deleteJson("/household/$hid/files/$id")->assertNotFound();
        // A file is reached only through its own household. Cy's own household does not open it.
        $own = app(Households::class)->home($c->id)->id;
        $this->actingAs($c)->get("/household/$own/files/$id")->assertNotFound();
        // An invited person who has not joined is still outside. A member who left is outside again.
        $d = $this->user('di@example.test');
        $this->actingAs($a)->postJson("/household/$hid/invite", ['email' => $d->email, 'role' => 'adult'])->assertOk();
        $this->actingAs($d)->get("/household/$hid/files/$id")->assertNotFound();
        app(Households::class)->remove($b->id, $hid, $b->id);
        $this->actingAs($b)->get("/household/$hid/files/$id")->assertNotFound();
        $this->assertSame(1, DB::table('household_files')->whereNull('deleted_at')->count());
    }

    public function test_a_name_with_a_path_in_it_is_harmless(): void
    {
        $a = $this->user('ann@example.test');
        $hid = app(Households::class)->home($a->id)->id;

        $this->assertSame('passwd.pdf', HouseholdFiles::safeName('../../etc/passwd.pdf'));
        $this->assertSame('boot.pdf', HouseholdFiles::safeName('..\\..\\windows\\boot.pdf'));
        $this->assertSame('env.txt', HouseholdFiles::safeName("  ..env\0.txt"));
        $this->assertSame('file', HouseholdFiles::safeName('../'));
        $this->assertSame('a b.pdf', HouseholdFiles::safeName("a\r\n\"b\".pdf"));

        // The name field carries a path. The file still lands in the household folder under its own id.
        $this->send($a, $hid, 'plain.pdf', 4, ['name' => '../../../outside/evil.pdf'])->assertOk();
        $row = DB::table('household_files')->where('household_id', $hid)->first();
        $this->assertSame('evil.pdf', $row->name);
        $this->assertSame("households/$hid/{$row->id}", $row->path);
        $this->assertSame(["households/$hid/{$row->id}"], Storage::disk('local')->allFiles());

        // A rename with a path keeps the last part only, and keeps the ending, so the kind of file does not change.
        $this->actingAs($a)->patchJson("/household/$hid/files/{$row->id}", ['name' => '../../up/report.html'])->assertOk();
        $this->assertSame('report.html.pdf', DB::table('household_files')->where('id', $row->id)->value('name'));
        $this->assertSame("households/$hid/{$row->id}", DB::table('household_files')->where('id', $row->id)->value('path'));
        $down = $this->actingAs($a)->get("/household/$hid/files/{$row->id}")->assertOk();
        $this->assertStringContainsString('report.html.pdf', (string) $down->headers->get('content-disposition'));
        $this->assertStringNotContainsString('..', str_replace('report.html.pdf', '', (string) $down->headers->get('content-disposition')));

        // The address itself takes a file id only.
        $this->actingAs($a)->get("/household/$hid/files/..%2F..%2F.env")->assertNotFound();
    }

    public function test_the_type_list_and_the_size_limit_hold(): void
    {
        $a = $this->user('ann@example.test');
        $hid = app(Households::class)->home($a->id)->id;
        config(['household.files.max_mb' => 1]);

        $this->send($a, $hid, 'run.php')->assertStatus(422);
        $this->send($a, $hid, 'page.html')->assertStatus(422);
        $this->send($a, $hid, 'tool.exe')->assertStatus(422);
        $this->send($a, $hid, 'noending')->assertStatus(422);
        $this->send($a, $hid, 'big.pdf', 1500)->assertStatus(422);
        $this->assertSame(0, DB::table('household_files')->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->send($a, $hid, 'PHOTO.JPG', 900)->assertOk();
        // The household total is a limit too.
        config(['household.files.max_total_mb' => 1]);
        $this->send($a, $hid, 'more.pdf', 900)->assertStatus(422);
        $this->assertSame(1, DB::table('household_files')->count());
    }

    public function test_the_uploader_or_the_head_renames_and_deletes(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $hid = $this->pair($a, $b);
        $this->send($a, $hid, 'heads.pdf')->assertOk();
        $this->send($b, $hid, 'bos.pdf')->assertOk();
        $heads = DB::table('household_files')->where('name', 'heads.pdf')->first();
        $bos = DB::table('household_files')->where('name', 'bos.pdf')->first();

        // Bo changes his own file and not the head's.
        $this->actingAs($b)->patchJson("/household/$hid/files/{$heads->id}", ['name' => 'x.pdf'])->assertStatus(403);
        $this->actingAs($b)->deleteJson("/household/$hid/files/{$heads->id}")->assertStatus(403);
        $this->actingAs($b)->patchJson("/household/$hid/files/{$bos->id}", ['name' => 'Bo list'])->assertOk();
        $this->assertSame('Bo list.pdf', DB::table('household_files')->where('id', $bos->id)->value('name'));
        // The head deletes any file. The bytes go with it, and the address stops working.
        $this->actingAs($a)->deleteJson("/household/$hid/files/{$bos->id}")->assertOk()->assertJsonCount(1, 'data');
        Storage::disk('local')->assertMissing($bos->path);
        Storage::disk('local')->assertExists($heads->path);
        $this->actingAs($b)->get("/household/$hid/files/{$bos->id}")->assertNotFound();
        $this->assertNotNull(DB::table('household_files')->where('id', $bos->id)->value('deleted_at'));
    }
}
