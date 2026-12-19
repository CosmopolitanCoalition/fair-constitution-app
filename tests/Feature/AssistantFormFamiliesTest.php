<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Domain\Engine\EngineResult;
use App\Domain\Forms\FormRegistry;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\Assistant\Approvals;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\FormCoverage;
use App\Services\Assistant\Forms\FormFields;
use App\Services\Assistant\Forms\FormTools;
use App\Services\AuditService;
use App\Services\ConstitutionalValidator;
use App\Services\Education\TrainingGateService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Lane N1 (rulings of 2026-12-19: the assistant acts for its person in any act the person may do,
 * once the person confirms). Every family of forms goes through the general form tool: the field
 * list of a form is derived from its handler (FormFields, derived_fields.php), the assistant asks
 * for one missing value at a time, shows every value on the approval card, and files through
 * ConstitutionalEngine::file as the person, after the person said yes.
 *
 * The engine is a double here. It keeps each call (the form, the filer and the payload), so a test
 * shows exactly what reaches the engine. The gates of the engine and of the handlers are tested
 * with the real engine in AssistantFormToolsTest and in the test of each form. The same sqlite
 * fixture tables as AssistantFormToolsTest.
 */
class AssistantFormFamiliesTest extends TestCase
{
    /** @var list<array{form: string, actor: ?string, payload: array<string, mixed>}> every call of the engine double */
    public array $filed = [];

    /** The families of the lane, by the letters of the form id. */
    private const FAMILIES = [
        'legislator' => ['LEG'],
        'speaker and chair' => ['SPK', 'CHR'],
        'executive and governors' => ['EXE', 'BOG', 'TRE'],
        'judge and court' => ['JDG'],
        'advocate and juror' => ['ADV'],
        'election board' => ['ELB'],
        'organization and board' => ['ORG'],
        'resident, social and education' => ['IND', 'CAN', 'SOC', 'EDU'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['cga.demo_session_capture' => false]);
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
        Schema::dropIfExists('instance_settings');
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->string('map_mode')->nullable();
            $t->string('time_mode')->nullable();
            $t->integer('setup_step_completed')->default(0);
            $t->string('instance_class')->default('production');
            $t->uuid('mirror_of_server_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);

        $audit = $this->createMock(AuditService::class);
        $audit->method('append')->willReturnCallback(fn () => (new AuditEntry)->forceFill(['seq' => 1]));
        $this->app->instance(AuditService::class, $audit);
        $roles = new class implements ResolvesRoles
        {
            public function rolesFor(?User $user): array
            {
                return $user === null ? [] : ['R-01'];
            }
        };
        $this->app->instance(ResolvesRoles::class, $roles);
        $test = $this;
        $this->app->instance(ConstitutionalEngine::class, new class($audit, new ConstitutionalValidator, $roles, new TrainingGateService, $test) extends ConstitutionalEngine
        {
            public function __construct($audit, $validator, $roles, $training, private readonly AssistantFormFamiliesTest $test)
            {
                parent::__construct($audit, $validator, $roles, $training);
            }

            public function file(string $formId, ?User $actor, array $payload): EngineResult
            {
                $this->test->filed[] = ['form' => $formId, 'actor' => $actor?->getKey(), 'payload' => $payload];

                return new EngineResult($formId, (new AuditEntry)->forceFill(['seq' => count($this->test->filed)]), $payload);
            }
        });
    }

    private function person(): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'Ann', 'email' => 'ann@example.test', 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** One tool call of the assistant, through the one permission check. */
    private function tool(string $uid, array $args): array
    {
        $m = new \ReflectionMethod(AssistantService::class, 'runTool');

        return $m->invoke(app(AssistantService::class), $uid, FormTools::FILE_TOOL, $args, 'model');
    }

    /** The person says yes on the screen to the one waiting card. Returns what the tool answered. */
    private function approve(string $uid): string
    {
        $id = (string) DB::table('assistant_approvals')->where('user_id', $uid)->where('status', 'pending')->value('id');
        $this->assertTrue(app(Approvals::class)->decide($uid, $id, true, 'screen'));

        return (string) app(AssistantService::class)->runApproved($uid, $id);
    }

    /** @return array<string, array{0: list<string>}> */
    public static function families(): array
    {
        return array_map(fn ($letters) => [$letters], self::FAMILIES);
    }

    /** Each form of a family has a field list for the general tool, a tool of its own, or a written reason. */
    #[DataProvider('families')]
    public function test_every_form_of_the_family_has_a_tool_or_a_written_reason(array $letters): void
    {
        $seen = 0;
        foreach (FormRegistry::ids() as $id) {
            if (! in_array(substr($id, 2, 3), $letters, true)) {
                continue;
            }
            $seen++;
            $refusal = FormFields::refusal($id);
            $entry = FormFields::for($id);
            if (isset(FormCoverage::OWN[$id])) {
                $this->assertNotNull($refusal, "$id has a tool of its own. The general tool refuses it.");

                continue;
            }
            $this->assertTrue($refusal !== null || $entry !== null, "$id has no field list and no written reason.");
            if ($refusal !== null) {
                $this->assertGreaterThan(30, mb_strlen($refusal), "$id needs its reason in plain words.");
                $this->assertStringContainsString('I cannot file', (string) app(FormTools::class)->missing(['form_id' => $id, 'values' => []]), $id);

                continue;
            }
            $this->assertNotSame([], $entry['fields'], $id);
            foreach ($entry['fields'] as $f) {
                $this->assertFalse(FormFields::secret($f['name']), "$id {$f['name']} is a secret name.");
                $this->assertNotSame('', trim((string) $f['label']), "$id {$f['name']}");
            }
        }
        $this->assertGreaterThan(0, $seen);
    }

    /**
     * One form of each family, from typed words to the engine.
     *
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: string, 3: string}> form, values, the field left out first, the words that ask for it
     */
    public static function filings(): array
    {
        $a = '11111111-1111-4111-8111-111111111111';
        $b = '22222222-2222-4222-8222-222222222222';

        return [
            'legislator: a floor vote' => ['F-LEG-004', ['vote_id' => $a, 'value' => 'yes', 'explanation' => 'The road is needed.'], 'value', '- Your vote. Choose one: yes, no, abstain.'],
            'legislator: a bill' => ['F-LEG-003', ['legislature_id' => $a, 'scope_judiciary_id' => $b, 'title' => 'Park Act', 'law_text' => 'The park stays open.', 'act_type' => 'ordinary'], 'title', '- Title.'],
            'speaker: open a session' => ['F-SPK-003', ['session_id' => $a], 'session_id', '- Session.'],
            'chair: send a bill to the floor' => ['F-CHR-003', ['bill_id' => $a], 'bill_id', '- Bill.'],
            'executive: a policy proposal' => ['F-EXE-002', ['department_id' => $a, 'title' => 'Water plan', 'text' => 'Test the wells each month.'], 'text', '- Text.'],
            'governors: a department report' => ['F-BOG-002', ['department_id' => $a, 'kind' => 'quarterly', 'body' => 'All wells were tested.'], 'department_id', '- Department.'],
            'judge: the vote on the judgment' => ['F-JDG-015', ['case_id' => $a, 'outcome' => 'upheld', 'reason' => 'The record supports it.'], 'outcome', '- Outcome you vote for.'],
            'judge: a testimony record' => ['F-JDG-017', ['case_id' => $a, 'witness_name' => 'Omar Diaz', 'body' => 'I saw the notice on the door.'], 'body', '- What the witness said.'],
            'judge: a ruling on a motion' => ['F-JDG-014', ['case_id' => $a, 'filing_kind' => 'motion', 'ruling' => 'granted', 'ruling_reason' => 'The motion is in time.'], 'ruling', '- Your ruling. Choose one: granted, denied, admitted, excluded.'],
            'advocate: a brief' => ['F-ADV-002', ['case_id' => $a, 'title' => 'Brief for the tenant', 'body' => 'The notice was late.'], 'case_id', '- Case.'],
            'election board: a candidate check' => ['F-ELB-002', ['candidacy_id' => $a, 'decision' => 'validate'], 'decision', '- Decision. Choose one: validate, reject.'],
            'organization: a board motion' => ['F-ORG-012', ['action' => 'propose', 'body_type' => 'board', 'body_id' => $b, 'text' => 'Buy the van.'], 'text', '- Text of the motion.'],
            'resident: the profile' => ['F-IND-002', ['display_name' => 'Ann L.'], '', ''],
            'social: a removal under a carve-out' => ['F-SOC-003', ['target_post_id' => $a, 'carve_out' => 'threat', 'reference' => 'Rule 2'], 'reference', '- Reference.'],
            'education: a lesson' => ['F-EDU-002', ['track_key' => 'voter', 'module_key' => 'ballot', 'title' => 'How a ballot is counted', 'action' => 'publish', 'status' => 'draft'], 'title', '- Title.'],
        ];
    }

    #[DataProvider('filings')]
    public function test_a_form_is_asked_for_one_value_at_a_time_shown_on_the_card_and_filed_as_the_person(string $form, array $values, string $leftOut, string $asks): void
    {
        $u = $this->person();
        $entry = FormFields::for($form);
        $this->assertNotNull($entry, $form);
        $this->assertNull(FormFields::refusal($form), $form);

        if ($leftOut !== '') {
            // Without one needed value the assistant asks for it by its plain label, makes no card and files nothing.
            $said = $this->tool($u->id, ['form_id' => $form, 'values' => array_diff_key($values, [$leftOut => true])]);
            $this->assertNull($said['denied'], $form);
            $this->assertStringContainsString('To file '.$entry['name'].' I still need:', $said['text']);
            $this->assertStringContainsString($asks, $said['text']);
            $this->assertSame(1, substr_count($said['text'], "\n- "), 'One value is asked for in one answer.');
            $this->assertSame(0, DB::table('assistant_approvals')->count());
        }

        // With every value: a card that says what will be filed, in plain words. Nothing is filed yet.
        $asked = $this->tool($u->id, ['form_id' => $form, 'values' => $values]);
        $this->assertSame('approval-pending', $asked['denied'], $form.': '.$asked['text']);
        $this->assertSame('high', $asked['approval']['risk']);
        $detail = (string) $asked['approval']['detail'];
        $this->assertStringContainsString('Form: '.$entry['name'].' ('.$form.')', $detail);
        $this->assertStringContainsString('Filed by: you, in your own name.', $detail);
        foreach ($values as $name => $value) {
            $label = (string) collect($entry['fields'])->firstWhere('name', $name)['label'];
            $this->assertStringContainsString($label.': '.$value, $detail, "$form $name");
        }
        $this->assertSame([], $this->filed, 'Nothing reaches the engine before the yes.');

        // The yes: one call of the engine, as the person, with the values of the card and nothing else.
        $ran = $this->approve($u->id);
        $this->assertStringContainsString('Filed: '.$entry['name'], $ran);
        $this->assertCount(1, $this->filed);
        $this->assertSame([$form, $u->id], [$this->filed[0]['form'], $this->filed[0]['actor']]);
        $this->assertEquals($values, array_intersect_key($this->filed[0]['payload'], $values));
        $this->assertSame([], array_diff_key($this->filed[0]['payload'], $values, ['_confirmed_by' => true]), 'No value the person did not see is filed.');
    }

    public function test_a_field_of_another_action_is_not_asked_for_and_not_filed(): void
    {
        $u = $this->person();
        $motion = '33333333-3333-4333-8333-333333333333';

        // A vote on a motion needs the motion and the vote. The text of a new motion belongs to "propose".
        $said = $this->tool($u->id, ['form_id' => 'F-ORG-012', 'values' => ['action' => 'vote']]);
        $this->assertStringContainsString('- Motion.', $said['text']);
        $this->assertStringNotContainsString('Text of the motion', $said['text']);
        // The action is asked for first.
        $said = $this->tool($u->id, ['form_id' => 'F-ORG-012', 'values' => []]);
        $this->assertStringContainsString('- What you do', $said['text']);

        $asked = $this->tool($u->id, ['form_id' => 'F-ORG-012', 'values' => ['action' => 'vote', 'motion_id' => $motion, 'value' => 'yes', 'text' => 'Not a part of a vote.']]);
        $this->assertSame('approval-pending', $asked['denied']);
        $this->assertStringNotContainsString('Not a part of a vote.', (string) $asked['approval']['detail']);
        $this->approve($u->id);
        $this->assertSame(['action' => 'vote', 'motion_id' => $motion, 'value' => 'yes'], array_diff_key($this->filed[0]['payload'], ['_confirmed_by' => true]));
    }

    public function test_a_derived_field_can_be_left_out_by_the_person_and_a_ranking_or_a_key_never_passes(): void
    {
        $u = $this->person();
        $case = '44444444-4444-4444-8444-444444444444';

        // The code read says the dismissal needs a reason. The person may leave it out; the engine then decides.
        $said = $this->tool($u->id, ['form_id' => 'F-JDG-013', 'values' => ['case_id' => $case]]);
        $this->assertStringContainsString('- Reason, named in the public record.', $said['text']);
        $this->assertStringContainsString('Say "leave it out"', $said['text']);
        $asked = $this->tool($u->id, ['form_id' => 'F-JDG-013', 'values' => ['case_id' => $case], 'leave_out' => ['reason']]);
        $this->assertSame('approval-pending', $asked['denied']);
        // A field of a list written by hand is not left out this way.
        $said = $this->tool($u->id, ['form_id' => 'F-IND-027', 'values' => ['case_id' => $case], 'leave_out' => ['grounds']]);
        $this->assertStringContainsString('- Grounds', $said['text']);

        // A floor vote by yes or no goes through the tool. A ranking never does, for any form.
        $this->assertNotContains('rankings', array_column(FormFields::for('F-LEG-004')['fields'], 'name'));
        $said = $this->tool($u->id, ['form_id' => 'F-LEG-004', 'values' => ['vote_id' => $case, 'rankings' => ['a', 'b']]]);
        $this->assertStringContainsString('I never take a secret value', $said['text']);
        // A form whose handler needs a ranking is refused with its reason.
        $this->assertStringContainsString('ranking', (string) FormFields::refusal('F-LEG-010'));
        // A structured value is refused when a secret name is inside it.
        $said = $this->tool($u->id, ['form_id' => 'F-SPK-002', 'values' => ['session_id' => $case, 'items' => [['title' => 'Budget', 'api_key' => 'x']]]]);
        $this->assertStringContainsString('I did not understand these values', $said['text']);
        $asked = $this->tool($u->id, ['form_id' => 'F-SPK-002', 'values' => ['session_id' => $case, 'items' => [['title' => 'Budget']]]]);
        $this->assertSame('approval-pending', $asked['denied']);
        $this->assertStringContainsString('Items: [{"title":"Budget"}]', (string) $asked['approval']['detail']);
        // The name of a public item that ends in "key" is not a secret. Every other such name is.
        $this->assertFalse(FormFields::secret('setting_key'));
        $this->assertTrue(FormFields::secret('signing_key'));
        $this->assertSame([], $this->filed, 'No filing was made in this test.');
    }

    public function test_the_two_pinned_lists_agree_with_the_list_of_forms(): void
    {
        $pin = FormCoverage::pinned();
        $this->assertIsArray($pin);
        $ids = array_column($pin['forms'], 'id');
        $this->assertSame(array_keys(FormRegistry::FORMS), $ids);
        // With the general form tool: the forms of the list that have no tool.
        $this->assertSame(array_values(array_column(array_filter($pin['forms'], fn ($r) => $r['tool'] === null), 'id')), $pin['with_no_tool']['with_general_form_tool']);
        // Without it: every form but the ones with a tool of their own. No form is left out of this list.
        $this->assertSame(array_values(array_diff($ids, array_keys(FormCoverage::OWN))), $pin['with_no_tool']['without_general_form_tool']);
        // Each form with no tool has its written reason.
        foreach ($pin['with_no_tool']['with_general_form_tool'] as $id) {
            $this->assertNotNull(FormFields::refusal($id), "$id has no tool and no written reason.");
            $this->assertSame($pin['reasons'][$id] ?? null, FormFields::refusal($id), "$id: the reason in the pin is the reason of the code.");
        }
        $this->assertSame(array_values($pin['with_no_tool']['with_general_form_tool']), array_keys($pin['reasons']));
    }
}
