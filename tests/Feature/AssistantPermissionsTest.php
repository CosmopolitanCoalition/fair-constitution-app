<?php

namespace Tests\Feature;

use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\AssistantTools;
use App\Services\Assistant\Permit;
use App\Services\Assistant\SpokenTasks;
use App\Services\Assistant\VoiceCommands;
use App\Services\Node\NodeChoices;
use App\Support\NodeCatalog;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * W-0516, W-0522 - every assistant tool call passes one permission check, decided at call time:
 * the person's current roles, the person's switches, and the policy of the store.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class AssistantPermissionsTest extends TestCase
{
    /** The tools that have a handler. A new handler must be added here, and it must pass the check. */
    private const HANDLERS = ['agenda', 'inbox_summary', 'tasks', 'contacts', 'journal', 'server_status', 'briefing', 'schedule', 'my_organizations', 'play', 'pause', 'next', 'volume', 'show_page',
        // Lane role-rail.
        'rrl_my_seats',
        // form-tools lane (W-0596)
        'frm_forms_here', 'frm_file_form',
        // Lane this-context (W-0598).
        'this_item', 'this_keep',
        // community-read lane (W-0599)
        'community_elections', 'community_representatives', 'community_bills', 'community_meeting', 'community_cases', 'community_balance',
        // Work row W-1117.
        'omy_read',
        // Lane personal-acts (W-0600).
        'pac_invite', 'pac_message', 'pac_post', 'pac_setting', 'pac_device',
        // Lane routines-tools (W-0601).
        'rtn_new_laws',
        // Lane ballot-path (W-0602).
        'blt_cast_ballot', 'blt_ballot_approve', 'blt_referendum_vote', 'blt_board_chair_vote',
        // Lane timers (W-0623).
        'tmr_timers',
        // Lane music-library (W-0621).
        'mus_find', 'mus_play', 'mus_control',
        // Lane content-tools (W-0640).
        'ctl_cut', 'ctl_translate', 'ctl_status', 'ctl_prepare',
        // Lane publish-tools (W-0647).
        'ptl_deck', 'ptl_drafts', 'ptl_schedule', 'ptl_queue',
        // Lane watches (W-0737).
        'wch_watches',
        // Lane network-voice (W-0738).
        'nvc_problems', 'nvc_ack', 'nvc_graph', 'nvc_ap',
        // Lane voice-join: screen layouts, tiles, back, undo and the mode.
        'vcj_layout', 'vcj_place', 'vcj_close', 'vcj_back', 'vcj_undo', 'vcj_mode',
        // Lane display (W-0741, W-0730).
        'box_drives', 'box_bluetooth',
        // Lane routine-pack (W-0677).
        'rpk_routines',
        // Work row W-0915: mail, a text and a phone call, each after its approval card.
        'draft_mail', 'texts', 'phone',
        // Work row W-0677: one text on Telegram or WhatsApp, after its approval card.
        'chn_send',
        // Work row W-0867.
        'flw_guide',
        // Work row W-0920.
        'bkp_status',
        // Rows W-0511, W-0513: a backup, its plan and a restore test, after the approval card.
        'bkp_act',
        // Work row W-1116: how the person shows on the map.
        'mpc_read', 'mpc_set', 'mpc_who',
        // Work row W-1111.
        'cdw_change',
        // Work row W-1113.
        'ast_assistants',
        // Rows W-0779, W-0793.
        'mbd_status', 'mbd_get', 'mbd_stop',
        'msh_status', 'msh_check',
        // Rows W-0501, W-0539, W-0673.
        'nbx_status', 'nbx_mail_test', 'nbx_records', 'nbx_names_test', 'nbx_tunnel',
        // Row W-1112.
        'nbx_ports', 'nbx_close', 'nbx_keep', 'nbx_open', 'nbx_port_reach',
        'pvn_state', 'pvn_serve', 'pvn_stop', 'pvn_join', 'pvn_leave', 'pvn_move', 'pvn_itself', 'pvn_enter', 'pvn_enter_stop', 'pvn_carry', 'pvd_list', 'pvd_remove', 'pvd_exit', 'pvd_let',
        // Row W-1115.
        'sgn_status', 'sgn_start', 'sgn_stop', 'sgn_test',
        // W-1118.
        'brg_status', 'brg_start', 'brg_stop', 'brg_accounts', 'brg_unlink', 'brg_call', 'brg_forget',
        // Lane follower-counts.
        'flc_followers',
        // W-1120: the open accounts of an organization.
        'obk_accounts', 'obk_write',
        // W-1120: the sign-up credits at outside services.
        'suc_where', 'suc_set',
        // W-1050: the toolkit requests.
        'tkr_queue', 'tkr_act',
        // W-1114.
        'smm_archive', 'smm_figures', 'smm_ads', 'smm_profile', 'smm_rooms', 'smm_repost', 'smm_ad_start', 'smm_ad_stop',
        // Work row W-1108.
        'cnl_connections',
        // W-1109.
        'tsk_list', 'tsk_change',
        // The phone assistant (W-0622).
        'pha_calls', 'pha_switch',
        // W-1037.
        'sit_status', 'sit_move',
        // W-1115.
        'sgr_list', 'sgr_send', 'sgr_confirm', 'sgr_cancel',
        // Work row W-1119.
        'mtg_state', 'mtg_turn', 'mtg_voice',
    ];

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
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table', '2026_12_09_120000_create_assistant_approvals_table',
            '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_16_110000_create_assistant_refusals_table'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The two organization tables, with only the columns the membership fact reads.
        Schema::dropIfExists('org_memberships');
        Schema::dropIfExists('organizations');
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('status')->default('active');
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
        // Roles are derived from facts on every call, never stored. The real derivation reads many tables
        // this fixture does not have, so this one derives the member role (R-24) the same way, from the membership row.
        $this->app->bind(ResolvesRoles::class, fn () => new class implements ResolvesRoles
        {
            public function rolesFor(?User $user): array
            {
                if ($user === null) {
                    return [];
                }
                $member = DB::table('org_memberships as m')->join('organizations as o', 'o.id', '=', 'm.organization_id')
                    ->where('m.user_id', $user->getKey())->where('m.status', 'active')->whereNull('m.deleted_at')
                    ->where('o.status', '!=', 'dissolved')->whereNull('o.deleted_at')->exists();

                return $member ? ['R-01', 'R-24'] : ['R-01'];
            }
        });
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        // The page renders its full HTML view here. A checkout with no built assets (public/build is not in git) has no Vite manifest.
        $this->withoutVite();
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** One tool call through the assistant, as the drawer and the voice loop make it. */
    private function ask(string $uid, string $tool, array $args = []): array
    {
        $m = new \ReflectionMethod(AssistantService::class, 'runTool');

        return $m->invoke(app(AssistantService::class), $uid, $tool, $args, 'router');
    }

    /** A household of $head with one shared calendar event, one shared task and one shared note. Returns its id. */
    private function household(User $head): string
    {
        $h = (string) Str::uuid();
        $now = now();
        DB::table('households')->insert(['id' => $h, 'name' => 'Home', 'created_by' => $head->id, 'created_at' => $now, 'updated_at' => $now]);
        $this->join($h, $head, 'head');
        $cal = (string) Str::uuid();
        DB::table('personal_calendars')->insert(['id' => $cal, 'user_id' => $head->id, 'name' => 'Family', 'household_id' => $h, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('personal_events')->insert(['id' => (string) Str::uuid(), 'user_id' => $head->id, 'calendar_id' => $cal, 'title' => 'Family dinner',
            'starts_at' => now()->addDay()->format('Y-m-d H:i:s'), 'ends_at' => now()->addDay()->addHour()->format('Y-m-d H:i:s'), 'created_at' => $now, 'updated_at' => $now]);
        $list = (string) Str::uuid();
        DB::table('task_projects')->insert(['id' => $list, 'user_id' => $head->id, 'name' => 'Chores', 'household_id' => $h, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('personal_tasks')->insert(['id' => (string) Str::uuid(), 'user_id' => $head->id, 'project_id' => $list, 'title' => 'Bins', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('personal_tasks')->insert(['id' => (string) Str::uuid(), 'user_id' => $head->id, 'title' => 'Private errand', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('personal_notes')->insert(['id' => (string) Str::uuid(), 'user_id' => $head->id, 'household_id' => $h, 'body' => 'The gate code is on the fridge', 'created_at' => $now, 'updated_at' => $now]);

        return $h;
    }

    private function join(string $household, User $u, string $role): void
    {
        DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $household, 'user_id' => $u->id, 'role' => $role,
            'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_every_handler_is_pinned_and_runs_only_with_a_permit_from_the_check(): void
    {
        $this->assertSame(self::HANDLERS, AssistantTools::handlers(), 'A new handler is added to this list on purpose.');

        // The only public ways into the tools take a Permit. Every handler behind them is private.
        $public = [];
        foreach ((new \ReflectionClass(AssistantTools::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
            $public[] = $m->getName();
        }
        sort($public);
        $this->assertSame(['handlers', 'has', 'missing', 'run', 'shared'], $public);
        foreach (['run', 'shared'] as $door) {
            $first = (new \ReflectionMethod(AssistantTools::class, $door))->getParameters()[0];
            $this->assertSame(Permit::class, (string) $first->getType(), "AssistantTools::{$door} takes a Permit.");
        }

        // Only the permission check makes a Permit.
        $makers = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() === 'php' && str_contains((string) file_get_contents($file->getPathname()), 'new Permit(')) {
                $makers[] = $file->getFilename();
            }
        }
        $this->assertSame(['AssistantAccess.php'], $makers);

        // Every handler is a catalog tool with a toolkit and a store class the check knows.
        $access = app(AssistantAccess::class);
        $catalog = collect(NodeCatalog::assistantTools())->keyBy('id');
        $stores = collect(NodeCatalog::datastores())->keyBy('id');
        foreach (self::HANDLERS as $id) {
            $this->assertTrue($catalog->has($id), "{$id} is in the tool catalog.");
            $this->assertArrayHasKey(AssistantAccess::toolkitOf($catalog[$id]), AssistantAccess::TOOLKIT_ROLES, "{$id} belongs to a toolkit.");
            if (($store = $catalog[$id]['store'] ?? null) !== null) {
                $this->assertContains(AssistantAccess::storeClass($stores[$store]), AssistantAccess::CLASSES, "{$id} uses a store with a policy class.");
            }
            $this->assertNotSame('unknown-tool', $access->decideFrom([], $id)['reason']);
        }
        foreach (AssistantAccess::SHARED_STORES as $id => $store) {
            $this->assertContains($id, self::HANDLERS);
            $this->assertSame('household-shared', AssistantAccess::storeClass($stores[$store]));
        }

        // A class of the assistant that reads a store table also names the permission check.
        $tables = "/DB::table\\('(personal_events|personal_tasks|mail_messages|crm_contacts|personal_calendars|task_projects)'/";
        foreach (array_merge(glob(app_path('Services/Assistant/*.php')), glob(app_path('Services/Routines/*.php'))) as $path) {
            $code = (string) file_get_contents($path);
            if (preg_match($tables, $code)) {
                $this->assertTrue(str_contains($code, 'AssistantAccess') || str_contains($code, 'Permit $permit'), basename($path).' reads a store, so it asks the permission check.');
            }
        }
    }

    public function test_a_role_that_ended_refuses_the_next_call(): void
    {
        $u = $this->person('olga@example.test');
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'River Cooperative', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'user_id' => $u->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $access = app(AssistantAccess::class);

        $first = $this->ask($u->id, 'my_organizations');
        $this->assertNull($first['denied']);
        $this->assertStringContainsString('River Cooperative', $first['text']);
        $this->assertContains('organization', $access->toolkits($u->id));
        $this->assertSame('organization', $access->decide($u->id, 'my_organizations')['toolkit']);

        // The membership ends. Nothing else changes. The same service object answers the next call.
        DB::table('org_memberships')->where('user_id', $u->id)->update(['status' => 'ended']);

        $next = $this->ask($u->id, 'my_organizations');
        $this->assertSame('role-not-held', $next['denied']);
        $this->assertSame('You do not hold the role that this needs right now.', $next['text']);
        $this->assertStringNotContainsString('River Cooperative', $next['text']);
        $this->assertNotContains('organization', $access->toolkits($u->id));
        $this->assertFalse($access->decide($u->id, 'my_organizations')['allowed']);
        $row = DB::table('assistant_refusals')->where('user_id', $u->id)->first();
        $this->assertSame(['my_organizations', 'organization_records', 'role-not-held'], [$row->tool, $row->store, $row->reason]);

        // The personal toolkit needs only an account, so it stays.
        $this->assertNull($this->ask($u->id, 'agenda')['denied']);
        $this->assertContains('personal', $access->toolkits($u->id));
    }

    public function test_each_class_of_store_has_its_own_rule(): void
    {
        $u = $this->person('pat@example.test');
        $access = app(AssistantAccess::class);
        $reason = fn (string $store, string $need) => $access->decideStore($u->id, $store, $need)['reason'];

        // Owner-only: the person's own store. The right the person gave decides.
        $this->assertSame('owner-only', $access->decideStore($u->id, 'calendar')['class']);
        $this->assertSame('ok', $reason('calendar', 'read'));
        $this->assertSame('missing-right-write', $reason('calendar', 'write'));
        app(NodeChoices::class)->put($u->id, 'stores', ['stores' => ['calendar' => ['assistant' => ['read', 'write']]]]);
        $this->assertSame('ok', $reason('calendar', 'write'));
        $this->assertSame('vault-is-never-read', $reason('vault', 'read'));

        // Household-shared: only a member. The membership is read on every call.
        $this->assertSame('household-shared', $access->decideStore($u->id, 'household_calendar')['class']);
        $this->assertSame('not-a-member', $reason('household_calendar', 'read'));
        $head = $this->person('hana@example.test');
        $h = $this->household($head);
        $this->join($h, $u, 'adult');
        $this->assertSame('ok', $reason('household_calendar', 'read'));
        $this->assertSame('ok', $reason('household_calendar', 'write'));
        $this->assertSame([$h], $access->households($u->id, 'household_calendar', true));

        // Organization: a current organization role reads. Writing waits for the officers' policy.
        $this->assertSame('organization', $access->decideStore($u->id, 'organization_records')['class']);
        $this->assertSame('role-not-held', $reason('organization_records', 'read'));
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Co-op', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'user_id' => $u->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame('ok', $reason('organization_records', 'read'));
        $this->assertSame('owner-policy-not-set', $reason('organization_records', 'write'));

        // Public: everyone reads. The assistant never writes the community record.
        $this->assertSame('public', $access->decideStore($u->id, 'community_record')['class']);
        $this->assertSame('ok', $reason('community_record', 'read'));
        $this->assertSame('community-read-only', $reason('community_record', 'write'));

        // Community: a store of a community that is not public. No such store is in the catalog yet, so the rule is checked directly.
        $this->assertSame('community', AssistantAccess::storeClass(['owner' => 'community', 'audience' => 'community']));
        $this->assertNull(AssistantAccess::classRule('community', 'read'));
        $this->assertSame('community-read-only', AssistantAccess::classRule('community', 'write'));
        $this->assertSame('guest-not-shared', AssistantAccess::classRule('community', 'read', ['display_guest' => true]));
        $this->assertSame(['R-03'], AssistantAccess::TOOLKIT_ROLES['community']);
    }

    public function test_shared_household_rows_follow_the_membership_and_the_guest_rule(): void
    {
        $head = $this->person('hana@example.test');
        $b = $this->person('ben@example.test');
        $h = $this->household($head);
        $access = app(AssistantAccess::class);

        // Not a member: only the person's own rows.
        $this->assertStringNotContainsString('Family dinner', $this->ask($b->id, 'agenda', ['days' => 7])['text']);
        $this->assertSame([], $access->decide($b->id, 'agenda')['households']);

        // An adult member reads the shared rows and may change a shared list.
        $this->join($h, $b, 'adult');
        $this->assertStringContainsString('Family dinner', $this->ask($b->id, 'agenda', ['days' => 7])['text']);
        $tasks = $this->ask($b->id, 'tasks', ['action' => 'list'])['text'];
        $this->assertStringContainsString('Bins', $tasks);
        $this->assertStringNotContainsString('Private errand', $tasks, 'A member never reads another member\'s own rows.');
        $this->assertStringContainsString('gate code', $this->ask($b->id, 'journal', ['action' => 'list'])['text']);
        $this->assertSame([$h], $access->decide($b->id, 'tasks')['writable']);

        // A member with the guest role reads. A guest changes nothing that is shared.
        DB::table('household_members')->where('user_id', $b->id)->update(['role' => 'guest']);
        $this->assertStringContainsString('Bins', $this->ask($b->id, 'tasks', ['action' => 'list'])['text']);
        $this->assertSame([], $access->decide($b->id, 'tasks')['writable']);
        $this->assertSame('guest-read-only', $access->decideStore($b->id, 'household_calendar', 'write')['reason']);
        $this->assertSame('I found no open task like bins.', app(SpokenTasks::class)->handle($b->id, 'finish the task bins', 'UTC'));
        $this->assertSame('open', DB::table('personal_tasks')->where('title', 'Bins')->value('status'));

        // The person takes the read right on the shared store away from the assistant. The shared rows are gone on the next call.
        app(NodeChoices::class)->put($b->id, 'stores', ['stores' => ['household_calendar' => ['assistant' => []]]]);
        $this->assertStringNotContainsString('Family dinner', $this->ask($b->id, 'agenda', ['days' => 7])['text']);
        app(NodeChoices::class)->put($b->id, 'stores', ['stores' => []]);
        $this->assertStringContainsString('Family dinner', $this->ask($b->id, 'agenda', ['days' => 7])['text']);

        // The membership ends. The next call reads none of the shared rows.
        DB::table('household_members')->where('user_id', $b->id)->update(['status' => 'left']);
        $this->assertStringNotContainsString('Family dinner', $this->ask($b->id, 'agenda', ['days' => 7])['text']);
        $this->assertStringNotContainsString('Bins', $this->ask($b->id, 'tasks', ['action' => 'list'])['text']);
        $this->assertStringNotContainsString('gate code', $this->ask($b->id, 'journal', ['action' => 'list'])['text']);
        // The policy names the ended relationship as the reason (W-0522). The default rule after leaving is no access.
        $this->assertSame('relationship-ended', $access->decideStore($b->id, 'household_notes')['reason']);
    }

    public function test_a_guest_on_a_shared_display_reads_only_what_the_household_shares(): void
    {
        $head = $this->person('hana@example.test');
        $h = $this->household($head);
        $access = app(AssistantAccess::class);
        $tools = app(AssistantTools::class);

        $read = $access->callAsGuest($h, 'tasks', ['action' => 'list']);
        $this->assertTrue($read['allowed']);
        $this->assertTrue($read['permit']->guest);
        $this->assertNull($read['permit']->userId);
        $this->assertSame([$h], $read['permit']->households);
        $text = $tools->shared($read['permit'])['text'];
        $this->assertStringContainsString('Bins', $text);
        $this->assertStringNotContainsString('Private errand', $text);
        // A guest permit never opens a member's handler.
        $this->assertStringNotContainsString('Private errand', $tools->run($read['permit'], ['action' => 'list'])['text']);

        $this->assertSame('guest-read-only', $access->callAsGuest($h, 'tasks', ['action' => 'add', 'title' => 'x'])['reason']);
        $this->assertSame('guest-read-only', $access->callAsGuest($h, 'journal', [])['reason']);
        $this->assertSame('guest-read-only', $access->callAsGuest($h, 'schedule', [])['reason']);
        $this->assertSame('guest-not-shared', $access->callAsGuest($h, 'inbox_summary')['reason']);
        $this->assertSame('guest-not-shared', $access->callAsGuest($h, 'contacts')['reason']);
        $this->assertSame('guest-not-shared', $access->callAsGuest($h, 'my_organizations')['reason']);

        // The refusals are recorded for the household, with no person and no words.
        $this->assertSame(6, DB::table('assistant_refusals')->whereNull('user_id')->where('household_id', $h)->count());
        $this->assertSame(0, DB::table('assistant_refusals')->whereNotNull('user_id')->count());
    }

    public function test_a_refusal_is_a_plain_sentence_and_is_recorded_and_shown_to_the_person(): void
    {
        $u = $this->person('rae@example.test');
        DB::table('crm_contacts')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'name' => 'Ann', 'phone' => '+15550100', 'created_at' => now(), 'updated_at' => now()]);

        // A tool the person switched off.
        app(NodeChoices::class)->put($u->id, 'tools', ['off' => ['contacts' => true]]);
        $r = $this->ask($u->id, 'contacts', ['query' => 'ann']);
        $this->assertSame('switched-off', $r['denied']);
        $this->assertSame('You switched that tool off.', $r['text']);
        app(NodeChoices::class)->put($u->id, 'tools', ['off' => []]);
        $this->assertStringContainsString('Ann', $this->ask($u->id, 'contacts', ['query' => 'ann'])['text']);

        // A spoken command reads the same store, so it passes the same check.
        $people = new \ReflectionMethod(VoiceCommands::class, 'people');
        $this->assertStringContainsString('5 5 5', (string) $people->invoke(app(VoiceCommands::class), $u->id, 'what is anns number'));
        app(NodeChoices::class)->put($u->id, 'stores', ['stores' => ['contacts' => ['assistant' => []]]]);
        $said = (string) $people->invoke(app(VoiceCommands::class), $u->id, 'what is anns number');
        $this->assertStringNotContainsString('5 5 5', $said);
        $this->assertStringContainsString('You have not given the assistant that right', $said);
        $this->assertSame('missing-right-read', $this->ask($u->id, 'contacts', ['query' => 'ann'])['denied']);

        $this->assertSame(['missing-right-read', 'missing-right-read', 'switched-off'], DB::table('assistant_refusals')->where('user_id', $u->id)->orderBy('reason')->pluck('reason')->all());
        $this->assertSame(1, DB::table('assistant_refusals')->where('surface', 'voice')->where('store', 'contacts')->whereNull('tool')->count());

        // The person sees what the check says now, and what was refused.
        $this->actingAs($u)->get('/node/assistant/tools')->assertRedirect('/settings/tools');
        $this->actingAs($u)->get('/settings/tools')->assertInertia(fn (Assert $p) => $p->component('Personal/AssistantTools')
            ->where('access.contacts.allowed', false)->where('access.contacts.reason', 'missing-right-read')
            ->where('access.agenda.allowed', true)->where('access.my_organizations.reason', 'role-not-held')
            ->where('held_toolkits', ['personal', 'household'])->has('refusals', 3)->has('refusals.0.text'));
    }

    public function test_a_kit_the_node_switched_off_closes_its_tools_and_its_shared_rows(): void
    {
        $head = $this->person('hana@example.test');
        $h = $this->household($head);
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Co-op', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'user_id' => $head->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNull($this->ask($head->id, 'my_organizations')['denied']);
        // The head made the shared event, so it is also the head's own row. A second member reads it only as a shared row.
        $b = $this->person('ben@example.test');
        $this->join($h, $b, 'adult');
        $this->assertStringContainsString('Family dinner', $this->ask($b->id, 'agenda', ['days' => 7])['text']);

        // The node saves a profile with only the Individual kit.
        Schema::dropIfExists('instance_settings');
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->text('hosted_node_types')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'hosted_node_types' => json_encode(['individual']), 'setup_completed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $r = $this->ask($head->id, 'my_organizations');
        $this->assertSame('kit-off', $r['denied']);
        $this->assertSame('That is switched off on this box.', $r['text']);
        $this->assertNotContains('organization', app(AssistantAccess::class)->toolkits($head->id));
        // The person's own calendar still answers. The shared calendar of the household kit is left out.
        $own = $this->ask($b->id, 'agenda', ['days' => 7]);
        $this->assertNull($own['denied']);
        $this->assertStringNotContainsString('Family dinner', $own['text']);
        $this->assertSame('kit-off', app(AssistantAccess::class)->callAsGuest($h, 'tasks', ['action' => 'list'])['reason']);
    }
}
