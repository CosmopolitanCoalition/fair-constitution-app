<?php

namespace Tests\Feature;

use App\Http\Controllers\Elections\ElectionController;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\Bill;
use App\Models\CaseParty;
use App\Models\Election;
use App\Models\User;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\AssistantTools;
use App\Services\Assistant\Community\BillStatus;
use App\Services\Assistant\Community\CommunityReadTools;
use App\Services\Assistant\Community\MeetingAgenda;
use App\Services\Assistant\Community\MyBalance;
use App\Services\Assistant\Community\MyCases;
use App\Services\Assistant\Community\MyRepresentatives;
use App\Services\Assistant\Community\OpenElections;
use App\Services\Assistant\Community\PersonPlaces;
use App\Services\Assistant\ToolCatalog;
use App\Services\Economy\AccountService;
use App\Services\Economy\ResidentWalletService;
use App\Services\Node\NodeChoices;
use App\Services\RepresentativesResolver;
use App\Support\TransactionHistory;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Concerns\RepresentationTables;
use Tests\TestCase;

/**
 * W-0599 - the six community read tools of the assistant: open elections, my representatives,
 * bill status, the meeting agenda, my cases and my balance. Each runs through the one
 * permission check, reads as the asking person and gives the address of the page.
 * Runs on the sqlite fixture connection with hand-made tables that hold only the columns read.
 */
class CommunityReadToolsTest extends TestCase
{
    use RepresentationTables;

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
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_13_120000_create_households', '2026_12_16_110000_create_assistant_refusals_table'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        foreach (['jurisdictions', 'residency_confirmations', 'elections', 'legislatures', 'legislature_members', 'bills', 'legislature_sessions', 'committees',
            'committee_meetings', 'cases', 'case_parties', 'currencies', 'economic_accounts', 'economic_account_bindings', 'market_transactions'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('slug')->nullable();
            $t->integer('adm_level')->default(0);
            $t->uuid('parent_id')->nullable();
            $t->softDeletesTz();
        });
        Schema::create('residency_confirmations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id')->index();
            $t->uuid('jurisdiction_id');
            $t->boolean('is_active')->default(true);
            $t->integer('depth')->nullable();
            $t->timestamp('confirmed_at')->nullable();
        });
        Schema::create('elections', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->index();
            $t->string('kind')->default('general');
            $t->string('status')->default('scheduled');
            $t->timestampTz('finalist_cutoff_at')->nullable();
            $t->timestampTz('ranked_opens_at')->nullable();
            $t->timestampTz('ranked_closes_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('legislatures', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->index();
            $t->string('status')->default('active');
            $t->date('next_meeting_due_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('legislature_members', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id')->index();
            $t->uuid('user_id');
            $t->string('seat_type', 1)->default('a');
            $t->integer('seat_no')->nullable();
            $t->string('status')->default('seated');
            $t->boolean('is_speaker')->default(false);
            $t->date('term_ends_on')->nullable();
            $t->uuid('district_id')->nullable();
            $t->uuid('elected_in_race_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $this->makeRepresentationTables();
        Schema::create('bills', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id')->index();
            $t->string('title');
            $t->string('status')->default('introduced');
            $t->timestampTz('introduced_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('legislature_sessions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id')->index();
            $t->integer('session_no')->default(1);
            $t->string('status')->default('scheduled');
            $t->timestampTz('scheduled_for')->nullable();
            $t->text('agenda')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('committees', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id')->index();
            $t->string('name');
            $t->string('status')->default('seated');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('committee_meetings', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('committee_id')->index();
            $t->string('status')->default('scheduled');
            $t->timestampTz('scheduled_for')->nullable();
            $t->text('agenda')->nullable();
            $t->timestamps();
        });
        Schema::create('cases', function ($t) {
            $t->uuid('id')->primary();
            $t->string('docket_no');
            $t->uuid('judiciary_id');
            $t->string('kind')->default('civil');
            $t->string('title');
            $t->string('status')->default('filed');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('case_parties', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('case_id')->index();
            $t->string('party_role');
            $t->uuid('party_user_id')->nullable()->index();
            $t->string('status')->default('active');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('currencies', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('name');
            $t->string('code');
            $t->string('symbol')->nullable();
            $t->integer('precision')->default(2);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('economic_accounts', function ($t) {
            $t->uuid('id')->primary();
            $t->string('kind')->default('user');
            $t->uuid('currency_id');
            $t->decimal('balance', 24, 6)->default(0);
            $t->string('status')->default('open');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('economic_account_bindings', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('account_id');
            $t->string('owner_type');
            $t->uuid('owner_id');
            $t->timestamps();
        });
        Schema::create('market_transactions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('from_account_id')->nullable();
            $t->uuid('to_account_id')->nullable();
            $t->uuid('currency_id');
            $t->decimal('amount', 24, 6);
            $t->string('kind');
            $t->string('memo')->nullable();
            $t->timestampTz('created_at');
        });
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** One place. Returns its id. */
    private function place(string $name, int $level, ?string $parent = null): string
    {
        $id = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $id, 'name' => $name, 'slug' => Str::slug($name), 'adm_level' => $level, 'parent_id' => $parent]);

        return $id;
    }

    /** The person is a confirmed resident of each place. */
    private function lives(User $u, string ...$places): void
    {
        foreach ($places as $place) {
            DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'jurisdiction_id' => $place, 'is_active' => true, 'confirmed_at' => now()]);
        }
    }

    /** One row with an id and both time stamps. Returns the id. */
    private function row(string $table, array $values): string
    {
        $id = (string) Str::uuid();
        DB::table($table)->insert(['id' => $id, 'created_at' => now(), 'updated_at' => now()] + $values);

        return $id;
    }

    /** One tool call through the assistant, as the drawer and the voice loop make it. */
    private function ask(User $u, string $tool, array $args = []): array
    {
        $m = new \ReflectionMethod(AssistantService::class, 'runTool');

        return $m->invoke(app(AssistantService::class), (string) $u->id, $tool, $args, 'router');
    }

    /** What the phrase router does with typed or spoken words when no model is connected. */
    private function say(User $u, string $words): array
    {
        $m = new \ReflectionMethod(AssistantService::class, 'viaRouter');

        return $m->invoke(app(AssistantService::class), (string) $u->id, $words);
    }

    /** A town inside the planet, with Ann as a resident of both. Returns [ann, earth id, town id]. */
    private function annInTown(): array
    {
        $earth = $this->place('Earth', 0);
        $town = $this->place('Rivertown', 3, $earth);
        $ann = $this->person('ann@example.test');
        $this->lives($ann, $earth, $town);

        return [$ann, $earth, $town];
    }

    public function test_the_six_tools_are_built_read_only_and_closed_to_a_guest(): void
    {
        foreach (CommunityReadTools::IDS as $id) {
            $tool = ToolCatalog::find($id);
            $this->assertNotNull($tool, $id);
            $this->assertSame('built', $tool['status'], $id);
            $this->assertSame('R', $tool['class'], $id);
            $this->assertSame('community', $tool['toolkit'], $id);
            $this->assertSame('Nothing.', $tool['writes'], $id);
            $this->assertTrue(AssistantTools::has($id), $id);
            $this->assertNotContains($id, ToolCatalog::GUEST_TOOLS, 'A guest on a shared display never reads a person\'s community state.');
            $this->assertFalse(app(AssistantAccess::class)->decideGuest($id)['allowed'], $id);
        }
        $this->assertCount(6, CommunityReadTools::IDS);
    }

    public function test_open_elections_lists_only_the_open_elections_of_my_places_with_stage_and_time(): void
    {
        [$ann, $earth, $town] = $this->annInTown();
        $elsewhere = $this->place('Hillford', 3, $earth);
        $cutoff = now()->addDays(3)->startOfHour();
        $closes = now()->addDays(9)->startOfHour();
        $townOpen = $this->row('elections', ['jurisdiction_id' => $town, 'kind' => 'general', 'status' => Election::STATUS_APPROVAL_OPEN, 'finalist_cutoff_at' => $cutoff]);
        $earthOpen = $this->row('elections', ['jurisdiction_id' => $earth, 'kind' => 'special', 'status' => Election::STATUS_RANKED_OPEN, 'ranked_closes_at' => $closes]);
        $scheduled = $this->row('elections', ['jurisdiction_id' => $town, 'status' => Election::STATUS_SCHEDULED]);
        $final = $this->row('elections', ['jurisdiction_id' => $town, 'status' => Election::STATUS_FINAL]);
        $board = $this->row('elections', ['jurisdiction_id' => $town, 'kind' => Election::KIND_ORG_BOARD_OWNER, 'status' => Election::STATUS_RANKED_OPEN]);
        $other = $this->row('elections', ['jurisdiction_id' => $elsewhere, 'status' => Election::STATUS_RANKED_OPEN]);

        $reply = $this->ask($ann, CommunityReadTools::ELECTIONS);
        $this->assertNull($reply['denied']);
        $text = $reply['text'];
        $this->assertStringContainsString('Rivertown, general election. Approval voting is open. It closes '.PersonPlaces::when($cutoff, 'UTC').'.', $text);
        $this->assertStringContainsString('Earth, special election. Ranked voting is open. It closes '.PersonPlaces::when($closes, 'UTC').'.', $text);
        $this->assertStringContainsString('Page: /elections/'.$townOpen, $text);
        $this->assertStringContainsString('Page: /elections/'.$earthOpen, $text);
        foreach ([$scheduled, $final, $board, $other] as $hidden) {
            $this->assertStringNotContainsString($hidden, $text);
        }
        // The most local place comes first.
        $this->assertLessThan(strpos($text, $earthOpen), strpos($text, $townOpen));

        // The same elections the home feed lists as open: the voting stages of the person's places.
        $feed = Election::query()->whereIn('jurisdiction_id', [$earth, $town])->whereIn('status', OpenElections::OPEN_STAGES)
            ->whereNotIn('kind', [Election::KIND_ORG_BOARD_OWNER, Election::KIND_ORG_BOARD_WORKER])->pluck('id')->map(fn ($id) => (string) $id)->sort()->values()->all();
        $data = app(OpenElections::class)->answer((string) $ann->id)['data']['elections'];
        $ids = array_column($data, 'id');
        sort($ids);
        $this->assertSame($feed, $ids);
        // The stage is the one the election page derives.
        foreach ($data as $row) {
            $this->assertSame(ElectionController::phase($row['status']), $row['phase']);
        }

        DB::table('elections')->whereIn('id', [$townOpen, $earthOpen])->update(['status' => Election::STATUS_FINAL]);
        $this->assertStringContainsString('No election is open for you now. Page: /elections', $this->ask($ann, CommunityReadTools::ELECTIONS)['text']);
    }

    public function test_my_representatives_names_the_members_the_record_page_lists(): void
    {
        [$ann, $earth, $town] = $this->annInTown();
        $bo = $this->person('bo@example.test');
        $cy = $this->person('cy@example.test');
        $dee = $this->person('dee@example.test');
        $gone = $this->person('gone@example.test');
        $far = $this->person('far@example.test');
        $council = $this->row('legislatures', ['jurisdiction_id' => $town, 'status' => 'active']);
        $this->row('legislature_members', ['legislature_id' => $council, 'user_id' => $bo->id, 'seat_type' => 'a', 'seat_no' => 1, 'status' => 'seated', 'is_speaker' => true]);
        $this->row('legislature_members', ['legislature_id' => $council, 'user_id' => $cy->id, 'seat_type' => 'a', 'seat_no' => 2, 'status' => 'elected']);
        $this->row('legislature_members', ['legislature_id' => $council, 'user_id' => $dee->id, 'seat_type' => 'b', 'seat_no' => 3, 'status' => 'seated']);
        $this->row('legislature_members', ['legislature_id' => $council, 'user_id' => $gone->id, 'seat_type' => 'a', 'seat_no' => 4, 'status' => 'vacated']);
        // A legislature of a place Ann does not live in.
        $elsewhere = $this->row('legislatures', ['jurisdiction_id' => $this->place('Hillford', 3, $earth), 'status' => 'active']);
        $this->row('legislature_members', ['legislature_id' => $elsewhere, 'user_id' => $far->id, 'seat_type' => 'a', 'seat_no' => 1, 'status' => 'seated']);

        $reply = $this->ask($ann, CommunityReadTools::REPRESENTATIVES);
        $this->assertNull($reply['denied']);
        $text = $reply['text'];
        $this->assertStringContainsString('- Rivertown, chamber A: Bo (speaker), Cy.', $text);
        $this->assertStringContainsString('- Rivertown, chamber B: Dee.', $text);
        $this->assertStringContainsString('Page: '.MyRepresentatives::PAGE, $text);
        $this->assertStringNotContainsString('Gone', $text);
        $this->assertStringNotContainsString('Far', $text);

        // The same members the Representatives tab of the record page gets from its service.
        $page = array_column(app(RepresentativesResolver::class)->forUser($ann), 'member_id');
        $told = [];
        foreach (app(MyRepresentatives::class)->answer((string) $ann->id)['data']['chambers'] as $chamber) {
            $told = array_merge($told, array_column($chamber['members'], 'member_id'));
        }
        sort($page);
        sort($told);
        $this->assertCount(3, $page);
        $this->assertSame($page, $told);

        // A resident of a place with no seated member is told so.
        $eve = $this->person('eve@example.test');
        $this->lives($eve, $earth);
        $this->assertStringContainsString('No representative is seated', $this->ask($eve, CommunityReadTools::REPRESENTATIVES)['text']);
    }

    public function test_bill_status_finds_a_named_bill_and_lists_the_bills_of_my_legislatures(): void
    {
        [$ann, $earth, $town] = $this->annInTown();
        $council = $this->row('legislatures', ['jurisdiction_id' => $town, 'status' => 'active']);
        $elsewhere = $this->row('legislatures', ['jurisdiction_id' => $this->place('Hillford', 3, $earth), 'status' => 'active']);
        $water = $this->row('bills', ['legislature_id' => $council, 'title' => 'Clean Water Act', 'status' => Bill::STATUS_ON_FLOOR, 'introduced_at' => now()->subDays(2)]);
        $road = $this->row('bills', ['legislature_id' => $council, 'title' => 'Road Repair Act', 'status' => Bill::STATUS_ENACTED, 'introduced_at' => now()->subDays(9)]);
        $air = $this->row('bills', ['legislature_id' => $elsewhere, 'title' => 'Clean Air Act', 'status' => Bill::STATUS_FAILED, 'introduced_at' => now()->subDay()]);

        $named = $this->ask($ann, CommunityReadTools::BILLS, ['query' => 'the clean water act']);
        $this->assertNull($named['denied']);
        $this->assertStringContainsString('- Clean Water Act (Rivertown): on the floor for a vote. Page: /bills/'.$water, $named['text']);
        $this->assertStringNotContainsString('Road Repair', $named['text']);
        $this->assertStringNotContainsString($air, $named['text']);

        // A word that also matches a bill of another place finds only the bill of my legislature.
        $clean = $this->ask($ann, CommunityReadTools::BILLS, ['query' => 'clean']);
        $this->assertStringContainsString('Clean Water Act', $clean['text']);
        $this->assertStringNotContainsString('Clean Air Act', $clean['text']);

        $all = $this->ask($ann, CommunityReadTools::BILLS);
        $this->assertStringContainsString('Road Repair Act (Rivertown): enacted, it is law now. Page: /bills/'.$road, $all['text']);
        $this->assertStringContainsString('All bills: /legislatures/'.$council.'/bills', $all['text']);
        $this->assertStringNotContainsString('Clean Air Act', $all['text']);

        // The same bills in the same order as the bills page of that legislature, with the status the page shows.
        $page = Bill::query()->where('legislature_id', $council)->orderByDesc('introduced_at')->get(['id', 'status']);
        $told = app(BillStatus::class)->answer((string) $ann->id)['data']['bills'];
        $this->assertSame($page->map(fn (Bill $b) => (string) $b->id)->all(), array_column($told, 'id'));
        $this->assertSame($page->pluck('status')->all(), array_column($told, 'status'));

        $this->assertStringContainsString('I found no bill named "harbour"', $this->ask($ann, CommunityReadTools::BILLS, ['query' => 'harbour'])['text']);
        $this->assertSame('', BillStatus::named('of the bill'));
        $this->assertSame('clean water act', BillStatus::named(' the bill  clean water act '));
    }

    public function test_the_meeting_agenda_is_the_next_meeting_of_my_legislature_or_of_a_body_i_name(): void
    {
        [$ann, $earth, $town] = $this->annInTown();
        $council = $this->row('legislatures', ['jurisdiction_id' => $town, 'status' => 'active']);
        $at = now()->addDays(4)->startOfHour();
        $this->row('legislature_sessions', ['legislature_id' => $council, 'session_no' => 6, 'status' => 'adjourned', 'scheduled_for' => now()->subDays(20),
            'agenda' => json_encode([['kind' => 'general', 'title' => 'Old business', 'locked' => false]])]);
        $agenda = [
            ['kind' => 'bill_floor', 'title' => 'Vote on the Clean Water Act', 'locked' => false, 'status' => 'pending'],
            ['slot' => 1, 'kind' => 'emergency_power', 'title' => 'Emergency powers review: the flood', 'locked' => true, 'status' => 'pending'],
            ['kind' => 'statement', 'title' => 'Statement on the harbour', 'locked' => false, 'status' => 'pending'],
        ];
        $session = $this->row('legislature_sessions', ['legislature_id' => $council, 'session_no' => 7, 'status' => 'scheduled', 'scheduled_for' => $at, 'agenda' => json_encode($agenda)]);
        $this->row('legislature_sessions', ['legislature_id' => $council, 'session_no' => 8, 'status' => 'scheduled', 'scheduled_for' => now()->addDays(30),
            'agenda' => json_encode([['kind' => 'general', 'title' => 'Later business', 'locked' => false]])]);

        $reply = $this->ask($ann, CommunityReadTools::MEETING);
        $this->assertNull($reply['denied']);
        $text = $reply['text'];
        $this->assertStringContainsString('The Rivertown legislature meets next on '.PersonPlaces::when($at, 'UTC').'.', $text);
        $this->assertStringContainsString('Page: /legislatures/'.$council.'/chamber', $text);
        $this->assertStringNotContainsString('Old business', $text);
        $this->assertStringNotContainsString('Later business', $text);
        // The chamber page shows the locked emergency item first, then the open items in their order.
        $expected = ['Emergency powers review: the flood', 'Vote on the Clean Water Act', 'Statement on the harbour'];
        $told = app(MeetingAgenda::class)->answer((string) $ann->id)['data']['meeting'];
        $this->assertSame($session, $told['id']);
        $this->assertSame($expected, $told['agenda']);
        $this->assertSame($expected, MeetingAgenda::sessionItems(DB::table('legislature_sessions')->where('id', $session)->value('agenda')));
        $this->assertLessThan(strpos($text, 'Vote on the Clean Water Act'), strpos($text, 'Emergency powers review'));

        // A session that is open now comes before a scheduled one.
        DB::table('legislature_sessions')->where('legislature_id', $council)->where('session_no', 8)->update(['status' => 'open']);
        $this->assertStringContainsString('The Rivertown legislature is in session now.', $this->ask($ann, CommunityReadTools::MEETING, ['body' => 'my legislature'])['text']);

        // A committee I name. An open hearing has a live room.
        $finance = $this->row('committees', ['legislature_id' => $council, 'name' => 'Finance', 'status' => 'seated']);
        $hearing = $this->row('committee_meetings', ['committee_id' => $finance, 'status' => 'open', 'scheduled_for' => now()->subHour(), 'agenda' => json_encode(['Budget hearing', 'Harbour fees'])]);
        $named = $this->ask($ann, CommunityReadTools::MEETING, ['body' => 'of the finance committee'])['text'];
        $this->assertStringContainsString('Finance is meeting now.', $named);
        $this->assertStringContainsString("- Budget hearing\n- Harbour fees", $named);
        $this->assertStringContainsString('Page: /rooms/committee/'.$hearing, $named);

        // A committee of a legislature that is not mine is not found.
        $elsewhere = $this->row('legislatures', ['jurisdiction_id' => $this->place('Hillford', 3, $earth), 'status' => 'active']);
        $this->row('committees', ['legislature_id' => $elsewhere, 'name' => 'Harbour board', 'status' => 'seated']);
        $this->assertStringContainsString('I found no body named "Harbour board"', $this->ask($ann, CommunityReadTools::MEETING, ['body' => 'Harbour board'])['text']);

        // A place with a legislature and no coming session.
        $eve = $this->person('eve@example.test');
        $this->lives($eve, $earth);
        $world = $this->row('legislatures', ['jurisdiction_id' => $earth, 'status' => 'active']);
        $none = $this->ask($eve, CommunityReadTools::MEETING)['text'];
        $this->assertStringContainsString('No session of the Earth legislature is scheduled.', $none);
        $this->assertStringContainsString('Page: /legislatures/'.$world.'/chamber', $none);
    }

    public function test_my_cases_are_only_the_cases_i_am_a_party_to(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $cy = $this->person('cy@example.test');
        $court = (string) Str::uuid();
        $fence = $this->row('cases', ['docket_no' => 'RT-2026-0001', 'judiciary_id' => $court, 'kind' => 'civil', 'title' => 'Ann against the fence company', 'status' => 'paneled']);
        $noise = $this->row('cases', ['docket_no' => 'RT-2026-0002', 'judiciary_id' => $court, 'kind' => 'civil', 'title' => 'Bo against the night market', 'status' => 'filed']);
        $law = $this->row('cases', ['docket_no' => 'RT-2026-0003', 'judiciary_id' => $court, 'kind' => 'constitutional', 'title' => 'Challenge to the curfew act', 'status' => 'closed']);
        $this->row('case_parties', ['case_id' => $fence, 'party_role' => 'plaintiff', 'party_user_id' => $ann->id, 'status' => 'active']);
        $this->row('case_parties', ['case_id' => $law, 'party_role' => 'intervenor', 'party_user_id' => $ann->id, 'status' => 'active']);
        // Ann left the second case. A withdrawn party is not a party.
        $this->row('case_parties', ['case_id' => $noise, 'party_role' => 'intervenor', 'party_user_id' => $ann->id, 'status' => 'withdrawn']);
        $this->row('case_parties', ['case_id' => $noise, 'party_role' => 'plaintiff', 'party_user_id' => $bo->id, 'status' => 'active']);

        $reply = $this->ask($ann, CommunityReadTools::CASES);
        $this->assertNull($reply['denied']);
        $text = $reply['text'];
        $this->assertStringContainsString('- RT-2026-0001 Ann against the fence company. You are the plaintiff. It is with its judges. Next: '.MyCases::step('paneled')[1].' Page: /cases/'.$fence, $text);
        $this->assertStringContainsString('RT-2026-0003', $text);
        // The place in the case and its state are whole sentences with an English entry each.
        $catalogue = json_decode((string) file_get_contents(base_path('lang/en.json')), true);
        foreach (['STEPS', 'PARTIES'] as $table) {
            foreach (\Illuminate\Support\Arr::flatten((new \ReflectionClassConstant(MyCases::class, $table))->getValue()) as $line) {
                $this->assertArrayHasKey($line, $catalogue);
            }
        }
        $this->assertStringContainsString('Page: /judiciaries/'.$court.'/challenges', $text);
        $this->assertStringContainsString('All your courts: '.MyCases::PAGE, $text);
        // The running case comes before the finished one.
        $this->assertLessThan(strpos($text, 'RT-2026-0003'), strpos($text, 'RT-2026-0001'));
        // Nothing of the case of another person.
        $this->assertStringNotContainsString('RT-2026-0002', $text);
        $this->assertStringNotContainsString('night market', $text);
        $this->assertStringNotContainsString($noise, json_encode(app(MyCases::class)->answer((string) $ann->id)));

        // The same party fact the case page checks.
        $mine = CaseParty::query()->where('party_user_id', $ann->id)->where('status', CaseParty::STATUS_ACTIVE)->pluck('case_id')->map(fn ($id) => (string) $id)->sort()->values()->all();
        $told = array_column(app(MyCases::class)->answer((string) $ann->id)['data']['cases'], 'id');
        sort($told);
        $this->assertSame($mine, $told);

        $other = $this->ask($bo, CommunityReadTools::CASES)['text'];
        $this->assertStringContainsString('RT-2026-0002', $other);
        $this->assertStringNotContainsString('RT-2026-0001', $other);
        $this->assertStringNotContainsString('fence company', $other);

        $this->assertStringContainsString('You are not a party to a case.', $this->ask($cy, CommunityReadTools::CASES)['text']);
        // An argument that names another person changes nothing: the tool reads the asking person only.
        $forced = $this->ask($cy, CommunityReadTools::CASES, ['user_id' => (string) $ann->id, 'party_user_id' => (string) $ann->id])['text'];
        $this->assertStringContainsString('You are not a party to a case.', $forced);
    }

    /** A wallet of one person in the given currency. Returns the account id. */
    private function wallet(User $u, string $currency, string $balance): string
    {
        $account = $this->row('economic_accounts', ['kind' => 'user', 'currency_id' => $currency, 'balance' => $balance, 'status' => 'open']);
        $this->row('economic_account_bindings', ['account_id' => $account, 'owner_type' => 'users', 'owner_id' => $u->id]);

        return $account;
    }

    public function test_my_balance_is_my_own_wallet_and_never_the_wallet_of_another_person(): void
    {
        $earth = $this->place('Earth', 0);
        $currency = $this->row('currencies', ['jurisdiction_id' => $earth, 'name' => 'Credit', 'code' => 'CRD', 'symbol' => 'C', 'precision' => 2]);
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $cy = $this->person('cy@example.test');
        $dee = $this->person('dee@example.test');
        $this->lives($ann, $earth);
        $this->lives($bo, $earth);
        $this->lives($cy, $earth);
        $mine = $this->wallet($ann, $currency, '125.50');
        $theirs = $this->wallet($bo, $currency, '9000.75');
        $move = fn (?string $from, ?string $to, string $amount, string $kind, ?string $memo, int $minutesAgo) => DB::table('market_transactions')->insert([
            'id' => (string) Str::uuid(), 'from_account_id' => $from, 'to_account_id' => $to, 'currency_id' => $currency, 'amount' => $amount, 'kind' => $kind, 'memo' => $memo,
            'created_at' => now()->subMinutes($minutesAgo)->format('Y-m-d H:i:s')]);
        $move($theirs, $mine, '25', 'transfer', 'Lunch', 30);
        $move($mine, $theirs, '10.25', 'transfer', null, 20);
        $move(null, $theirs, '777', 'stipend', 'Monthly', 10);

        $reply = $this->ask($ann, CommunityReadTools::BALANCE);
        $this->assertNull($reply['denied']);
        $text = $reply['text'];
        $this->assertStringContainsString('Your balance is 125.50 CRD.', $text);
        $this->assertStringContainsString('received 25.00 CRD, transfer (Lunch).', $text);
        $this->assertStringContainsString('paid 10.25 CRD, transfer.', $text);
        $this->assertStringContainsString('Page: '.MyBalance::PAGE, $text);
        // The newest entry comes first.
        $this->assertLessThan(strpos($text, 'received 25.00'), strpos($text, 'paid 10.25'));
        // Nothing of the wallet of another person: not the balance, not an entry, not an account id.
        $whole = $text.json_encode(app(MyBalance::class)->answer((string) $ann->id));
        foreach (['9000', '777', 'Monthly', $theirs] as $hidden) {
            $this->assertStringNotContainsString($hidden, $whole);
        }

        // The same numbers the wallet page reads: the balance on the person's own account row and its entries.
        $account = app(AccountService::class)->accountIdFor('users', (string) $ann->id, $currency);
        $this->assertSame($mine, $account);
        $told = app(MyBalance::class)->answer((string) $ann->id)['data'];
        $this->assertSame(app(AccountService::class)->balance($mine), $told['account']['balance']);
        $page = (new TransactionHistory)->page(Request::create('/economy/wallet'), [$mine], '/economy/wallet')['transactions'];
        $this->assertCount(2, $page);
        $this->assertSame(array_column($page, 'amount'), array_column($told['entries'], 'amount'));
        $this->assertSame(array_column($page, 'direction'), array_column($told['entries'], 'direction'));

        $other = $this->ask($bo, CommunityReadTools::BALANCE)['text'];
        $this->assertStringContainsString('Your balance is 9,000.75 CRD.', $other);
        $this->assertStringNotContainsString('125.50', $other);
        // An argument that names another person changes nothing.
        $this->assertStringContainsString('Your balance is 9,000.75 CRD.', $this->ask($bo, CommunityReadTools::BALANCE, ['user_id' => (string) $ann->id, 'account_id' => $mine])['text']);

        // A resident with no wallet is told where to open one. The tool opens nothing.
        $this->assertTrue(app(ResidentWalletService::class)->eligible((string) $cy->id, \App\Models\Economy\Currency::query()->findOrFail($currency)));
        $this->assertStringContainsString('You have no wallet yet. You can open one on the wallet page.', $this->ask($cy, CommunityReadTools::BALANCE)['text']);
        $this->assertSame(2, DB::table('economic_accounts')->count());
        // A person with no residency is told what is missing.
        $none = $this->ask($dee, CommunityReadTools::BALANCE)['text'];
        $this->assertStringContainsString('A wallet needs a confirmed residency, and you have none.', $none);
        $this->assertStringContainsString(PersonPlaces::RESIDENCY_PAGE, $none);

        $this->assertSame('12.34', MyBalance::amount('12.349999', 2));
        $this->assertSame('7', MyBalance::amount('7.9', 0));
        $this->assertSame('5.500', MyBalance::amount('5.5', 3));
    }

    public function test_a_person_with_no_residency_is_told_what_is_missing(): void
    {
        $earth = $this->place('Earth', 0);
        $this->row('legislatures', ['jurisdiction_id' => $earth, 'status' => 'active']);
        $this->row('elections', ['jurisdiction_id' => $earth, 'status' => Election::STATUS_RANKED_OPEN, 'ranked_closes_at' => now()->addDay()]);
        $dee = $this->person('dee@example.test');
        // A residency that has ended counts as none.
        DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $dee->id, 'jurisdiction_id' => $earth, 'is_active' => false, 'confirmed_at' => now()]);

        foreach ([CommunityReadTools::ELECTIONS, CommunityReadTools::REPRESENTATIVES, CommunityReadTools::BILLS, CommunityReadTools::MEETING] as $tool) {
            $reply = $this->ask($dee, $tool);
            $this->assertNull($reply['denied'], $tool);
            $this->assertStringContainsString('You have no confirmed residency yet', $reply['text'], $tool);
            $this->assertStringContainsString('Confirm where you live first. Page: '.PersonPlaces::RESIDENCY_PAGE, $reply['text'], $tool);
            $this->assertStringNotContainsString('Earth', $reply['text'], $tool);
        }
    }

    public function test_a_tool_the_person_switched_off_is_refused_and_the_phrases_reach_the_tools(): void
    {
        [$ann, $earth, $town] = $this->annInTown();
        $council = $this->row('legislatures', ['jurisdiction_id' => $town, 'status' => 'active']);
        $water = $this->row('bills', ['legislature_id' => $council, 'title' => 'Clean Water Act', 'status' => Bill::STATUS_IN_COMMITTEE, 'introduced_at' => now()]);
        $finance = $this->row('committees', ['legislature_id' => $council, 'name' => 'Finance', 'status' => 'seated']);

        // Spoken or typed words, with no model connected.
        foreach ([
            'Which elections are open?' => CommunityReadTools::ELECTIONS,
            'Who represents me' => CommunityReadTools::REPRESENTATIVES,
            'What is the status of the bill clean water' => CommunityReadTools::BILLS,
            'When is the next meeting of the finance committee' => CommunityReadTools::MEETING,
            'Show my cases' => CommunityReadTools::CASES,
            'What is my balance' => CommunityReadTools::BALANCE,
        ] as $words => $tool) {
            $reply = $this->say($ann, $words);
            $this->assertSame($tool, $reply['tool'], $words);
            $this->assertNull($reply['denied'], $words);
        }
        $this->assertStringContainsString('Clean Water Act (Rivertown): in committee. Page: /bills/'.$water, $this->say($ann, 'What is the status of the bill clean water')['text']);
        $this->assertStringContainsString('No meeting of Finance is scheduled. Page: /committees/'.$finance, $this->say($ann, 'When is the next meeting of the finance committee')['text']);

        // Words that begin with the phrase of a tool that saves keep that tool.
        $this->assertSame('tasks', $this->say($ann, 'Remind me of the next meeting')['tool']);

        // The person switches one tool off, then the whole toolkit.
        app(NodeChoices::class)->put((string) $ann->id, 'tools', ['off' => [CommunityReadTools::BALANCE => true]]);
        $this->assertSame('switched-off', $this->ask($ann, CommunityReadTools::BALANCE)['denied']);
        $this->assertNull($this->ask($ann, CommunityReadTools::CASES)['denied']);
        app(NodeChoices::class)->put((string) $ann->id, 'tools', ['toolkits_off' => ['community' => true]]);
        foreach (CommunityReadTools::IDS as $id) {
            $this->assertSame('switched-off', $this->ask($ann, $id)['denied'], $id);
        }
    }

    /**
     * Wave V, W-0599: one resident of a place with data asks the six questions in plain words, with no model.
     * Each answer holds what the page of the same thing reads, and a second resident of the same place
     * never gets the cases or the balance of the first.
     */
    public function test_one_resident_asks_the_six_questions_in_words_and_each_answer_is_what_its_page_reads(): void
    {
        [$ann, $earth, $town] = $this->annInTown();
        $bo = $this->person('bo@example.test');
        $this->lives($bo, $earth, $town);
        $cy = $this->person('cy@example.test');
        // The data of the place.
        $open = $this->row('elections', ['jurisdiction_id' => $town, 'kind' => 'general', 'status' => Election::STATUS_RANKED_OPEN, 'ranked_closes_at' => now()->addDays(5)->startOfHour()]);
        $this->row('elections', ['jurisdiction_id' => $town, 'status' => Election::STATUS_FINAL]);
        $council = $this->row('legislatures', ['jurisdiction_id' => $town, 'status' => 'active']);
        $this->row('legislature_members', ['legislature_id' => $council, 'user_id' => $cy->id, 'seat_type' => 'a', 'seat_no' => 1, 'status' => 'seated']);
        $water = $this->row('bills', ['legislature_id' => $council, 'title' => 'Clean Water Act', 'status' => Bill::STATUS_IN_COMMITTEE, 'introduced_at' => now()->subDay()]);
        $items = [['kind' => 'bill_floor', 'title' => 'Vote on the Clean Water Act', 'locked' => false, 'status' => 'pending'], ['kind' => 'statement', 'title' => 'Statement on the harbour', 'locked' => false, 'status' => 'pending']];
        $session = $this->row('legislature_sessions', ['legislature_id' => $council, 'session_no' => 3, 'status' => 'scheduled', 'scheduled_for' => now()->addDays(2)->startOfHour(), 'agenda' => json_encode($items)]);
        $court = (string) Str::uuid();
        $annCase = $this->row('cases', ['docket_no' => 'RT-2027-0011', 'judiciary_id' => $court, 'title' => 'Ann against the fence company', 'status' => 'accepted']);
        $boCase = $this->row('cases', ['docket_no' => 'RT-2027-0012', 'judiciary_id' => $court, 'title' => 'Bo against the night market', 'status' => 'filed']);
        $this->row('case_parties', ['case_id' => $annCase, 'party_role' => 'plaintiff', 'party_user_id' => $ann->id, 'status' => 'active']);
        $this->row('case_parties', ['case_id' => $boCase, 'party_role' => 'plaintiff', 'party_user_id' => $bo->id, 'status' => 'active']);
        $currency = $this->row('currencies', ['jurisdiction_id' => $earth, 'name' => 'Credit', 'code' => 'CRD', 'symbol' => 'C', 'precision' => 2]);
        $annWallet = $this->wallet($ann, $currency, '125.50');
        $boWallet = $this->wallet($bo, $currency, '9000.75');

        // 1. Open elections: the open elections of her places, as the elections page lists them.
        $said = $this->say($ann, 'Which elections are open?');
        $this->assertSame([CommunityReadTools::ELECTIONS, null], [$said['tool'], $said['denied']]);
        $page = Election::query()->whereIn('jurisdiction_id', [$earth, $town])->whereIn('status', OpenElections::OPEN_STAGES)->pluck('id')->map(fn ($id) => (string) $id)->all();
        $this->assertSame([$open], $page);
        $this->assertSame(1, substr_count($said['text'], 'Page: /elections/'));
        $this->assertStringContainsString('Page: /elections/'.$open, $said['text']);

        // 2. My representatives: the members the record page lists.
        $said = $this->say($ann, 'Who represents me?');
        $this->assertSame([CommunityReadTools::REPRESENTATIVES, null], [$said['tool'], $said['denied']]);
        $page = array_column(app(RepresentativesResolver::class)->forUser($ann), 'name');
        $this->assertSame(['Cy'], $page);
        $this->assertStringContainsString('- Rivertown, chamber A: Cy.', $said['text']);

        // 3. Bill status: the status the bill page shows.
        $said = $this->say($ann, 'What is the status of the bill clean water');
        $this->assertSame([CommunityReadTools::BILLS, null], [$said['tool'], $said['denied']]);
        $this->assertSame(Bill::STATUS_IN_COMMITTEE, Bill::query()->findOrFail($water)->status);
        $this->assertStringContainsString('- Clean Water Act (Rivertown): in committee. Page: /bills/'.$water, $said['text']);

        // 4. The agenda: the items of the next session, in the order of the chamber page.
        $said = $this->say($ann, 'What is on the meeting agenda?');
        $this->assertSame([CommunityReadTools::MEETING, null], [$said['tool'], $said['denied']]);
        $page = MeetingAgenda::sessionItems(DB::table('legislature_sessions')->where('id', $session)->value('agenda'));
        $this->assertSame(['Vote on the Clean Water Act', 'Statement on the harbour'], $page);
        $this->assertStringContainsString("- Vote on the Clean Water Act\n- Statement on the harbour", $said['text']);
        $this->assertStringContainsString('Page: /legislatures/'.$council.'/chamber', $said['text']);

        // 5. My cases: the cases she is a party to, and no case of Bo.
        $said = $this->say($ann, 'Show my cases');
        $this->assertSame([CommunityReadTools::CASES, null], [$said['tool'], $said['denied']]);
        $page = CaseParty::query()->where('party_user_id', $ann->id)->where('status', CaseParty::STATUS_ACTIVE)->pluck('case_id')->map(fn ($id) => (string) $id)->all();
        $this->assertSame([$annCase], $page);
        $this->assertStringContainsString('RT-2027-0011 Ann against the fence company', $said['text']);
        $this->assertStringContainsString('Page: /cases/'.$annCase, $said['text']);
        foreach (['RT-2027-0012', 'night market', $boCase] as $hidden) {
            $this->assertStringNotContainsString($hidden, $said['text']);
        }

        // 6. My balance: the number on her own wallet, and nothing of Bo's wallet.
        $said = $this->say($ann, 'What is my balance?');
        $this->assertSame([CommunityReadTools::BALANCE, null], [$said['tool'], $said['denied']]);
        $this->assertSame($annWallet, app(AccountService::class)->accountIdFor('users', (string) $ann->id, $currency));
        $this->assertStringContainsString('Your balance is '.MyBalance::amount(app(AccountService::class)->balance($annWallet), 2).' CRD.', $said['text']);
        foreach (['9000', $boWallet] as $hidden) {
            $this->assertStringNotContainsString($hidden, $said['text']);
        }

        // Bo asks the same two questions in the same place. He gets his own, and nothing of Ann's.
        $his = $this->say($bo, 'Show my cases')['text'].$this->say($bo, 'What is my balance?')['text'];
        $this->assertStringContainsString('RT-2027-0012 Bo against the night market', $his);
        $this->assertStringContainsString('Your balance is 9,000.75 CRD.', $his);
        foreach (['RT-2027-0011', 'fence company', $annCase, '125.50', $annWallet] as $hidden) {
            $this->assertStringNotContainsString($hidden, $his);
        }
        // Words that name another person do not open that person's cases or balance.
        $named = $this->say($bo, 'Show my cases of Ann')['text'].$this->say($bo, 'What is my balance and the balance of Ann')['text'];
        foreach (['RT-2027-0011', 'fence company', '125.50'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $named);
        }
    }
}
