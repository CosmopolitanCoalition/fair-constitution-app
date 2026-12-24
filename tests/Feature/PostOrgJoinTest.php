<?php

namespace Tests\Feature;

use App\Domain\Organizations\StaffTask;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Credentials\CredentialAccess;
use App\Services\Organizations\OrgAccounts;
use App\Services\Publishing\FakePlatformAdapter;
use App\Services\Publishing\PlatformAdapters;
use App\Services\Publishing\PostCredential;
use App\Services\Publishing\PostDestinations;
use App\Services\Publishing\PostDraft;
use App\Services\Publishing\PostResult;
use App\Services\Publishing\PostSender;
use App\Support\CredentialVault;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane post-org-join (W-0641, W-0642). The outside post queue sends an organization's post through an
 * organization account of OrgAccounts, in the name of the officer who approved it.
 *
 * An organization draft goes out through the account and the account's use log holds the send. A use
 * the organization switched off stops the post at the check, at approval and in the sender. An approver
 * who left the organization makes the send fail, with no retry until someone approves again. A staff
 * member with the publishing task approves, one with another task is refused. A webhook account is added
 * with its key, and the key is never sent back.
 *
 * Runs on the sqlite fixture connection with hand-made users and organization tables. No outside service
 * is called: the send goes to a fake adapter and stray HTTP calls are refused.
 */
class PostOrgJoinTest extends TestCase
{
    /** A test webhook address. It is not a real one. */
    private const HOOK = 'https://discord.com/api/webhooks/123456/hook-secret-for-tests';

    private FakePlatformAdapter $discord;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['outside_platform_rules', 'outside_post_events', 'outside_posts', 'person_change_feed', 'media_jobs', 'media_project_items', 'media_projects',
            'media_worker_switch', 'organization_files', 'organization_media_libraries', 'org_accounts', 'org_staff_grants', 'org_memberships', 'organizations', 'users'] as $table) {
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
            '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor', '2026_12_13_120000_create_households',
            '2026_12_18_100000_create_item_audiences', '2026_12_22_120000_create_person_change_feed', '2026_12_24_100000_organizations_own_assets',
            '2026_12_29_100000_create_media_worker_and_content_projects', '2026_12_29_140000_add_published_at_to_media_projects',
            '2026_12_30_100000_create_org_accounts', '2026_12_30_110000_create_outside_posts'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The organization tables, with only the columns the officer, staff and ownership checks read.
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
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
        // No test reaches a real service.
        Http::preventStrayRequests();
        Http::fake();

        // A fake Discord sender that also keeps the token it reached through the account's key.
        $this->discord = new class('discord') extends FakePlatformAdapter
        {
            /** @var list<?string> */
            public array $tokens = [];

            public function send(PostDraft $draft, PostCredential $credential): PostResult
            {
                $this->tokens[] = $credential->accessToken();

                return parent::send($draft, $credential);
            }
        };
        $this->app->instance(PlatformAdapters::class, (new PlatformAdapters)->with($this->discord));
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────────────

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'),
            'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function organization(User $agent): string
    {
        $id = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $id, 'name' => 'Riverside Choir', 'status' => 'active', 'agent_user_id' => $agent->id, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function join(string $org, User $u): void
    {
        DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'user_id' => $u->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function grantTask(string $org, User $u, string $task): void
    {
        DB::table('org_staff_grants')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'grantee_user_id' => $u->id, 'task' => $task,
            'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** An officer adds the organization's Discord webhook account. Returns the account id. */
    private function addHook(User $officer, string $org): string
    {
        $res = $this->actingAs($officer)->postJson("/organizations/$org/accounts", ['service' => 'discord_hook', 'name' => 'Club hook', 'client_secret' => self::HOOK])
            ->assertCreated();
        $this->assertStringNotContainsString('hook-secret-for-tests', $res->getContent());

        return (string) $res->json('id');
    }

    private function draftFor(User $u, string $org, string $account): string
    {
        return (string) $this->actingAs($u)->postJson('/workspace/posts', [
            'owner' => $org, 'platform' => 'discord', 'account_kind' => 'org_account', 'account_ref' => $account,
            'body' => 'Choir practice moves to Thursday.', 'publish_at' => now()->addHour()->utc()->format('Y-m-d\TH:i:s\Z'),
        ])->assertOk()->json('id');
    }

    private function postRow(string $id): object
    {
        return DB::table('outside_posts')->where('id', $id)->first();
    }

    private function credentialOf(string $account): string
    {
        return (string) DB::table('org_accounts')->where('id', $account)->value('credential_id');
    }

    private function sendDue(): void
    {
        app(PostSender::class)->due();
    }

    // ── Tests ────────────────────────────────────────────────────────────────────────────────

    public function test_an_organization_draft_goes_out_through_an_organization_account_and_the_use_log_holds_it(): void
    {
        $this->travelTo(now()->startOfMinute());
        $agent = $this->person('agent@example.test');
        $pub = $this->person('pub@example.test');
        $org = $this->organization($agent);
        $this->join($org, $pub);
        $this->grantTask($org, $pub, StaffTask::PUBLISHING);
        $account = $this->addHook($agent, $org);

        // The queue of the organization lists the account once, by its own id.
        $accounts = collect($this->actingAs($pub)->getJson('/workspace/posts/data?owner='.$org)->assertOk()->json('queue.accounts'));
        $this->assertTrue($accounts->contains(fn ($a) => $a['kind'] === 'org_account' && $a['ref'] === $account && $a['platform'] === 'discord'));
        $this->assertFalse($accounts->contains(fn ($a) => $a['kind'] === 'credential'), 'the sealed row of the account is not listed a second time');

        $id = $this->draftFor($pub, $org, $account);
        $this->actingAs($pub)->postJson("/workspace/posts/$id/approve")->assertOk();
        $this->travelTo(now()->addHours(2));
        $this->sendDue();

        $this->assertSame('sent', $this->postRow($id)->state);
        $this->assertSame([$account], array_column($this->discord->sent, 'account'));
        // The sender reached the key through the one interface. The credential itself holds no secret.
        $this->assertSame([self::HOOK], $this->discord->tokens);

        // The use log of the organization holds the send, in the name of the officer who approved it.
        $this->assertTrue(DB::table('credential_uses')->where('credential_id', $this->credentialOf($account))
            ->where('actor_id', $pub->id)->where('use', 'post')->where('outcome', 'ok')->exists());
        $log = $this->actingAs($agent)->getJson("/organizations/$org/accounts/$account/log")->assertOk();
        $this->assertTrue(collect($log->json('entries'))->contains(fn ($e) => $e['use'] === 'post' && $e['who'] === 'Pub' && $e['outcome'] === 'ok'));
        $this->assertStringNotContainsString('hook-secret-for-tests', $log->getContent());
    }

    public function test_an_officer_reads_where_a_linkedin_post_goes_and_an_approval_ends_when_the_place_changes(): void
    {
        $this->travelTo(now()->startOfMinute());
        $linkedin = new FakePlatformAdapter('linkedin');
        $this->app->instance(PlatformAdapters::class, (new PlatformAdapters)->with($linkedin));
        $agent = $this->person('agent@example.test');
        $org = $this->organization($agent);
        $account = (string) $this->actingAs($agent)->postJson("/organizations/$org/accounts", ['service' => 'linkedin', 'name' => 'Choir', 'config' => ['client_id' => 'app-1'], 'client_secret' => 'made-up'])->assertCreated()->json('id');
        // The account as a sign-in leaves it. No provider is called.
        DB::table('user_secrets')->where('id', $this->credentialOf($account))->update(CredentialVault::seal('organization', $org, $this->credentialOf($account),
            json_encode(['client_secret' => 'made-up', 'access_token' => 'made-up-token', 'expires_at' => now()->addYear()->timestamp])));
        $set = fn (array $config) => DB::table('org_accounts')->where('id', $account)->update(['connected_at' => now(), 'connected_by' => $agent->id, 'config' => json_encode(['client_id' => 'app-1'] + $config)]);
        $post = fn () => (string) $this->postJson('/workspace/posts', ['owner' => $org, 'platform' => 'linkedin', 'account_kind' => 'org_account', 'account_ref' => $account,
            'body' => 'Choir practice.', 'publish_at' => now()->addHour()->utc()->format('Y-m-d\TH:i:s\Z')])->assertOk()->json('id');
        $shown = fn (string $id) => collect($this->getJson('/workspace/posts/data?owner='.$org)->assertOk()->json('queue.posts'))->firstWhere('id', $id)['goes_to'];

        // The screen says it goes to the profile of the officer, before the approval.
        $set([]);
        $id = $post();
        $profile = 'This goes out on the personal profile of Agent, not on a Page.';
        $this->assertSame($profile, $shown($id));
        $list = $this->getJson('/workspace/posts/data?owner='.$org);
        $this->assertSame($profile, collect($list->json('queue.accounts'))->firstWhere('ref', $account)['goes_to']);
        $this->assertStringNotContainsString('app-1', $list->getContent(), 'the settings stay on the server');

        // Another officer chose a Page after this page was read: the old sentence approves nothing.
        $set(['post_as' => 'page', 'page_id' => '42', '_names' => ['page_id' => 'River Choir']]);
        $this->postJson("/workspace/posts/$id/approve", ['goes_to' => $profile])->assertStatus(422);
        $this->assertNull($this->postRow($id)->approved_by);
        $this->assertSame('This goes out on the LinkedIn Page River Choir.', $shown($id));
        $this->postJson("/workspace/posts/$id/approve", ['goes_to' => $shown($id)])->assertOk();

        // The account goes to another Page before the time: the post does not go.
        $set(['post_as' => 'page', 'page_id' => '43']);
        $this->travelTo(now()->addHours(2));
        $this->sendDue();
        $this->assertSame(0, $linkedin->calls);
        $this->assertNull($this->postRow($id)->approved_by);
        $this->postJson("/workspace/posts/$id/approve")->assertOk();
        $this->sendDue();
        $this->assertSame([1, 'sent'], [$linkedin->calls, $this->postRow($id)->state]);

        // A Page account with no Page cannot be approved.
        $set(['post_as' => 'page']);
        $open = $post();
        $this->assertContains(PostDestinations::NO_LINKEDIN_PAGE, $this->postJson("/workspace/posts/$open/approve")->assertStatus(422)->json('problems'));
    }

    public function test_a_use_the_organization_switched_off_is_refused_before_approval_and_again_in_the_sender(): void
    {
        $this->travelTo(now()->startOfMinute());
        $agent = $this->person('agent@example.test');
        $org = $this->organization($agent);
        $account = $this->addHook($agent, $org);
        $this->actingAs($agent)->patchJson("/organizations/$org/accounts/$account", ['uses' => ['upload']])->assertOk();

        // The check names the switched-off use. Asking and approving are refused with the same sentence.
        $id = $this->draftFor($agent, $org, $account);
        $sentence = 'The organization has switched off "Publish posts" for this account. An officer changes that on the organization page.';
        $this->assertContains($sentence, json_decode((string) $this->postRow($id)->problems, true));
        $this->assertContains($sentence, $this->actingAs($agent)->postJson("/workspace/posts/$id/ask")->assertStatus(422)->json('problems'));
        $this->assertContains($sentence, $this->actingAs($agent)->postJson("/workspace/posts/$id/approve")->assertStatus(422)->json('problems'));
        $this->assertNull($this->postRow($id)->approved_by);

        // Approved while the use was on, then switched off before the time: the sender refuses and sends nothing.
        $this->actingAs($agent)->patchJson("/organizations/$org/accounts/$account", ['uses' => ['post', 'upload']])->assertOk();
        $this->actingAs($agent)->postJson("/workspace/posts/$id/approve")->assertOk();
        $this->actingAs($agent)->patchJson("/organizations/$org/accounts/$account", ['uses' => ['upload']])->assertOk();
        $this->travelTo(now()->addHours(2));
        $this->sendDue();
        $row = $this->postRow($id);
        $this->assertSame('failed', $row->state);
        $this->assertStringContainsString($sentence, (string) $row->failure);
        $this->assertSame(0, $this->discord->calls);
        $this->assertFalse(DB::table('credential_uses')->where('credential_id', $this->credentialOf($account))->where('use', 'post')->where('outcome', 'ok')->exists());

        // The gate of OrgAccounts refuses the same use for a sender that asks directly, and writes the refusal.
        $this->assertNull(app(OrgAccounts::class)->key($account, $agent, ['post'], $no));
        $this->assertSame(403, $no['code']);
        $this->assertTrue(DB::table('credential_uses')->where('credential_id', $this->credentialOf($account))->where('use', 'post')->where('outcome', 'refused')->exists());
    }

    public function test_an_approver_who_left_the_organization_makes_the_send_fail_with_no_retry(): void
    {
        $this->travelTo(now()->startOfMinute());
        $agent = $this->person('agent@example.test');
        $pub = $this->person('pub@example.test');
        $org = $this->organization($agent);
        $this->join($org, $pub);
        $this->grantTask($org, $pub, StaffTask::PUBLISHING);
        $account = $this->addHook($agent, $org);
        $id = $this->draftFor($pub, $org, $account);
        $this->actingAs($pub)->postJson("/workspace/posts/$id/approve")->assertOk();

        // The approver leaves. The task is still on record, but the person is no longer a member.
        DB::table('org_memberships')->where('user_id', $pub->id)->update(['status' => 'ended']);
        $this->travelTo(now()->addHours(2));
        $this->sendDue();
        $row = $this->postRow($id);
        $this->assertSame('failed', $row->state);
        $this->assertNull($row->approved_by);
        $this->assertNull($row->next_attempt_at);
        $this->assertStringContainsString('It needs a new approval.', (string) $row->failure);
        $this->assertSame(0, $this->discord->calls);

        // No retry: later minutes send nothing.
        $this->travelTo(now()->addDay());
        $this->sendDue();
        $this->assertSame(0, $this->discord->calls);
        $this->assertSame('failed', $this->postRow($id)->state);

        // A person who may approve approves again. Then it goes.
        $this->actingAs($agent)->postJson("/workspace/posts/$id/approve")->assertOk();
        $this->sendDue();
        $this->assertSame('sent', $this->postRow($id)->state);
        $this->assertSame(1, $this->discord->calls);
    }

    public function test_a_staff_member_with_the_publishing_task_approves_and_one_without_is_refused(): void
    {
        $this->travelTo(now()->startOfMinute());
        $agent = $this->person('agent@example.test');
        $pub = $this->person('pub@example.test');
        $doc = $this->person('doc@example.test');
        $org = $this->organization($agent);
        $this->join($org, $pub);
        $this->join($org, $doc);
        $this->grantTask($org, $pub, StaffTask::PUBLISHING);
        $this->grantTask($org, $doc, StaffTask::DOCUMENTS);
        $this->assertTrue(StaffTask::isBucket(StaffTask::PUBLISHING));
        $account = $this->addHook($agent, $org);

        $this->assertTrue($this->actingAs($pub)->getJson('/workspace/posts/data?owner='.$org)->assertOk()->json('queue.can_approve'));
        $this->assertFalse($this->actingAs($doc)->getJson('/workspace/posts/data?owner='.$org)->assertOk()->json('queue.can_approve'));

        $id = $this->draftFor($doc, $org, $account);
        $this->actingAs($doc)->postJson("/workspace/posts/$id/approve")->assertForbidden();
        $this->assertNull($this->postRow($id)->approved_by);
        $this->actingAs($pub)->postJson("/workspace/posts/$id/approve")->assertOk();
        $this->assertSame((string) $pub->id, (string) $this->postRow($id)->approved_by);
    }

    public function test_a_webhook_account_is_added_with_its_key_and_the_key_is_never_returned(): void
    {
        $agent = $this->person('agent@example.test');
        $member = $this->person('member@example.test');
        $org = $this->organization($agent);
        $this->join($org, $member);

        // The service list offers the key services beside the sign-in services.
        $services = collect($this->actingAs($agent)->getJson("/organizations/$org/accounts")->assertOk()->json('services'));
        $this->assertSame('key', $services->firstWhere('id', 'discord_hook')['kind']);

        $made = $this->postJson("/organizations/$org/accounts", ['service' => 'discord_hook', 'name' => 'Club hook', 'client_secret' => self::HOOK])->assertCreated();
        $this->assertNull($made->json('start'), 'an account with a key has no sign-in step');
        $this->assertStringNotContainsString('hook-secret-for-tests', $made->getContent());
        $id = (string) $made->json('id');
        $listed = collect($made->json('accounts'))->firstWhere('id', $id);
        $this->assertSame(['key', true, ['post', 'upload']], [$listed['kind'], $listed['connected'], $listed['uses']]);

        // The key is sealed in the organization's credential.
        $cred = DB::table('user_secrets')->find($this->credentialOf($id));
        $this->assertSame([CredentialAccess::ORG_ACCOUNT_KIND, 'organization', $org], [$cred->kind, $cred->owner_type, (string) $cred->owner_id]);
        $this->assertStringNotContainsString('hook-secret-for-tests', (string) $cred->ciphertext);
        $this->assertSame(self::HOOK, json_decode((string) CredentialVault::open($cred), true)['secret']);

        // No answer of the organization page holds it: the list, a member's list, the use log, the check.
        $this->assertStringNotContainsString('hook-secret-for-tests', $this->getJson("/organizations/$org/accounts")->assertOk()->getContent());
        $this->assertStringNotContainsString('hook-secret-for-tests', $this->actingAs($member)->getJson("/organizations/$org/accounts")->assertOk()->getContent());
        $this->assertStringNotContainsString('hook-secret-for-tests', $this->actingAs($agent)->getJson("/organizations/$org/accounts/$id/log")->assertOk()->getContent());
        $this->assertStringNotContainsString('hook-secret-for-tests', $this->postJson("/organizations/$org/accounts/$id/check")->assertOk()->assertJsonPath('ok', true)->getContent()); // lane guide-core: a key account has a test
        $this->assertNull(app(OrgAccounts::class)->client($id, $agent, 'post', $no));
        $this->assertSame(422, $no['code']);

        // A value of the wrong form is refused, and so is a missing key.
        $this->postJson("/organizations/$org/accounts", ['service' => 'discord_hook', 'name' => 'Bad hook', 'client_secret' => 'not a web address'])->assertStatus(422);
        $this->postJson("/organizations/$org/accounts", ['service' => 'telegram', 'name' => 'Bot'])->assertStatus(422);
        // A stream key with its server address is added for streaming.
        $stream = $this->postJson("/organizations/$org/accounts", ['service' => 'rtmp', 'name' => 'Stream place', 'config' => ['server' => 'rtmps://live.example.test/app'],
            'client_secret' => 'stream-key-for-tests'])->assertCreated();
        $this->assertStringNotContainsString('stream-key-for-tests', $stream->getContent());
        $this->assertSame(['stream'], collect($stream->json('accounts'))->firstWhere('id', $stream->json('id'))['uses']);
        // A member with no task cannot add one.
        $this->actingAs($member)->postJson("/organizations/$org/accounts", ['service' => 'telegram', 'name' => 'Mine', 'client_secret' => '123:abc'])->assertForbidden();
    }
}
