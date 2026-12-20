<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Account\AccountPurge;
use App\Services\Household\Households;
use App\Support\ApiKeys;
use App\Support\SecretVault;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane account-close-export (W-0651): a person's data export and the close of an account from the
 * My data page. Runs on the sqlite fixture connection with a minimal users table and a throwaway disk.
 */
class AccountCloseExportTest extends TestCase
{
    private string $tmp;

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
            $t->string('timezone')->default('UTC');
            $t->boolean('is_operator')->default(false);
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('user_sessions');
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_12_140000_owned_credentials',
            '2026_12_12_160000_signin_providers_and_two_factor', '2026_12_12_180000_passkeys_and_reset_links', '2026_12_12_200000_create_user_sessions_table',
            '2026_12_13_120000_create_households', '2026_12_14_100000_household_decision_rule_and_successor', '2026_12_17_120000_create_device_pairings',
            '2026_12_19_100000_create_direct_messages', '2027_01_06_130000_create_account_exports_and_closures'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->tmp = str_replace('\\', '/', sys_get_temp_dir()).'/ace-'.getmypid().'-'.Str::random(8);
        mkdir($this->tmp, 0700, true);
        config([
            'filesystems.disks.acetest' => ['driver' => 'local', 'root' => $this->tmp],
            'account.export.disk' => 'acetest', 'household.files.disk' => 'acetest', 'messages.attachments.disk' => 'acetest', 'posts.files.disk' => 'acetest',
            'account.close.wait_days' => 30, 'account.export.link_minutes' => 15, 'account.export.batch_files' => 1, 'account.export.free_margin' => 0,
        ]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function tearDown(): void
    {
        $this->dropDir($this->tmp);
        parent::tearDown();
    }

    private function dropDir(string $dir): void
    {
        foreach (glob($dir.'/{,.}*', GLOB_BRACE) ?: [] as $p) {
            if (basename($p) === '.' || basename($p) === '..') {
                continue;
            }
            is_dir($p) ? $this->dropDir($p) : @unlink($p);
        }
        @rmdir($dir);
    }

    private function user(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function note(User $u, string $body): void
    {
        DB::table('personal_notes')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'body' => $body, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** A direct conversation between two people with one message and, when given, one attachment. */
    private function conversation(User $a, User $b, string $text, ?string $file = null): string
    {
        $cid = (string) Str::uuid();
        DB::table('dm_conversations')->insert(['id' => $cid, 'kind' => 'direct', 'direct_key' => $a->id.'|'.$b->id, 'created_by' => $a->id, 'mode' => 'sealed',
            'last_seq' => 1, 'last_activity_ms' => 1, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([$a, $b] as $u) {
            DB::table('dm_members')->insert(['id' => (string) Str::uuid(), 'conversation_id' => $cid, 'user_id' => $u->id, 'label' => $u->name, 'created_at' => now(), 'updated_at' => now()]);
        }
        $mid = (string) Str::uuid();
        DB::table('dm_messages')->insert(['id' => $mid, 'conversation_id' => $cid, 'seq' => 1, 'sender_user_id' => $a->id, 'sender_label' => $a->name,
            'kind' => $file ? 'file' : 'text', 'body_sealed' => SecretVault::seal('dm:'.$cid, $text), 'delivery' => 'here', 'created_at' => now()]);
        if ($file !== null) {
            $path = 'messages/'.$cid.'/'.Str::uuid();
            Storage::disk('acetest')->put($path, $file);
            DB::table('dm_attachments')->insert(['id' => (string) Str::uuid(), 'conversation_id' => $cid, 'message_id' => $mid, 'user_id' => $a->id,
                'name' => 'plan.txt', 'mime' => 'text/plain', 'bytes' => strlen($file), 'path' => $path, 'created_at' => now()]);
        }

        return $cid;
    }

    /** Every entry of a zip archive as name => text. */
    private function archive(string $exportId): array
    {
        $path = Storage::disk('acetest')->path((string) DB::table('account_exports')->where('id', $exportId)->value('path'));
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($path) === true, 'The archive opens.');
        $out = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            $out[$name] = (string) $zip->getFromIndex($i);
        }
        $zip->close();

        return $out;
    }

    private function closeAs(User $u, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($u)->postJson('/settings/my-data/close', $extra + ['password' => 'pw', 'confirm' => strtoupper($u->email)]);
    }

    /** W-0651 done-when: the export and the close are done from a page, the My data page of Settings. */
    public function test_the_my_data_page_holds_the_export_and_the_close(): void
    {
        $ann = $this->user('ann@example.test');
        $this->actingAs($ann)->get('/settings/my-data')->assertOk()
            ->assertInertia(fn (\Inertia\Testing\AssertableInertia $p) => $p->component('Personal/MyData'));
        $page = (string) file_get_contents(resource_path('js/Pages/Personal/MyData.vue'));
        foreach (["'/settings/my-data/exports', 'POST'", '/settings/my-data/exports/${e.id}/link', "'/settings/my-data/close', 'POST'"] as $call) {
            $this->assertStringContainsString($call, $page, "The My data page calls $call.");
        }
    }

    public function test_the_export_holds_the_persons_rows_and_no_row_of_another_person_and_no_secret(): void
    {
        $ann = $this->user('ann@example.test');
        $bo = $this->user('bo@example.test');
        $cy = $this->user('cy@example.test');
        $this->note($ann, 'Ann private note');
        $this->note($cy, 'Cy private note');
        $cal = (string) Str::uuid();
        DB::table('personal_calendars')->insert(['id' => $cal, 'user_id' => $ann->id, 'name' => 'Mine', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('personal_events')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'calendar_id' => $cal, 'title' => 'Dentist',
            'starts_at' => '2027-02-01 09:00:00', 'ends_at' => '2027-02-01 10:00:00', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('crm_contacts')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'name' => 'Dana Example', 'email' => 'dana@example.test', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('crm_contacts')->insert(['id' => (string) Str::uuid(), 'user_id' => $cy->id, 'name' => 'Cy Contact', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('personal_tasks')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'title' => 'Water plants', 'created_at' => now(), 'updated_at' => now()]);
        $mine = $this->conversation($ann, $bo, 'Lunch at noon?', 'attachment-bytes');
        $this->conversation($bo, $cy, 'Not for Ann');
        // A stored secret of Ann's. The value is built from pieces, so no scanner mistakes it for a real key.
        $plain = implode('-', ['fixture', 'value', 'abc123xyz']);
        $sealed = SecretVault::seal((string) $ann->id, $plain);
        DB::table('user_secrets')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'owner_type' => 'user', 'owner_id' => $ann->id,
            'name' => 'Weather service', 'provider' => 'weather', 'ciphertext' => $sealed, 'hint' => '…z123', 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($ann)->postJson('/settings/my-data/estimate', ['include_media' => false])->assertOk()->assertJsonPath('files', 1)->assertJsonPath('fits', true);
        $this->actingAs($ann)->postJson('/settings/my-data/exports', ['include_media' => false])->assertCreated();
        $row = DB::table('account_exports')->where('user_id', $ann->id)->first();
        // The queue runs at once on the fixture, so the job ran every step.
        $this->assertSame('ready', $row->status);
        $this->assertSame((int) $row->units_total, (int) $row->units_done);
        $this->assertNotNull($row->delete_after);

        $files = $this->archive((string) $row->id);
        foreach (['README.txt', 'profile.json', 'notes/notes.json', 'contacts/contacts.vcf', 'calendar/calendar.ics', 'tasks/tasks.json',
            'messages/conversations.json', 'messages/'.$mine.'.json', 'connections/connections.json', 'files/index.json'] as $name) {
            $this->assertArrayHasKey($name, $files, "The archive holds $name.");
        }
        $this->assertStringContainsString('Ann private note', $files['notes/notes.json']);
        $this->assertStringContainsString('BEGIN:VCARD', $files['contacts/contacts.vcf']);
        $this->assertStringContainsString('Dana Example', $files['contacts/contacts.vcf']);
        $this->assertStringContainsString('BEGIN:VEVENT', $files['calendar/calendar.ics']);
        $this->assertStringContainsString('Dentist', $files['calendar/calendar.ics']);
        $this->assertStringContainsString('Water plants', $files['tasks/tasks.json']);
        $this->assertStringContainsString('Lunch at noon?', $files['messages/'.$mine.'.json']);
        $this->assertStringContainsString('Weather service', $files['connections/connections.json']);
        $attachments = array_values(array_filter(array_keys($files), fn ($n) => str_starts_with($n, 'files/messages/')));
        $this->assertCount(1, $attachments);
        $this->assertSame('attachment-bytes', $files[$attachments[0]]);

        $all = implode("\n", $files);
        // Nothing of another person's private rows.
        $this->assertStringNotContainsString('Cy private note', $all);
        $this->assertStringNotContainsString('Cy Contact', $all);
        $this->assertStringNotContainsString('Not for Ann', $all);
        // No secret, no sealed value, no password hash, not even the last letters of the secret.
        $this->assertStringNotContainsString($plain, $all);
        $this->assertStringNotContainsString($sealed, $all);
        $this->assertStringNotContainsString((string) $ann->password, $all);
        $this->assertStringNotContainsString('z123', $all);
    }

    public function test_the_download_link_is_for_the_person_only_and_ends_by_time(): void
    {
        $ann = $this->user('ann@example.test');
        $bo = $this->user('bo@example.test');
        $this->note($ann, 'Ann private note');
        $this->actingAs($ann)->postJson('/settings/my-data/exports', ['include_media' => false])->assertCreated();
        $id = (string) DB::table('account_exports')->where('user_id', $ann->id)->value('id');

        // The link needs the password again.
        $this->actingAs($ann)->postJson("/settings/my-data/exports/$id/link", ['password' => 'wrong'])->assertStatus(422);
        $url = $this->actingAs($ann)->postJson("/settings/my-data/exports/$id/link", ['password' => 'pw'])->assertOk()->json('url');
        $path = (string) parse_url($url, PHP_URL_PATH).'?'.(string) parse_url($url, PHP_URL_QUERY);

        // Another person gets nothing: not a link, not the file, not even that the export exists.
        $this->actingAs($bo)->postJson("/settings/my-data/exports/$id/link", ['password' => 'pw'])->assertNotFound();
        $this->actingAs($bo)->get($path)->assertNotFound();
        // A wrong key is refused.
        $this->actingAs($ann)->get("/settings/my-data/exports/$id/download?key=".Str::random(48))->assertForbidden();
        $this->actingAs($ann)->get($path)->assertOk();
        $this->assertSame(1, (int) DB::table('account_exports')->where('id', $id)->value('downloads'));

        // After its time the link is refused.
        $this->travel(16)->minutes();
        $this->actingAs($ann)->get($path)->assertForbidden();

        // After the keep days the archive is deleted by the upkeep. The row stays as the record.
        $this->travel(8)->days();
        $this->artisan('account:upkeep', ['--seconds' => 5])->assertSuccessful();
        $row = DB::table('account_exports')->where('id', $id)->first();
        $this->assertSame('removed', $row->status);
        $this->assertFalse(is_dir($this->tmp.'/people/'.$ann->id.'/exports/'.$id));
    }

    public function test_closing_refuses_sign_in_ends_sessions_and_keys_passes_the_household_and_ends_shared_keys(): void
    {
        $ann = $this->user('ann@example.test');
        $bo = $this->user('bo@example.test');
        $hid = app(Households::class)->home($ann->id)->id;
        $this->actingAs($ann)->postJson("/household/$hid/invite", ['email' => $bo->email, 'role' => 'adult'])->assertOk();
        $this->actingAs($bo)->postJson("/household/$hid/respond", ['accept' => true])->assertOk();
        $this->actingAs($ann)->postJson("/household/$hid/successor", ['user_id' => $bo->id])->assertOk();
        $key = ApiKeys::issue($ann->id, 't', ['notes:read'])['key'];
        DB::table('device_pairings')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'name' => 'Kitchen', 'kind' => 'display', 'code_hash' => str_repeat('a', 64),
            'poll_hash' => str_repeat('b', 64), 'status' => 'paired', 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);
        $secret = (string) Str::uuid();
        DB::table('user_secrets')->insert(['id' => $secret, 'user_id' => $ann->id, 'owner_type' => 'user', 'owner_id' => $ann->id, 'name' => 'Shared map key',
            'provider' => 'maps', 'ciphertext' => 'v1.x', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('credential_grants')->insert(['id' => (string) Str::uuid(), 'credential_id' => $secret, 'grantee_type' => 'user', 'grantee_id' => $bo->id,
            'uses' => json_encode(['connect']), 'granted_by' => $ann->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->note($ann, 'Kept for the waiting period');

        // The close needs the email typed out and the password again.
        $this->closeAs($ann, ['confirm' => 'someone@example.test'])->assertStatus(422);
        $this->closeAs($ann, ['password' => 'wrong'])->assertStatus(422);
        $this->assertSame('registered', DB::table('users')->where('id', $ann->id)->value('status'));
        $this->closeAs($ann)->assertOk()->assertJsonPath('closed', true);

        $this->assertSame('closed', DB::table('users')->where('id', $ann->id)->value('status'));
        // Sessions, keys and device pairings end.
        $this->assertSame(0, DB::table('user_sessions')->where('user_id', $ann->id)->whereNull('revoked_at')->count());
        $this->assertSame(0, DB::table('api_keys')->where('user_id', $ann->id)->whereNull('revoked_at')->count());
        $this->assertSame('removed', DB::table('device_pairings')->where('user_id', $ann->id)->value('status'));
        // The household passes to the named successor.
        $this->assertSame('head', app(Households::class)->membership($bo->id, $hid)->role);
        // The shared key ends for Bo, and Bo was named for a notice before it ended.
        $this->assertNotNull(DB::table('credential_grants')->where('credential_id', $secret)->value('revoked_at'));
        $report = json_decode((string) DB::table('account_closures')->where('user_id', $ann->id)->value('report'), true);
        $this->assertSame([['type' => 'user', 'id' => (string) $bo->id]], $report['credentials']['notified']);

        // Sign-in is refused on the password page and with an app key.
        app('auth')->forgetGuards();
        $this->postJson('/login', ['email' => $ann->email, 'password' => 'pw'])->assertStatus(422);
        $this->assertGuest();
        $this->getJson('/api/v1/notes', ['Authorization' => 'Bearer '.$key, 'Accept' => 'application/json'])->assertStatus(401);

        // The private rows stay for the waiting period, then the bounded removal takes them.
        app(AccountPurge::class)->work(5);
        $this->assertSame(1, DB::table('personal_notes')->where('user_id', $ann->id)->count());
        $this->travel(31)->days();
        $done = app(AccountPurge::class)->work(5);
        $this->assertSame(1, $done['finished']);
        $this->assertSame(0, DB::table('personal_notes')->where('user_id', $ann->id)->count());
        $this->assertSame(0, DB::table('user_secrets')->where('owner_id', $ann->id)->count());
        // The account row stays with the name the public record shows.
        $this->assertSame('Ann', DB::table('users')->where('id', $ann->id)->value('name'));
    }

    public function test_the_purge_removes_the_persons_flow_and_first_start_answers_and_keeps_the_box_run(): void
    {
        // Lane GF7: the first start is a guided flow. Its answers are rows of flow_runs, as every flow's.
        Schema::dropIfExists('flow_runs');
        (require base_path('database/migrations/2027_01_13_100000_create_flow_runs_table.php'))->up();
        $first = fn (string $holder, ?string $userId, array $more = []) => DB::table('flow_runs')->insert($more + [
            'id' => (string) Str::uuid(), 'flow_id' => 'first-start', 'holder' => $holder, 'user_id' => $userId, 'variant' => 'person',
            'answers' => json_encode(['look' => ['theme' => 'dark']]), 'created_at' => now(), 'updated_at' => now()]);
        $ann = $this->user('ann@example.test');
        $bo = $this->user('bo@example.test');
        $answers = json_encode(['what' => ['text' => 'Water plants']]);
        foreach ([$ann, $bo] as $u) {
            DB::table('flow_runs')->insert(['id' => (string) Str::uuid(), 'flow_id' => 'add-task', 'holder' => 'person:'.$u->id, 'user_id' => $u->id,
                'answers' => $answers, 'created_at' => now(), 'updated_at' => now()]);
            $first('person:'.$u->id, $u->id);
        }
        // A run the box holds (a restore ended it). It belongs to the box, not to a person.
        $first('box', null, ['variant' => 'box', 'finished_at' => now()]);

        $this->closeAs($ann)->assertOk()->assertJsonPath('closed', true);
        app(AccountPurge::class)->work(5);
        $this->assertSame(2, DB::table('flow_runs')->where('user_id', $ann->id)->count(), 'The answers stay for the waiting period.');
        $this->travel(31)->days();
        $this->assertSame(1, app(AccountPurge::class)->work(5)['finished']);

        $this->assertSame(0, DB::table('flow_runs')->where('holder', 'person:'.$ann->id)->count());
        $this->assertSame(0, DB::table('flow_runs')->where('user_id', $ann->id)->count(), 'the first-start answers go with the others');
        $this->assertSame(1, DB::table('flow_runs')->where('holder', 'box')->count());
        $this->assertSame(2, DB::table('flow_runs')->where('holder', 'person:'.$bo->id)->count());
        $this->assertSame(1, DB::table('flow_runs')->where('holder', 'person:'.$bo->id)->where('flow_id', 'first-start')->count());
    }

    public function test_roles_are_vacated_public_acts_stay_and_a_sole_agent_is_held(): void
    {
        foreach (['organizations', 'boards', 'board_seats', 'org_staff_grants', 'feed_posts', 'terms'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('type')->default('business');
            $t->uuid('agent_user_id')->nullable();
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('boards', function ($t) {
            $t->uuid('id')->primary();
            $t->string('boardable_type');
            $t->uuid('boardable_id');
            $t->uuid('chair_seat_id')->nullable();
            $t->string('status')->default('active');
            $t->unsignedInteger('owner_seats')->default(3);
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('board_seats', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('board_id');
            $t->string('seat_class');
            $t->unsignedInteger('seat_no');
            $t->uuid('holder_user_id')->nullable();
            $t->uuid('appointment_id')->nullable();
            $t->uuid('elected_in_race_id')->nullable();
            $t->uuid('term_id')->nullable();
            $t->date('rest_of_term_ends_on')->nullable();
            $t->boolean('is_chair')->default(false);
            $t->string('status');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('terms', function ($t) {
            $t->uuid('id')->primary();
            $t->date('ends_on');
            $t->string('status');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('org_staff_grants', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('grantee_user_id');
            $t->string('task');
            $t->string('status');
            $t->uuid('granted_by_user_id')->nullable();
            $t->timestampTz('granted_at')->nullable();
            $t->timestampTz('revoked_at')->nullable();
            $t->uuid('revoked_by_user_id')->nullable();
            $t->string('end_reason')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        // A stand-in for a public act of the person: the removal never reads this table.
        Schema::create('feed_posts', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->text('body');
            $t->timestampsTz();
        });
        $ann = $this->user('ann@example.test');
        $dee = $this->user('dee@example.test');
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Corner Shop', 'agent_user_id' => $dee->id, 'created_at' => now(), 'updated_at' => now()]);
        $board = (string) Str::uuid();
        DB::table('boards')->insert(['id' => $board, 'boardable_type' => 'organizations', 'boardable_id' => $org, 'created_at' => now(), 'updated_at' => now()]);
        $seat = (string) Str::uuid();
        // Ann's term has two more years to run.
        $term = (string) Str::uuid();
        $termEnds = now()->addYears(2)->toDateString();
        DB::table('terms')->insert(['id' => $term, 'ends_on' => $termEnds, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('board_seats')->insert(['id' => $seat, 'board_id' => $board, 'seat_class' => 'owner_elected', 'seat_no' => 1, 'holder_user_id' => $ann->id, 'term_id' => $term, 'status' => 'seated', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('org_staff_grants')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'grantee_user_id' => $ann->id, 'task' => 'credentials', 'status' => 'active',
            'granted_by_user_id' => $dee->id, 'granted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('feed_posts')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'body' => 'My public post', 'created_at' => now(), 'updated_at' => now()]);

        // Dee is the only agent of the shop. Her close is held, and nothing changes.
        $held = $this->closeAs($dee)->assertStatus(409)->json('holds');
        $this->assertSame([['id' => $org, 'name' => 'Corner Shop']], $held);
        $this->assertSame('registered', DB::table('users')->where('id', $dee->id)->value('status'));
        $this->assertSame(0, DB::table('account_closures')->where('user_id', $dee->id)->count());

        // Ann's seat opens again and her staff task ends.
        $this->closeAs($ann)->assertOk();
        $this->assertSame('vacant', DB::table('board_seats')->where('id', $seat)->value('status'));
        $this->assertNull(DB::table('board_seats')->where('id', $seat)->value('holder_user_id'));
        // Ruling 2026-12-19 (rubric replacement-term): the seat carries the end of the term that was cut short,
        // and the end date of that term did not move.
        $this->assertSame($termEnds, substr((string) DB::table('board_seats')->where('id', $seat)->value('rest_of_term_ends_on'), 0, 10));
        $this->assertSame('vacated', DB::table('terms')->where('id', $term)->value('status'));
        $this->assertSame($termEnds, substr((string) DB::table('terms')->where('id', $term)->value('ends_on'), 0, 10));
        $this->assertSame('revoked', DB::table('org_staff_grants')->where('grantee_user_id', $ann->id)->value('status'));
        $this->travel(31)->days();
        app(AccountPurge::class)->work(5);
        $this->assertSame('My public post', DB::table('feed_posts')->where('user_id', $ann->id)->value('body'));
    }

    public function test_the_operator_reopens_an_account_inside_the_waiting_period_only(): void
    {
        $op = $this->user('op@example.test', true);
        $ann = $this->user('ann@example.test');
        $bo = $this->user('bo@example.test');
        $this->closeAs($ann)->assertOk();
        app('auth')->forgetGuards();

        // Only the operator reopens, and only with a reason.
        $this->actingAs($bo)->postJson('/settings/my-data/reopen', ['user_id' => $ann->id, 'reason' => 'asked'])->assertForbidden();
        $this->actingAs($op)->postJson('/settings/my-data/reopen', ['user_id' => $ann->id, 'reason' => ''])->assertStatus(422);
        $this->actingAs($op)->getJson('/settings/my-data/data')->assertOk()->assertJsonPath('waiting.0.user_id', (string) $ann->id);
        $this->actingAs($op)->postJson('/settings/my-data/reopen', ['user_id' => $ann->id, 'reason' => 'Asked by phone on the 3rd'])->assertOk();
        $this->assertSame('registered', DB::table('users')->where('id', $ann->id)->value('status'));
        $closure = DB::table('account_closures')->where('user_id', $ann->id)->first();
        $this->assertSame((string) $op->id, (string) $closure->reopened_by);
        $this->assertSame('Asked by phone on the 3rd', $closure->reopen_reason);
        // A reopened account is not removed when the waiting period would have ended.
        $this->note($ann, 'Still here');

        $this->closeAs($bo)->assertOk();
        app('auth')->forgetGuards();
        $this->travel(31)->days();
        $this->actingAs($op)->postJson('/settings/my-data/reopen', ['user_id' => $bo->id, 'reason' => 'Too late'])->assertStatus(422);
        $this->assertSame('closed', DB::table('users')->where('id', $bo->id)->value('status'));
        app(AccountPurge::class)->work(5);
        $this->assertSame(1, DB::table('personal_notes')->where('user_id', $ann->id)->count());
    }
}
