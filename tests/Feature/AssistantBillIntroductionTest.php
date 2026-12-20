<?php

namespace Tests\Feature;

use App\Models\LegislatureMember;
use App\Services\Assistant\Approvals;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\Forms\FormTools;
use App\Services\Legislature\BillReadings;
use App\Services\RoleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\CivicFlowFixture;
use Tests\TestCase;

/**
 * Work row W-0905: a real bill (F-LEG-003) through the approval card of the assistant. The bill row
 * and its first version are equal to the rows the Bills page writes.
 *
 * Runs on the sqlite fixture connection (Concerns/CivicFlowFixture). What runs for real: the form
 * engine with its role gate, the bill introduction handler, the bill service with the first
 * reading, the permission check of the assistant, the approval card and the page route
 * POST /legislatures/{legislature}/bills.
 */
class AssistantBillIntroductionTest extends TestCase
{
    use CivicFlowFixture;

    private string $place;

    private string $legislature;

    /** @var array<string, LegislatureMember> */
    private array $members = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCivic(['legislature_sessions', 'session_attendance', 'bills', 'bill_versions', 'motions', 'chamber_votes',
            'chamber_vote_tallies', 'vote_casts', 'constitutional_settings']);
        foreach ([BillReadings::TABLE, BillReadings::OBJECTIONS] as $t) {
            Schema::dropIfExists($t);
        }
        (require base_path('database/migrations/2027_01_15_110000_bills_get_readings.php'))->up();
        BillReadings::reset();
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The fixture stands in the permission check of the assistant. This test runs the real one.
        $this->app->forgetInstance(AssistantAccess::class);

        $this->place = (string) Str::uuid();
        $this->legislature = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $this->place, 'name' => 'Riverton', 'slug' => 'riverton-'.Str::random(4)]);
        DB::table('legislatures')->insert(['id' => $this->legislature, 'jurisdiction_id' => $this->place, 'status' => 'active']);
        foreach (['ann', 'bo'] as $i => $name) {
            $user = $this->person(ucfirst($name));
            $id = (string) Str::uuid();
            DB::table('legislature_members')->insert(['id' => $id, 'legislature_id' => $this->legislature, 'user_id' => $user->id,
                'seat_type' => 'a', 'status' => 'seated', 'seat_no' => $i + 1]);
            $this->members[$name] = LegislatureMember::query()->findOrFail($id);
        }
        app(RoleService::class)->flush();
    }

    protected function tearDown(): void
    {
        foreach ([BillReadings::TABLE, BillReadings::OBJECTIONS] as $t) {
            Schema::dropIfExists($t);
        }
        BillReadings::reset();
        $this->dropCivic();
        parent::tearDown();
    }

    /** One tool call of the assistant, through the one permission check. */
    private function tool(string $uid, array $args): array
    {
        $m = new \ReflectionMethod(AssistantService::class, 'runTool');

        return $m->invoke(app(AssistantService::class), $uid, FormTools::FILE_TOOL, $args, 'model');
    }

    /** The bill of one sponsor with its first version, without the columns that differ by person and by time. */
    private function billOf(string $member): ?array
    {
        $bill = DB::table('bills')->where('sponsor_member_id', $member)->first();
        if ($bill === null) {
            return null;
        }
        $version = (array) DB::table('bill_versions')->where('bill_id', $bill->id)->first();
        $bill = (array) $bill;
        $reading = DB::table(BillReadings::TABLE)->where('bill_id', $bill['id'])->count();
        foreach (['id', 'sponsor_member_id', 'introduced_at', 'created_at', 'updated_at'] as $k) {
            unset($bill[$k]);
        }
        $bill['scale'] = json_decode((string) $bill['scale'], true);

        return ['bill' => $bill, 'version' => ['version_no' => $version['version_no'] ?? null, 'law_text' => $version['law_text'] ?? null,
            'change_kind' => $version['change_kind'] ?? null], 'readings' => $reading];
    }

    public function test_a_bill_through_the_approval_card_is_equal_to_the_bill_of_the_page(): void
    {
        $ann = $this->members['ann'];
        $bo = $this->members['bo'];
        $text = "Section 1. The park stays open every day.\nSection 2. The town pays for its lights.";
        $values = ['legislature_id' => $this->legislature, 'act_type' => 'ordinary', 'title' => 'Park Act', 'law_text' => $text];

        // The card shows the whole text. Nothing is introduced before the yes.
        $asked = $this->tool((string) $ann->user_id, ['form_id' => 'F-LEG-003', 'values' => $values]);
        $this->assertSame('approval-pending', $asked['denied'], (string) $asked['text']);
        $this->assertStringContainsString('Form: Bill Introduction (F-LEG-003)', (string) $asked['approval']['detail']);
        $this->assertStringContainsString($text, (string) $asked['approval']['detail']);
        $this->assertSame(0, DB::table('bills')->count());

        $id = (string) DB::table('assistant_approvals')->where('user_id', $ann->user_id)->where('status', 'pending')->value('id');
        $this->assertTrue(app(Approvals::class)->decide((string) $ann->user_id, $id, true, 'screen'));
        $ran = (string) app(AssistantService::class)->runApproved((string) $ann->user_id, $id);
        $this->assertStringContainsString('Filed: Bill Introduction', $ran, $this->told(['said' => $ran]));
        $this->assertNull(app(AssistantService::class)->runApproved((string) $ann->user_id, $id), 'An approved card files once.');

        // The page: the values the Bills page posts for the same bill (Bills.vue, the introduction form).
        $this->actingAs(\App\Models\User::query()->findOrFail($bo->user_id))->post('/legislatures/'.$this->legislature.'/bills', [
            'title' => 'Park Act', 'law_text' => $text, 'act_type' => 'ordinary', 'scale' => [$this->place],
            'scope_judiciary_id' => '', 'targets_setting_key' => '', 'proposed_value' => '', 'targets_challenge_id' => '',
        ])->assertRedirect();

        $byAssistant = $this->billOf((string) $ann->id);
        $byPage = $this->billOf((string) $bo->id);
        $this->assertNotNull($byAssistant, $this->told([]));
        $this->assertNotNull($byPage, $this->told([]));
        $this->assertEquals($byPage, $byAssistant, 'The bill of the assistant is equal to the bill of the page.');
        $this->assertSame(['Park Act', 'ordinary', 'introduced', [$this->place]], [$byAssistant['bill']['title'], $byAssistant['bill']['act_type'], $byAssistant['bill']['status'], $byAssistant['bill']['scale']]);
        $this->assertSame([1, $text, 'introduction'], [(int) $byAssistant['version']['version_no'], $byAssistant['version']['law_text'], $byAssistant['version']['change_kind']]);
        $this->assertSame(1, $byAssistant['readings'], 'The first reading is at introduction, as on the page.');
        $this->assertSame(2, DB::table('bills')->count());
    }

    public function test_a_person_with_no_seat_introduces_nothing(): void
    {
        $zed = $this->person('Zed');
        $this->tool($zed->id, ['form_id' => 'F-LEG-003', 'values' => ['legislature_id' => $this->legislature, 'act_type' => 'ordinary', 'title' => 'Park Act', 'law_text' => 'The park stays open.']]);
        $id = (string) DB::table('assistant_approvals')->where('user_id', $zed->id)->where('status', 'pending')->value('id');
        $this->assertTrue(app(Approvals::class)->decide($zed->id, $id, true, 'screen'));
        $ran = (string) app(AssistantService::class)->runApproved($zed->id, $id);
        $this->assertStringContainsString('Bill Introduction was refused.', $ran, $this->told(['said' => $ran]));
        $this->assertSame(0, DB::table('bills')->count());
    }
}
