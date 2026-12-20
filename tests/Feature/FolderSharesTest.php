<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Folders\ShareConfig;
use App\Services\Folders\ShareData;
use App\Services\Folders\ShareFiles;
use App\Services\Folders\SharePasswords;
use App\Services\Household\HouseholdFiles;
use App\Services\Household\Households;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane home-shares (W-0729): the home file share. The settings of the file server are made from
 * the people and households of the node; a share password is shown once and can be revoked; a
 * person outside the household opens no household share; the locked folder is never shared; the
 * scan brings files written through the share to the node's pages and back.
 *
 * Runs on the sqlite fixture connection. No file server runs here: what a real PC does with the
 * share is not proven by this test.
 */
class FolderSharesTest extends TestCase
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households',
            '2026_12_14_110000_create_household_files', '2027_01_07_170000_create_folder_shares_and_own_sync'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        config(['folders.bind_address' => '192.168.1.20', 'folders.home_network' => '192.168.1.0/24', 'folders.settle_seconds' => 0]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function join(string $householdId, User $u, string $role): void
    {
        DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $householdId, 'user_id' => $u->id, 'role' => $role,
            'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    /** A household of Ann (head), Bo (adult), Cy (child) and Dee (guest), and Eve outside it. Everyone makes a share password. */
    private function home(): array
    {
        $people = [];
        foreach (['ann', 'bo', 'cy', 'dee', 'eve'] as $n) {
            $people[$n] = $this->person("$n@example.test");
        }
        $hid = (string) app(Households::class)->home((string) $people['ann']->id)->id;
        $this->join($hid, $people['bo'], 'adult');
        $this->join($hid, $people['cy'], 'child');
        $this->join($hid, $people['dee'], 'guest');
        $names = [];
        $passwords = [];
        foreach ($people as $n => $u) {
            $made = app(SharePasswords::class)->make((string) $u->id, (string) $u->name);
            $this->assertIsArray($made);
            $names[$n] = $made['username'];
            $passwords[$n] = $made['password'];
        }

        return [$people, $hid, $names, $passwords];
    }

    private function householdShare(array $made, string $hid): ?array
    {
        foreach ($made['shares'] as $s) {
            if (str_ends_with($s['path'], '/households/'.$hid)) {
                return $s;
            }
        }

        return null;
    }

    public function test_the_configuration_has_one_user_per_member_no_guest_access_the_bind_address_and_no_locked_folder(): void
    {
        [$people, $hid, $names, $passwords] = $this->home();
        $node = app(ShareData::class)->collect();
        $made = ShareConfig::generate($node);
        $this->assertTrue($made['ok'], (string) $made['reason']);

        // One sign-in per person with a share password: the four members and Eve.
        $this->assertEqualsCanonicalizing(array_values($names), $made['users']);
        $this->assertCount(5, array_filter(explode("\n", $made['files']['smbpasswd'])));
        $this->assertCount(5, array_filter(explode("\n", $made['files']['users'])));

        // The household share: every member opens it; head, adult and child write; the guest only reads.
        $share = $this->householdShare($made, $hid);
        $this->assertNotNull($share);
        $this->assertEqualsCanonicalizing([$names['ann'], $names['bo'], $names['cy'], $names['dee']], $share['valid']);
        $this->assertEqualsCanonicalizing([$names['ann'], $names['bo'], $names['cy']], $share['write']);

        $conf = $made['files']['smb.conf'];
        // No access without a sign-in.
        $this->assertStringContainsString('map to guest = Never', $conf);
        $this->assertStringContainsString('restrict anonymous = 2', $conf);
        $this->assertStringNotContainsString('guest ok = yes', $conf);
        $this->assertSame(count($made['shares']), substr_count($conf, 'guest ok = no'));
        // The bind address and the home network.
        $this->assertStringContainsString('# Bind address: 192.168.1.20', $conf);
        $this->assertStringContainsString('hosts allow = 192.168.1.0/24', $conf);
        $this->assertStringContainsString('hosts deny = 0.0.0.0/0', $conf);
        // Links never lead out of a share, and a computer cannot make one.
        foreach (['follow symlinks = no', 'wide links = no', 'allow insecure wide links = no', 'unix extensions = no'] as $line) {
            $this->assertStringContainsString($line, $conf);
        }
        // No share points at the locked folder, and no password is in any file.
        foreach ($made['shares'] as $s) {
            $this->assertStringNotContainsString('/locked', $s['path']);
        }
        foreach ($made['files'] as $text) {
            foreach ($passwords as $p) {
                $this->assertStringNotContainsString($p, $text);
            }
        }
        // A folder named as never shared is left out, whatever share would point at it.
        $node['never_shared'] = ['locked', 'people/'.$people['eve']->id];
        $without = ShareConfig::generate($node);
        $this->assertCount(count($made['shares']) - 1, $without['shares']);
        foreach ($without['shares'] as $s) {
            $this->assertStringNotContainsString((string) $people['eve']->id, $s['path']);
        }

        // An address that the internet reaches is refused: no share, no sign-in.
        $node['bind_address'] = '203.0.113.9';
        $public = ShareConfig::generate($node);
        $this->assertFalse($public['ok']);
        $this->assertSame([], $public['shares']);
        $this->assertSame('', $public['files']['smbpasswd']);
        // The default address reaches nothing outside the box: the share stays off.
        $node['bind_address'] = '127.0.0.1';
        $this->assertFalse(ShareConfig::generate($node)['ok']);
    }

    public function test_a_share_password_is_shown_once_and_a_revoke_removes_the_user_at_the_next_generation(): void
    {
        $ann = $this->person('ann@example.test');
        app(Households::class)->home((string) $ann->id);

        $made = $this->actingAs($ann)->postJson('/settings/folders/password')->assertOk()->assertHeader('Cache-Control')->json('made');
        $password = (string) $made['password'];
        $this->assertMatchesRegularExpression('/^[a-z2-9]{5}(-[a-z2-9]{5}){3}$/', $password);
        $this->assertNotSame('pw', $password);

        // Only the NT hash is kept, encrypted. The password is nowhere in the row.
        $row = DB::table('folder_share_logins')->where('user_id', $ann->id)->first();
        $this->assertStringNotContainsString($password, json_encode($row));
        $this->assertSame(SharePasswords::ntHash($password), Crypt::decryptString((string) $row->nt_hash));
        // The NT hash is MD4 of the password in UTF-16LE (a published test value).
        $this->assertSame('8846F7EAEE8FB117AD06BDD830B7586C', SharePasswords::ntHash('password'));

        // The page shows the sign-in name, never the password again.
        $page = $this->actingAs($ann)->getJson('/settings/folders/data')->assertOk();
        $this->assertTrue($page->json('live'));
        $this->assertSame($made['username'], $page->json('username'));
        $this->assertStringNotContainsString($password, $page->getContent());
        $this->assertNotEmpty($page->json('shares'));
        $this->assertStringStartsWith('\\\\192.168.1.20\\', $page->json('shares.0.windows'));
        $this->assertStringStartsWith('smb://192.168.1.20/', $page->json('shares.0.mac'));
        $this->assertContains($made['username'], ShareConfig::generate(app(ShareData::class)->collect())['users']);

        // A revoke removes the hash. The next generation has no such user and no share for her.
        $this->actingAs($ann)->deleteJson('/settings/folders/password')->assertOk()->assertJsonPath('state.live', false);
        $this->assertNull(DB::table('folder_share_logins')->where('user_id', $ann->id)->value('nt_hash'));
        $next = ShareConfig::generate(app(ShareData::class)->collect());
        $this->assertNotContains($made['username'], $next['users']);
        $this->assertSame([], $next['shares']);
        $this->assertStringNotContainsString($made['username'], $next['files']['smbpasswd']);

        // A new password keeps the same sign-in name and number.
        $again = app(SharePasswords::class)->make((string) $ann->id, 'Ann');
        $this->assertSame($made['username'], $again['username']);
        $this->assertNotSame($password, $again['password']);
        $this->assertSame(1, DB::table('folder_share_logins')->count());
    }

    public function test_a_person_outside_the_household_is_in_no_household_share_and_the_head_sets_the_rules(): void
    {
        [$people, $hid, $names] = $this->home();
        $made = ShareConfig::generate(app(ShareData::class)->collect());
        foreach ($made['shares'] as $s) {
            if (in_array($names['eve'], $s['valid'], true)) {
                $this->assertSame([$names['eve']], $s['valid'], 'Eve opens her own folder only.');
                $this->assertStringEndsWith('/people/'.$people['eve']->id, $s['path']);
            }
        }
        $this->assertNotContains($names['eve'], $this->householdShare($made, $hid)['valid']);

        // Only the head changes the rules.
        $this->actingAs($people['bo'])->postJson("/settings/folders/households/$hid", ['child_write' => false, 'guest_access' => 'none'])->assertForbidden();
        $this->actingAs($people['eve'])->postJson("/settings/folders/households/$hid", ['child_write' => false, 'guest_access' => 'none'])->assertForbidden();
        $this->actingAs($people['ann'])->postJson("/settings/folders/households/$hid", ['child_write' => false, 'guest_access' => 'none'])->assertOk();

        $share = $this->householdShare(ShareConfig::generate(app(ShareData::class)->collect()), $hid);
        $this->assertEqualsCanonicalizing([$names['ann'], $names['bo'], $names['cy']], $share['valid']);
        $this->assertEqualsCanonicalizing([$names['ann'], $names['bo']], $share['write']);

        // A member who left is in the share no more.
        DB::table('household_members')->where('household_id', $hid)->where('user_id', $people['bo']->id)->update(['status' => 'left']);
        $share = $this->householdShare(ShareConfig::generate(app(ShareData::class)->collect()), $hid);
        $this->assertNotContains($names['bo'], $share['valid']);
    }

    public function test_the_app_container_makes_the_settings_folder_with_the_app_owner_before_docker_can(): void
    {
        // W-0729: the folder the node writes and the file server reads (read only). When the server
        // started first, Docker made it as root. The app container entrypoint runs as root at every
        // start (a fresh install and every box update), makes the folder owned by www-data, gives a
        // root-owned folder back, and says so plainly when it cannot.
        $nl = "\n";
        $dir = storage_path('app/'.trim((string) config('folders.config_dir', 'folders-config'), '/'));
        $this->assertSame(str_replace('\\', '/', base_path('storage/app/folders-config')), str_replace('\\', '/', $dir));
        $entry = (string) file_get_contents(base_path('docker/php/entrypoint.sh'));
        $this->assertStringContainsString('FOLDERS_CONFIG=/var/www/html/storage/app/folders-config', $entry);
        $this->assertStringContainsString('mkdir -p "$FOLDERS_CONFIG"', $entry);
        $this->assertStringContainsString('chown www-data:www-data "$FOLDERS_CONFIG"', $entry);
        $this->assertStringContainsString('chown -R www-data:www-data "$FOLDERS_CONFIG"', $entry);
        $this->assertStringContainsString('the owner was corrected to www-data', $entry);
        $this->assertStringContainsString('Give it to www-data on the host.', $entry);
        // The step comes before the hand-off to php-fpm.
        $this->assertLessThan(strrpos($entry, 'exec docker-php-entrypoint'), strpos($entry, 'FOLDERS_CONFIG='));

        // A box update never writes under storage/app: the folder is not in git, and the ignore
        // file of storage/app is the one from before this row.
        $this->assertFileDoesNotExist(base_path('storage/app/folders-config/.gitignore'));
        $this->assertSame('*'.$nl.'!private/'.$nl.'!public/'.$nl.'!.gitignore'.$nl,
            str_replace("\r\n", $nl, (string) file_get_contents(base_path('storage/app/.gitignore'))));
        $this->assertFileExists(base_path('tests/deploy/test_storage_app_tracked.sh'));
        // The folder in the compose file is the same one.
        $this->assertStringContainsString('./storage/app/folders-config:/config:ro', (string) file_get_contents(base_path('docker-compose.yml')));
    }

    public function test_the_generator_is_a_pure_function_of_the_node_data(): void
    {
        $a = '00000000-0000-4000-8000-00000000000a';
        $b = '00000000-0000-4000-8000-00000000000b';
        $h = '00000000-0000-4000-8000-0000000000aa';
        $node = [
            'server_name' => 'home box', 'bind_address' => '10.0.0.5', 'home_network' => '10.0.0.0/24', 'root' => '/shares', 'group_id' => 33,
            'never_shared' => ['locked'],
            'logins' => [
                $a => ['username' => 'ann', 'uid' => 21000, 'nt_hash' => '8846F7EAEE8FB117AD06BDD830B7586C', 'changed_at' => 1767225600, 'name' => 'Ann'],
                $b => ['username' => 'bo', 'uid' => 21001, 'nt_hash' => '8846F7EAEE8FB117AD06BDD830B7586C', 'changed_at' => 1767225600, 'name' => 'Bo'],
            ],
            'households' => [['id' => $h, 'name' => 'Elm house', 'child_write' => true, 'guest_access' => 'read',
                'members' => [['user_id' => $a, 'role' => 'head'], ['user_id' => $b, 'role' => 'guest']]]],
        ];
        $first = ShareConfig::generate($node);
        $this->assertSame($first, ShareConfig::generate($node));
        // The order of the input does not change the output.
        $shuffled = $node;
        $shuffled['logins'] = array_reverse($node['logins'], true);
        $shuffled['households'][0]['members'] = array_reverse($node['households'][0]['members']);
        $this->assertSame($first, ShareConfig::generate($shuffled));
        // Nothing of the machine is read: no table is needed.
        Schema::dropIfExists('folder_share_logins');
        $this->assertSame($first, ShareConfig::generate($node));

        $this->assertSame(['ann', 'bo'], $first['users']);
        $this->assertSame("ann 21000\nbo 21001\n", $first['files']['users']);
        $this->assertStringContainsString('ann:21000:'.str_repeat('X', 32).':8846F7EAEE8FB117AD06BDD830B7586C:[U          ]:LCT-', $first['files']['smbpasswd']);
        $share = $first['shares'][2];
        $this->assertSame('elm-house', $share['name']);
        $this->assertSame(['ann', 'bo'], $share['valid']);
        $this->assertSame(['ann'], $share['write'], 'A guest never writes.');

        // A row of the wrong shape is left out: a name with a path in it, a hash that is not a hash.
        $bad = $node;
        $bad['logins'][$b]['username'] = '../bo';
        $bad['logins'][$a]['nt_hash'] = 'plain text';
        $this->assertSame([], ShareConfig::generate($bad)['users']);
    }

    public function test_the_scan_brings_share_files_to_the_node_pages_and_node_removals_leave_the_share(): void
    {
        Storage::fake('local');
        config(['household.files.disk' => 'local']);
        @mkdir(Storage::disk('local')->path(''), 0777, true);
        [$people, $hid] = $this->home();
        $files = app(ShareFiles::class);
        $node = app(ShareData::class)->collect();
        $files->ensure($node);
        $dir = $files->full('folders/households/'.$hid);
        $this->assertDirectoryExists($dir);
        $this->assertDirectoryExists($files->full('folders/people/'.$people['ann']->id));

        // A file written through the share appears on the household files list, once.
        file_put_contents($dir.'/notes.txt', 'shopping');
        @mkdir($dir.'/photos');
        file_put_contents($dir.'/photos/beach.jpg', 'jpeg');
        // A link out of the folder and a hidden file are left alone.
        @symlink(__FILE__, $dir.'/escape.txt');
        file_put_contents($dir.'/.hidden', 'x');
        $scan = $files->scan($node);
        $this->assertSame(2, $scan['added']);
        $rows = DB::table('household_files')->where('household_id', $hid)->whereNull('deleted_at')->orderBy('name')->get();
        $this->assertSame(['notes.txt', 'photos/beach.jpg'], $rows->pluck('name')->all());
        $this->assertSame('folders/households/'.$hid.'/notes.txt', $rows[0]->path);
        $this->assertSame('text/plain', $rows[0]->mime);
        $this->assertSame(8, (int) $rows[0]->bytes);
        $this->assertSame(0, $files->scan($node)['added'], 'A second scan adds nothing.');

        // A file changed through the share gets its new size.
        file_put_contents($dir.'/notes.txt', 'shopping and more');
        $this->assertSame(1, $files->scan($node)['changed']);
        $this->assertSame(17, (int) DB::table('household_files')->where('id', $rows[0]->id)->value('bytes'));

        // A file the node removes is gone from the share.
        $this->assertNull(app(HouseholdFiles::class)->delete((string) $people['ann']->id, $hid, (string) $rows[0]->id));
        $this->assertFileDoesNotExist($dir.'/notes.txt');
        $this->assertSame(0, $files->scan($node)['added']);

        // A file uploaded on the page moves into the shared folder under its name.
        $this->assertNull(app(HouseholdFiles::class)->add((string) $people['bo']->id, $hid, UploadedFile::fake()->createWithContent('plan.pdf', 'pdf bytes')));
        $this->assertSame(1, $files->scan($node)['moved']);
        $this->assertFileExists($dir.'/plan.pdf');
        $plan = DB::table('household_files')->where('household_id', $hid)->where('name', 'plan.pdf')->first();
        $this->assertSame('folders/households/'.$hid.'/plan.pdf', $plan->path);
        $this->assertSame(0, array_sum($files->scan($node)), 'A settled folder changes nothing.');

        // A file renamed on the page takes its new name in the share.
        $this->assertNull(app(HouseholdFiles::class)->rename((string) $people['bo']->id, $hid, (string) $plan->id, 'house plan'));
        $this->assertSame(1, $files->scan($node)['moved']);
        $this->assertFileExists($dir.'/house plan.pdf');
        $this->assertFileDoesNotExist($dir.'/plan.pdf');

        // A file removed through the share is marked deleted on the page.
        unlink($dir.'/photos/beach.jpg');
        $this->assertSame(1, $files->scan($node)['removed']);
        $this->assertNotNull(DB::table('household_files')->where('id', $rows[1]->id)->value('deleted_at'));

        // The own folder: listed for its owner, and no name leads out of it.
        file_put_contents($files->full('folders/people/'.$people['ann']->id).'/cv.odt', 'cv');
        $this->assertSame(['cv.odt'], array_column($files->personal((string) $people['ann']->id), 'name'));
        $this->assertNull($files->personalFile((string) $people['ann']->id, '../'.$people['bo']->id.'/x'));
        $this->assertNotNull($files->personalFile((string) $people['ann']->id, 'cv.odt'));
        $this->actingAs($people['ann'])->get('/settings/folders/file?path=cv.odt')->assertOk();
        $this->actingAs($people['bo'])->get('/settings/folders/file?path=cv.odt')->assertNotFound();
    }
}
