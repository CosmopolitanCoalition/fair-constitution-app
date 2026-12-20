<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\Contracts\ResolvesRoles;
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
use App\Services\RoleService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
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
