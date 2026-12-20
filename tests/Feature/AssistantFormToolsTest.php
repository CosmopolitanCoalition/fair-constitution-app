<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Engine\TrainingRequired;
use App\Domain\Forms\FormRegistry;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\Assistant\Approvals;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\Forms\FormFields;
use App\Services\Assistant\Forms\FormTools;
use App\Services\AuditService;
use App\Services\ConstitutionalValidator;
use App\Services\Education\TrainingGateService;
use App\Services\Flows\Offers\LessonPractice;
use App\Services\RoleService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0595, W-0596 - the form field list and the two general form tools of the assistant, against
 * the real form engine, the real handlers, the real validator and the real training gate, on the
 * sqlite fixture connection.
 *
 * Two parts are doubles, for the same reasons as in HouseholdRealRegistryTest:
 *   The audit log. Its insert is PostgreSQL SQL. The double keeps each entry.
 *   The role lookup. The real lookup reads about thirty tables. The double reads the one fact
 *   these forms need (a confirmed residency) and passes it to the real rule, RoleService::derive.
 */
class AssistantFormToolsTest extends TestCase
{
    private string $town;

    /** @var list<array{event: string, ref: ?string, actor: ?string, rejected: bool}> every audit entry, in order */
    private array $entries = [];

    /** The payload of the newest audit entry of each form, by form id. */
    private array $payloads = [];

    /** The audit double of setUp, for a test that builds the engine again with other roles. */
    private AuditService $audit;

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
        Schema::dropIfExists('residency_confirmations');
        Schema::create('residency_confirmations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('jurisdiction_id');
            $t->boolean('is_active')->default(true);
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table', '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->town = (string) Str::uuid();

        $audit = $this->createMock(AuditService::class);
        $audit->method('append')->willReturnCallback(function (...$args) {
            $this->entries[] = ['event' => (string) $args[1], 'ref' => $args[3] ?? null, 'actor' => $args[4] ?? null, 'rejected' => (bool) ($args[6] ?? false)];
            $this->payloads[(string) ($args[3] ?? '')] = (array) ($args[2] ?? []);

            return (new AuditEntry)->forceFill(['seq' => count($this->entries)]);
        });
        $this->app->instance(AuditService::class, $audit);
        $this->audit = $audit;
        $roles = new OneFactRoles;
        $this->app->instance(ResolvesRoles::class, $roles);
        $this->app->instance(ConstitutionalEngine::class, new ConstitutionalEngine($audit, new ConstitutionalValidator, $roles, new TrainingGateService));
    }

    private function person(string $email, bool $resident): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);
        if ($resident) {
            DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $id, 'jurisdiction_id' => $this->town, 'is_active' => true]);
        }

        return User::query()->findOrFail($id);
    }

    /** One tool call of the assistant, through the one permission check. */
    private function tool(string $uid, string $toolId, array $args): array
    {
        $m = new \ReflectionMethod(AssistantService::class, 'runTool');

        return $m->invoke(app(AssistantService::class), $uid, $toolId, $args, 'model');
    }

    /** The person decides the one waiting request on their screen. Returns what the tool answered. */
    private function decideWaiting(string $uid, bool $approve): ?string
    {
        $id = (string) DB::table('assistant_approvals')->where('user_id', $uid)->where('status', 'pending')->value('id');
        $this->assertTrue(app(Approvals::class)->decide($uid, $id, $approve, 'screen'));

        return $approve ? app(AssistantService::class)->runApproved($uid, $id) : null;
    }

    /** The audit entries of form filings: accepted and refused. Entries of a tool run are left out. */
    private function filings(): array
    {
        return array_values(array_filter($this->entries, fn ($e) => is_string($e['ref']) && str_starts_with($e['ref'], 'F-')));
    }

    /** The forms the engine's role rule allows a holder of these roles, read from the handlers. */
    private function allowedBy(array $roles): array
    {
        $out = [];
        foreach (FormRegistry::ids() as $id) {
            $class = FormRegistry::handlerFor($id);
            if ($class === null) {
                continue;
            }
            $handler = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
            // Lane place-links: the case venue order has no role; it is listed only for a justice of a closed court.
            if ($id === FormTools::VENUE_FORM) {
                continue;
            }
            if (! $handler->systemOnly() && ($handler->requiredRoles() === [] || array_intersect($handler->requiredRoles(), $roles) !== [])) {
                $out[] = $id;
            }
        }

        return $out;
    }

    public function test_the_list_of_forms_matches_the_roles_of_a_resident_and_of_a_non_resident(): void
    {
        $resident = $this->person('ann@example.test', true);
        $visitor = $this->person('bo@example.test', false);
        $tools = app(FormTools::class);

        $mine = $tools->mayFile($resident->id);
        $this->assertSame(RoleService::derive(true, false, true), $mine['data']['roles']);
        $this->assertSame($this->allowedBy(RoleService::derive(true, false, true)), array_column($mine['data']['forms'], 'id'));
        $theirs = $tools->mayFile($visitor->id);
        $this->assertSame(RoleService::derive(true, false, false), $theirs['data']['roles']);
        $this->assertSame($this->allowedBy(RoleService::derive(true, false, false)), array_column($theirs['data']['forms'], 'id'));

        $ids = fn (array $r) => array_column($r['data']['forms'], 'id');
        // Signing a petition needs a confirmed residency. Declaring a residency needs only an account.
        $this->assertContains('F-IND-010', $ids($mine));
        $this->assertNotContains('F-IND-010', $ids($theirs));
        $this->assertContains('F-IND-003', $ids($mine));
        $this->assertContains('F-IND-003', $ids($theirs));
        // A bill is introduced by a legislator. The confirmation of a residency is filed by the system only.
        $this->assertNotContains('F-LEG-003', $ids($mine));
        $this->assertNotContains('F-IND-006', $ids($mine));

        // The tool answers through the one permission check, and it names a form by its plain name.
        $said = $this->tool($resident->id, FormTools::LIST_TOOL, []);
        $this->assertNull($said['denied']);
        $this->assertStringContainsString('Petition Signature (F-IND-010)', $said['text']);
        $this->assertStringNotContainsString('F-IND-010', $this->tool($visitor->id, FormTools::LIST_TOOL, [])['text']);
        // The list can be kept to one kind of place.
        $this->assertSame([], array_values(array_filter($tools->mayFile($resident->id, ['place' => 'organization'])['data']['forms'], fn ($f) => $f['place'] !== 'organization')));
        $this->assertSame([], $this->filings(), 'Listing files nothing.');
    }

    public function test_a_filing_waits_for_approval_and_is_then_in_the_record_with_the_person_as_filer(): void
    {
        $u = $this->person('ann@example.test', true);
        $args = ['form_id' => 'F-IND-004', 'values' => ['jurisdiction_id' => $this->town]];

        $asked = $this->tool($u->id, FormTools::FILE_TOOL, $args);
        $this->assertSame('approval-pending', $asked['denied']);
        // The card shows the form by name and every value under its plain label.
        $this->assertStringContainsString('Form: Identity Verification Submission (F-IND-004)', (string) $asked['approval']['detail']);
        $this->assertStringContainsString('Community: '.$this->town, (string) $asked['approval']['detail']);
        $this->assertSame([], $this->filings(), 'Nothing is filed before the person approves.');
        // A filing goes into the record. Its card is high risk. Rulings of 2026-12-19: a spoken word alone does not approve it:
        // the card is read back first, and nothing is filed by that.
        $this->assertSame('high', $asked['approval']['risk']);
        $this->assertStringContainsString('Shall I do it?', (string) app(Approvals::class)->spoken($u->id, 'approve'));
        $this->assertSame(1, DB::table('assistant_approvals')->where('status', 'pending')->count());
        $this->assertSame([], $this->filings());

        $ran = $this->decideWaiting($u->id, true);
        $this->assertStringContainsString('Filed: Identity Verification Submission', (string) $ran);
        $this->assertSame([['event' => 'individual.identity_attestation_requested', 'ref' => 'F-IND-004', 'actor' => $u->id, 'rejected' => false]], $this->filings());
        $this->assertNull(app(AssistantService::class)->runApproved($u->id, (string) DB::table('assistant_approvals')->value('id')), 'An approved request files once.');
        $this->assertCount(1, $this->filings());
    }

    /**
     * Rulings flow-voice-only-acts and voice-real-civic-act (2026-12-19): a filing made by the
     * assistant tool is confirmed by voice alone. The card is read back, only a clear yes through
     * the same voice key files it, and the record carries the mark that it was confirmed by voice.
     */
    public function test_a_filing_is_read_back_and_a_clear_spoken_yes_files_it_marked_as_confirmed_by_voice(): void
    {
        $u = $this->person('ann@example.test', true);
        $this->tool($u->id, FormTools::FILE_TOOL, ['form_id' => 'F-IND-004', 'values' => ['jurisdiction_id' => $this->town]]);
        $approvals = app(Approvals::class);
        $id = (string) DB::table('assistant_approvals')->where('user_id', $u->id)->value('id');

        // A yes before any read-back is an answer to nothing.
        $this->assertNull($approvals->spoken($u->id, 'yes', 'key-one'));
        // The read-back: the form by its name and every value line, then the question. No id is said.
        $read = (string) $approvals->spoken($u->id, 'approve', 'key-one');
        $this->assertStringContainsString('Form: Identity Verification Submission.', $read);
        $this->assertStringContainsString('Filed by: you, in your own name.', $read);
        $this->assertStringContainsString('Community: the item you named.', $read);
        $this->assertStringEndsWith('Shall I do it?', $read);
        $this->assertStringNotContainsString('F-IND-004', $read);
        $this->assertStringNotContainsString($this->town, $read);
        $this->assertDoesNotMatchRegularExpression('/\b(yes|confirm|approve)\b/i', $read, 'the question holds no word that answers it');

        // Words that are not a clear yes, and a yes through another voice key, decide nothing.
        foreach ([['okay', 'key-one'], ['sure', 'key-one'], ['yeah go ahead', 'key-one'], ['yes', 'key-two'], ['yes', '']] as [$words, $key]) {
            $this->assertNull($approvals->spoken($u->id, $words, $key), $words.' / '.$key);
        }
        $this->assertSame('pending', DB::table('assistant_approvals')->where('id', $id)->value('status'));
        $this->assertSame([], $this->filings(), 'Nothing is filed before the clear yes.');

        // The clear yes of the same key: the card is approved by voice and the same tool files the form.
        $this->assertSame('Approved.', $approvals->spoken($u->id, 'Yes.', 'key-one'));
        $this->assertSame(['approved', 'voice'], [DB::table('assistant_approvals')->where('id', $id)->value('status'), DB::table('assistant_approvals')->where('id', $id)->value('decided_via')]);
        $ran = app(AssistantService::class)->runApproved($u->id, $id);
        $this->assertStringContainsString('Filed: Identity Verification Submission', (string) $ran);
        $this->assertSame([['event' => 'individual.identity_attestation_requested', 'ref' => 'F-IND-004', 'actor' => $u->id, 'rejected' => false]], $this->filings());
        $this->assertSame('voice', $this->payloads['F-IND-004']['_confirmed_by'] ?? null, 'the record says the filing was confirmed by voice');
        // One read-back confirms one request, once.
        $this->assertNull($approvals->spoken($u->id, 'yes', 'key-one'));
        $this->assertCount(1, $this->filings());
    }

    public function test_a_spoken_no_after_the_read_back_rejects_and_a_filing_approved_on_a_screen_carries_no_voice_mark(): void
    {
        $u = $this->person('ann@example.test', true);
        $args = ['form_id' => 'F-IND-004', 'values' => ['jurisdiction_id' => $this->town]];
        $this->tool($u->id, FormTools::FILE_TOOL, $args);
        $approvals = app(Approvals::class);
        $approvals->spoken($u->id, 'approve', 'key-one');
        $this->assertSame('Rejected.', $approvals->spoken($u->id, 'no', 'key-one'));
        $this->assertSame([], $this->filings());

        $this->tool($u->id, FormTools::FILE_TOOL, $args);
        $this->assertStringContainsString('Filed:', (string) $this->decideWaiting($u->id, true));
        $this->assertSame('screen', $this->payloads['F-IND-004']['_confirmed_by'] ?? null, 'the record says the filing was approved on a screen');
    }

    public function test_without_approval_nothing_is_filed(): void
    {
        $u = $this->person('ann@example.test', true);
        $this->tool($u->id, FormTools::FILE_TOOL, ['form_id' => 'F-IND-004', 'values' => ['jurisdiction_id' => $this->town]]);
        $this->assertSame(1, DB::table('assistant_approvals')->where('status', 'pending')->count());
        $this->assertSame([], $this->filings());

        $this->assertNull($this->decideWaiting($u->id, false));
        $this->assertSame([], $this->filings(), 'A rejected request files nothing.');
        $this->assertNull(app(AssistantService::class)->runApproved($u->id, (string) DB::table('assistant_approvals')->value('id')));
        $this->assertSame([], $this->filings());
    }

    public function test_a_missing_required_field_is_asked_for_and_no_card_is_made(): void
    {
        $u = $this->person('ann@example.test', true);

        $said = $this->tool($u->id, FormTools::FILE_TOOL, ['form_id' => 'F-IND-010', 'values' => []]);
        $this->assertNull($said['denied']);
        $this->assertStringContainsString('To file Petition Signature I still need', $said['text']);
        $this->assertStringContainsString('- Petition', $said['text']);

        // An appeal needs the case and the grounds. They are asked for by their plain labels, one in one answer (lane N1).
        $said = $this->tool($u->id, FormTools::FILE_TOOL, ['form_id' => 'f-ind-027', 'values' => ['statement' => 'See the hearing notes.']]);
        $this->assertStringContainsString('- Case you appeal', $said['text']);
        $this->assertStringNotContainsString('- Grounds', $said['text']);
        $this->assertStringContainsString('After that I ask for 1 more.', $said['text']);
        $said = $this->tool($u->id, FormTools::FILE_TOOL, ['form_id' => 'f-ind-027', 'values' => ['statement' => 'See the hearing notes.', 'case_id' => (string) Str::uuid()]]);
        $this->assertStringContainsString('- Grounds', $said['text']);
        $this->assertStringNotContainsString('After that', $said['text']);

        // A field that is needed only in one case is asked for in that case.
        $said = $this->tool($u->id, FormTools::FILE_TOOL, ['form_id' => 'F-IND-020', 'values' => ['action' => 'sign_agreement']]);
        $this->assertStringContainsString('- Agreement', $said['text']);
        $this->assertStringNotContainsString('Terms of the agreement', $said['text']);

        // A consent that must be yes is not taken as no.
        $said = $this->tool($u->id, FormTools::FILE_TOOL, ['form_id' => 'F-IND-003', 'values' => ['jurisdiction_id' => $this->town, 'ping_consent' => 'no']]);
        $this->assertStringContainsString('only when you say yes', $said['text']);

        // The id of an item is a UUID. Words in its place name no item.
        $said = $this->tool($u->id, FormTools::FILE_TOOL, ['form_id' => 'F-IND-010', 'values' => ['petition_id' => 'the park one']]);
        $this->assertStringContainsString('I did not understand these values for Petition Signature', $said['text']);

        $this->assertSame(0, DB::table('assistant_approvals')->count(), 'An incomplete request makes no card.');
        $this->assertSame([], $this->filings());
    }

    public function test_a_form_the_person_may_not_file_is_refused_by_the_engine_and_the_tool_says_so(): void
    {
        $visitor = $this->person('bo@example.test', false);
        $this->assertNotContains('R-04', app(ResolvesRoles::class)->rolesFor($visitor));

        // A petition signature needs a residency. (An endorsement needs an account only: ruling 2026-12-19.)
        $asked = $this->tool($visitor->id, FormTools::FILE_TOOL, ['form_id' => 'F-IND-010', 'values' => ['petition_id' => (string) Str::uuid()]]);
        $this->assertSame('approval-pending', $asked['denied']);
        $ran = (string) $this->decideWaiting($visitor->id, true);

        $this->assertStringContainsString('Petition Signature was refused', $ran);
        $this->assertStringContainsString('Nothing was filed', $ran);
        // The engine refused it and recorded the refusal, the same as for a click.
        $this->assertSame([['event' => 'petition.signed.rejected', 'ref' => 'F-IND-010', 'actor' => $visitor->id, 'rejected' => true]], $this->filings());
    }

    public function test_a_secret_ballot_a_key_and_an_unlisted_form_are_refused_by_the_general_tool(): void
    {
        $u = $this->person('ann@example.test', true);

        foreach (['F-IND-007', 'F-IND-008', 'F-ORG-010', 'F-IND-001'] as $form) {
            $said = $this->tool($u->id, FormTools::FILE_TOOL, ['form_id' => $form, 'values' => ['rankings' => ['a', 'b']]]);
            $this->assertStringContainsString('I cannot file', $said['text'], $form);
            $this->assertNotNull(FormFields::refusal($form), $form);
        }
        // A value under a secret name is never taken, for any form.
        $said = $this->tool($u->id, FormTools::FILE_TOOL, ['form_id' => 'F-IND-004', 'values' => ['password' => 'x']]);
        $this->assertStringContainsString('I never take a secret value', $said['text']);
        foreach (['api_key', 'answer_key', 'Private_Key', 'ballot', 'new_password', 'access_token'] as $name) {
            $this->assertTrue(FormFields::secret($name), $name);
        }
        // A field that is not on the form's list is not passed on.
        $said = $this->tool($u->id, FormTools::FILE_TOOL, ['form_id' => 'F-IND-004', 'values' => ['fee' => 5]]);
        $this->assertStringContainsString('has no field named "fee"', $said['text']);
        // Lane N1: a form that stays without a tool is refused with its written reason.
        $said = $this->tool($u->id, FormTools::FILE_TOOL, ['form_id' => 'F-ELB-008', 'values' => []]);
        $this->assertStringContainsString('I cannot file Manual District Draw for you. A district is drawn on the map.', $said['text']);
        $said = $this->tool($u->id, FormTools::FILE_TOOL, ['form_id' => 'F-XXX-999', 'values' => []]);
        $this->assertStringContainsString('I do not know a form', $said['text']);

        $this->assertSame(0, DB::table('assistant_approvals')->count());
        $this->assertSame([], $this->filings());
    }

    public function test_the_field_list_is_well_formed_and_the_coverage_command_lists_every_form(): void
    {
        $this->assertNotSame([], FormFields::covered());
        foreach (FormFields::covered() as $id) {
            $entry = FormFields::for($id);
            $this->assertNotNull($entry, "$id is not a form of the registry.");
            $this->assertNotNull(FormRegistry::handlerFor($id), "$id has no handler.");
            $this->assertNull(FormFields::refusal($id), "$id is covered and refused.");
            $this->assertContains($entry['place'], FormFields::PLACES, $id);
            $names = array_column($entry['fields'], 'name');
            $this->assertSame($names, array_unique($names), "$id lists a field twice.");
            foreach ($entry['fields'] as $f) {
                $this->assertContains($f['type'], ['text', 'longtext', 'id', 'uuid', 'boolean', 'choice', 'list', 'number', 'object'], "$id {$f['name']}");
                $this->assertContains($f['source'], ['typed', 'in_front', 'choice'], "$id {$f['name']}");
                $this->assertNotSame('', trim((string) $f['label']), "$id {$f['name']} needs a plain label.");
                $this->assertIsBool($f['required']);
                $this->assertFalse(FormFields::secret($f['name']), "$id {$f['name']} is a secret name.");
                $this->assertSame($f['type'] === 'choice', is_array($f['choices']) && $f['choices'] !== [], "$id {$f['name']}");
                foreach (array_keys($f['needed_when'] ?? []) as $other) {
                    $this->assertContains($other, $names, "$id {$f['name']} depends on an unknown field.");
                }
                if ($f['needed_unless'] !== null) {
                    $this->assertContains($f['needed_unless'], $names, "$id {$f['name']} depends on an unknown field.");
                }
            }
        }
        // The forms residents file most are covered.
        foreach (['F-IND-003', 'F-IND-009', 'F-IND-010', 'F-IND-011', 'F-IND-025', 'F-IND-026', 'F-IND-027', 'F-IND-019', 'F-IND-020', 'F-IND-013'] as $id) {
            $this->assertContains($id, FormFields::covered());
        }

        $rows = FormFields::coverage();
        $this->assertSame(FormRegistry::ids(), array_column($rows, 'id'));
        $this->assertSame(count(FormFields::covered()), count(array_filter($rows, fn ($r) => $r['status'] === 'covered')));

        $this->artisan('assistant:form-coverage')
            ->expectsOutputToContain('Petition Signature (2 fields)')
            ->expectsOutputToContain(count(FormRegistry::ids()).' forms. Covered: '.count(FormFields::covered()).'.')
            ->assertExitCode(0);
    }

    // ------------------------------------------------------------------
    // Wave V, W-0596: each sentence of the done-when, asked the way a person asks.
    // ------------------------------------------------------------------

    /** "What can I file here?" in words, with no model: the list is the forms the person's roles allow. */
    public function test_the_words_what_can_i_file_here_give_the_forms_the_roles_of_the_person_allow(): void
    {
        config(['assistant.endpoint' => null, 'assistant.model' => null]);
        $resident = $this->person('ann@example.test', true);
        $visitor = $this->person('bo@example.test', false);

        foreach ([[$resident, RoleService::derive(true, false, true)], [$visitor, RoleService::derive(true, false, false)]] as [$u, $roles]) {
            $reply = app(AssistantService::class)->reply((string) $u->id, 'What can I file here?');
            $this->assertSame([FormTools::LIST_TOOL, null], [$reply['tool'], $reply['denied']]);
            // Each line names one form. The lines are exactly the forms the engine's role rule allows these roles
            // and that the tool can file. The rest of what the roles allow is counted in one sentence.
            preg_match_all('/^- .+ \((F-[A-Z]+-\d{3})\)$/m', $reply['text'], $m);
            $allowed = $this->allowedBy($roles);
            $fileable = array_values(array_filter($allowed, fn ($id) => FormFields::for($id) !== null && FormFields::refusal($id) === null));
            $this->assertNotSame([], $fileable);
            $this->assertSame($fileable, $m[1]);
            $more = count($allowed) - count($fileable);
            if ($more > 0) {
                $this->assertStringContainsString("Your roles allow {$more} more.", $reply['text']);
            }
        }
        $this->assertSame([], $this->filings(), 'Asking files nothing.');
        $this->assertSame(0, DB::table('assistant_approvals')->count());
    }

    /** The approval card shows every field value: no value is left out and no line is added. */
    public function test_the_card_shows_every_field_value_of_a_form_with_several_fields(): void
    {
        $u = $this->person('ann@example.test', true);
        $labels = fn (string $form) => array_column(FormFields::for($form)['fields'], 'label', 'name');

        $appeal = ['case_id' => (string) Str::uuid(), 'grounds' => 'The notice was never served.', 'statement' => 'See the hearing notes of 3 March.'];
        $asked = $this->tool($u->id, FormTools::FILE_TOOL, ['form_id' => 'F-IND-027', 'values' => $appeal]);
        $this->assertSame('approval-pending', $asked['denied']);
        foreach ($appeal as $name => $value) {
            $this->assertStringContainsString($labels('F-IND-027')[$name].': '.$value, (string) $asked['approval']['detail'], $name);
        }
        $this->assertCount(2 + count($appeal), app(FormTools::class)->cardLines(['form_id' => 'F-IND-027', 'values' => $appeal]));

        // A yes, a longer text and a list are shown in words.
        $election = (string) Str::uuid();
        $candidacy = ['election_id' => $election, 'residency_attested' => 'yes', 'platform_statement' => 'Clean water for all.', 'position_tags' => 'water, parks'];
        $asked = $this->tool($u->id, FormTools::FILE_TOOL, ['form_id' => 'F-IND-011', 'values' => $candidacy]);
        $this->assertSame('approval-pending', $asked['denied']);
        $detail = (string) $asked['approval']['detail'];
        foreach (['election_id' => $election, 'residency_attested' => 'yes', 'platform_statement' => 'Clean water for all.', 'position_tags' => 'water, parks'] as $name => $shown) {
            $this->assertStringContainsString($labels('F-IND-011')[$name].': '.$shown, $detail, $name);
        }
        $this->assertStringContainsString('Filed by: you, in your own name.', $detail);
        $this->assertCount(2 + count($candidacy), app(FormTools::class)->cardLines(['form_id' => 'F-IND-011', 'values' => $candidacy]));
        // The waiting request holds the values the card shows, and nothing is filed yet.
        $stored = json_decode((string) DB::table('assistant_approvals')->where('id', $asked['approval']['id'])->value('tool_args'), true);
        $this->assertSame($candidacy, $stored['values']);
        $this->assertSame([], $this->filings());
    }

    /** The lesson tables and the audit table the training gate reads, with one live lesson of the legislature track. */
    private function liveLegislatureTraining(): void
    {
        foreach (['education_modules', 'education_tracks', 'audit_log'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('education_tracks', function ($t) {
            $t->uuid('id')->primary();
            $t->string('key');
            $t->string('status');
            $t->unsignedSmallInteger('ordering')->default(0);
            $t->timestampTz('deleted_at')->nullable();
        });
        Schema::create('education_modules', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('track_id');
            $t->string('key');
            $t->string('status');
            $t->unsignedSmallInteger('ordering')->default(0);
            $t->string('practice_flow', 40)->nullable();
            $t->timestampTz('deleted_at')->nullable();
        });
        Schema::create('audit_log', function ($t) {
            $t->increments('seq');
            $t->uuid('id');
            $t->string('event');
            $t->string('ref')->nullable();
            $t->uuid('actor_user_id')->nullable();
            $t->boolean('rejected')->default(false);
            $t->text('payload')->nullable();
        });
        LessonPractice::reset();
        $track = (string) Str::uuid();
        DB::table('education_tracks')->insert(['id' => $track, 'key' => 'legislature', 'status' => 'live']);
        DB::table('education_modules')->insert(['id' => (string) Str::uuid(), 'track_id' => $track, 'key' => 'floor', 'status' => 'live']);
    }

    /**
     * A person without the role, and a person with the role and without its training, are refused by the
     * tool exactly as by a click: the same rule answers, with the same words, and the record holds the same entry.
     */
    public function test_a_person_without_the_role_or_the_training_is_refused_the_same_as_by_a_click(): void
    {
        $this->liveLegislatureTraining();
        $member = $this->person('cy@example.test', true);
        $resident = $this->person('ann@example.test', true);
        // Cy holds a seat (R-09). Ann is a resident with no seat.
        $roles = new SeatRoles([(string) $member->id]);
        $this->app->instance(ResolvesRoles::class, $roles);
        $this->app->instance(ConstitutionalEngine::class, new ConstitutionalEngine($this->audit, new ConstitutionalValidator, $roles, app(TrainingGateService::class)));
        $bill = ['legislature_id' => (string) Str::uuid(), 'act_type' => 'ordinary', 'title' => 'Clean Water Act'];

        // 1. No role. By a click the engine refuses and records the refusal.
        try {
            app(ConstitutionalEngine::class)->file('F-LEG-003', $resident, $bill);
            $this->fail('A resident with no seat introduces no bill.');
        } catch (ConstitutionalViolation $click) {
            $this->assertNotInstanceOf(TrainingRequired::class, $click);
        }
        $byClick = $this->filings();
        $this->assertSame([['event' => $byClick[0]['event'], 'ref' => 'F-LEG-003', 'actor' => $resident->id, 'rejected' => true]], $byClick);
        // By the tool: the list does not offer the form, and a filing that is asked for anyway ends the same way.
        $this->assertNotContains('F-LEG-003', array_column(app(FormTools::class)->mayFile($resident->id)['data']['forms'], 'id'));
        $this->entries = [];
        $this->assertSame('approval-pending', $this->tool($resident->id, FormTools::FILE_TOOL, ['form_id' => 'F-LEG-003', 'values' => $bill])['denied']);
        $ran = (string) $this->decideWaiting($resident->id, true);
        $this->assertStringContainsString('Bill Introduction was refused. '.$click->getMessage(), $ran);
        $this->assertStringContainsString('Nothing was filed', $ran);
        $this->assertSame($byClick, $this->filings(), 'The record holds the same refusal as for a click.');

        // 2. The role, and no training. By a click the engine answers with the training refusal.
        $this->entries = [];
        try {
            app(ConstitutionalEngine::class)->file('F-LEG-003', $member, $bill);
            $this->fail('A member who has not passed the training is asked for it first.');
        } catch (TrainingRequired $click) {
            $this->assertSame('legislature', $click->track);
        }
        $byClick = $this->filings();
        $this->assertCount(1, $byClick);
        $this->assertTrue($byClick[0]['rejected']);
        // By the tool: the roles allow the form, so the list offers it. The filing is refused by the same gate.
        $this->assertContains('F-LEG-003', array_column(app(FormTools::class)->mayFile($member->id)['data']['forms'], 'id'));
        $this->entries = [];
        $this->assertSame('approval-pending', $this->tool($member->id, FormTools::FILE_TOOL, ['form_id' => 'F-LEG-003', 'values' => $bill])['denied']);
        $ran = (string) $this->decideWaiting($member->id, true);
        $this->assertStringContainsString('Bill Introduction was not filed. This role asks for its training first.', $ran);
        $this->assertStringContainsString('The lesson is at '.$click->lessonHref.'.', $ran);
        $this->assertSame($byClick, $this->filings(), 'The record holds the same refusal as for a click.');

        // 3. The member passes the training. The gate lets the same filing through, by a click and by the tool.
        DB::table('audit_log')->insert(['id' => (string) Str::uuid(), 'event' => 'education.training_completed', 'ref' => 'F-EDU-001', 'actor_user_id' => $member->id,
            'rejected' => false, 'payload' => json_encode(['track_key' => 'legislature', 'module_key' => 'floor', 'passed' => true])]);
        app(TrainingGateService::class)->assertMayAct($member, 'F-LEG-003');
        $this->assertSame('approval-pending', $this->tool($member->id, FormTools::FILE_TOOL, ['form_id' => 'F-LEG-003', 'values' => ['title' => 'Clean Water Act, second text'] + $bill])['denied']);
        $this->assertStringNotContainsString('training', (string) $this->decideWaiting($member->id, true));
    }

    /**
     * "File one", asked through a model (a test double): the model asks for the tool, the person gets the
     * card, and after the yes the filing is in the record with the person as the filer. The form takes the
     * place in front of the person (W-0598), and the card names that place.
     */
    public function test_a_model_asks_to_file_a_form_and_after_the_yes_it_is_in_the_record_with_the_person_as_filer(): void
    {
        Schema::dropIfExists('jurisdictions');
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('slug');
            $t->uuid('parent_id')->nullable();
            $t->bigInteger('population')->nullable();
            $t->boolean('is_civic_active')->default(true);
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        DB::table('jurisdictions')->insert(['id' => $this->town, 'name' => 'Riverton', 'slug' => 'riverton', 'created_at' => now(), 'updated_at' => now()]);
        $u = $this->person('ann@example.test', true);
        config(['assistant.endpoint' => 'http://model.test/v1', 'assistant.model' => 'test-model', 'assistant.api_key' => 'test']);
        // The model double asks for the filing tool with the form and no value, then says one closing sentence.
        Http::fake(['model.test/*' => Http::sequence()
            ->push(['choices' => [['message' => ['content' => null, 'tool_calls' => [['id' => 'c1', 'type' => 'function',
                'function' => ['name' => FormTools::FILE_TOOL, 'arguments' => json_encode(['form_id' => 'F-IND-004', 'values' => (object) [],
                    // A call cannot name another item for the card: this value is dropped.
                    'about' => ['kind' => 'place', 'id' => (string) Str::uuid()]])]]]]]]])
            ->push(['choices' => [['message' => ['content' => 'I asked for your approval.']]]])]);
        $screen = ['path' => '/jurisdictions/riverton', 'title' => 'Riverton', 'text' => 'x', 'item' => ['kind' => 'place', 'id' => $this->town]];

        $reply = app(AssistantService::class)->reply((string) $u->id, 'Ask to verify my identity here', [], ['screen' => $screen]);
        $this->assertSame('approval-pending', $reply['denied']);
        $detail = (string) $reply['approval']['detail'];
        $this->assertStringContainsString('Form: Identity Verification Submission (F-IND-004)', $detail);
        $this->assertStringContainsString('Community: '.$this->town, $detail);
        $this->assertStringContainsString('This place: Riverton', $detail);
        $this->assertSame([], $this->filings(), 'Nothing is filed before the person approves.');
        $stored = json_decode((string) DB::table('assistant_approvals')->where('id', $reply['approval']['id'])->value('tool_args'), true);
        $this->assertSame(['kind' => 'place', 'id' => $this->town], $stored['about']);

        $ran = (string) $this->decideWaiting($u->id, true);
        $this->assertStringContainsString('Filed: Identity Verification Submission. It is in the record in your name', $ran);
        $this->assertSame([['event' => 'individual.identity_attestation_requested', 'ref' => 'F-IND-004', 'actor' => $u->id, 'rejected' => false]], $this->filings());
    }
}

/** The role lookup of a test with a seated member: the one residency fact, and a seat (R-09) for the named people. */
class SeatRoles implements ResolvesRoles
{
    /** @param  list<string>  $members */
    public function __construct(private readonly array $members) {}

    public function rolesFor(?User $user): array
    {
        $roles = (new OneFactRoles)->rolesFor($user);

        return $user !== null && in_array((string) $user->getKey(), $this->members, true) ? array_values(array_unique(array_merge($roles, ['R-09']))) : $roles;
    }
}

/**
 * The role lookup for this test. It reads the one fact from the same table and columns the real
 * lookup reads it from, and gives it to the real rule.
 */
class OneFactRoles implements ResolvesRoles
{
    public function rolesFor(?User $user): array
    {
        if ($user === null) {
            return [];
        }

        return RoleService::derive(
            authenticated: true,
            hasActiveClaim: false,
            hasActiveAssociation: DB::table('residency_confirmations')->where('user_id', (string) $user->getKey())->where('is_active', true)->exists(),
        );
    }
}
