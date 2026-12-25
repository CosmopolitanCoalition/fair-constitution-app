<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Account\ExportSections;
use App\Services\Backup\FilesBackup;
use App\Services\Backup\PeopleBackup;
use App\Services\Flows\Civic\SignDocumentGuide;
use App\Services\Flows\FlowHolder;
use App\Services\Notifier\Notifier;
use App\Services\Redlines\RedlineService;
use App\Services\Redlines\ResidentAgreementService;
use App\Services\Signing\Paper\Papers;
use App\Services\Signing\Paper\SignatureSheet;
use App\Services\Signing\SignatureRequests;
use App\Services\Signing\SignatureSubjects;
use App\Services\Signing\SignatureTools;
use App\Services\Signing\SigningProgram;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\Feature\Flows\Concerns\CivicFlowFixture;
use Tests\Support\FakeDocuSeal;
use Tests\TestCase;

/**
 * Row W-1115, lane 2: documents out for signature. Two people sign one agreement and one contract, each party gets
 * the signed PDF and the audit trail with the kept SHA-256, everybody else is refused, and the signature that counts
 * is the form of the app. DocuSeal is the stand-in Tests\Support\FakeDocuSeal. Runs on the sqlite fixture connection.
 */
class SignatureRequestsTest extends TestCase
{
    use CivicFlowFixture;

    private const KEY = 'made-up-key-of-the-test';

    private FakeDocuSeal $seal;

    /** @var list<array{0: string, 1: string, 2: ?string}> */
    private array $told = [];

    private User $ann;

    private User $ben;

    private User $eve;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCivic(['org_contracts', 'org_document_packages', 'org_document_package_versions']);
        foreach (['redlines', 'clauses', 'resident_agreement_signers', 'resident_agreements', 'signature_request_signers', 'signature_requests'] as $t) {
            Schema::dropIfExists($t);
        }
        foreach (['2026_07_29_210000_clause_redlines_and_resident_agreements', '2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_12_140000_owned_credentials', '2026_12_12_230000_credential_types', '2027_02_04_150000_create_signature_requests'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        if (! Schema::hasColumn('instance_settings', 'box_choices')) {
            Schema::table('instance_settings', fn ($t) => $t->text('box_choices')->nullable());
        }
        $this->mock(Notifier::class, fn (MockInterface $m) => $m->shouldReceive('toPerson')->andReturnUsing(function ($user, $source, $level, $title, $body, $key) {
            $this->told[] = [$user, $title(), $key];
        }));
        Storage::fake('local');
        Cache::flush();
        $this->seal = new FakeDocuSeal(self::KEY);
        [$this->ann, $this->ben, $this->eve] = [$this->person('Ann Resident'), $this->person('Ben Resident'), $this->person('Eve Outsider')];
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    // ─── An agreement between two people ─────────────────────

    public function test_two_people_sign_an_agreement_and_the_form_of_the_app_is_the_act_that_counts(): void
    {
        $this->connect();
        $id = $this->agreement();
        $this->actingAs($this->ann)->getJson('/signatures/for/resident/'.$id)->assertOk()->assertJsonPath('can_send', true);
        $sent = $this->postJson('/signatures', ['type' => 'resident', 'id' => $id])->assertCreated()->json('request');
        $r = $sent['id'];

        // The PDF of the exact text is kept, and the sheet at DocuSeal names its SHA-256. No mail address leaves the box.
        $row = $this->row($r);
        $this->assertSame(hash('sha256', Storage::disk('local')->get($row->document_path)), $row->document_sha256);
        $post = array_values(array_filter($this->seal->calls, fn ($c) => $c[0] === 'POST'))[0][2];
        $this->assertSame([7, false, 'random'], [$post['template_id'], $post['send_email'], $post['order']]);
        $this->assertSame(['Trade pact', $row->document_sha256, $r], [$post['submitters'][0]['values']['Document'], $post['submitters'][0]['values']['File SHA-256'], $post['submitters'][0]['values']['Request']]);
        $this->assertSame($row->document_sha256, $post['submitters'][1]['values']['Paper 2']);
        $this->assertStringNotContainsString('@', json_encode($post));
        $this->assertStringNotContainsString('slug', (string) DB::table('signature_request_signers')->value('link_sealed'));

        // Each signer gets the own link only.
        $this->assertSame(['https://docuseal.example.org/s/slug41x1', null], array_column($sent['signers'], 'link'));
        $this->actingAs($this->ben)->getJson('/signatures/'.$r)->assertOk()->assertJsonPath('request.my.link', 'https://docuseal.example.org/s/slug41x2')->assertJsonPath('request.signers.0.link', null);
        $this->getJson('/signatures/waiting')->assertJsonPath('requests.0.id', $r);
        $this->postJson("/signatures/$r/confirm")->assertStatus(422);

        // Both sign there. That alone changes nothing in the app.
        $this->seal->sign('41', 1);
        $this->seal->sign('41', 2);
        $this->postJson("/signatures/$r/check")->assertOk()->assertJsonPath('request.status', 'completed')->assertJsonPath('request.my.needs_confirm', true);
        $this->assertSame('offered', DB::table('resident_agreements')->where('id', $id)->value('status'));
        $this->assertContains([(string) $this->ben->id, 'Confirm your signature', 'signature-confirm:'.$r], $this->told);

        $this->postJson("/signatures/$r/confirm")->assertOk()->assertJsonPath('request.my.needs_confirm', false);
        $this->assertSame('active', DB::table('resident_agreements')->where('id', $id)->value('status'));
        $this->assertSame(1, DB::table('audit_log')->where('ref', 'F-IND-020')->where('rejected', false)->where('actor_user_id', $this->ben->id)->count());
        // Ann started the agreement, so her signature stood in the app. Her confirmation files nothing twice.
        $this->actingAs($this->ann)->postJson("/signatures/$r/confirm")->assertOk();
        $this->assertSame(0, DB::table('audit_log')->where('ref', 'F-IND-020')->where('actor_user_id', $this->ann->id)->count());

        // Each party downloads the files, and the kept SHA-256 is the one of the bytes.
        foreach ([$this->ann, $this->ben] as $who) {
            foreach (SignatureRequests::FILES as $which) {
                $res = $this->actingAs($who)->get("/signatures/$r/files/$which")->assertOk();
                $this->assertSame($this->row($r)->{$which.'_sha256'}, hash('sha256', $res->streamedContent()), $which);
            }
        }
        // The files came from the address of the API, with no key.
        $files = array_values(array_filter($this->seal->calls, fn ($c) => $c[0] === 'FILE'));
        $this->assertSame([['FILE', 'http://192.168.1.60:3000/file/signed.pdf', []], ['FILE', 'http://192.168.1.60:3000/file/audit.pdf', []]], $files);
    }

    public function test_an_outsider_gets_nothing(): void
    {
        $this->connect();
        $id = $this->agreement();
        $r = $this->send($this->ann, 'resident', $id);
        $this->actingAs($this->eve);
        foreach (["/signatures/$r", '/signatures/for/resident/'.$id, "/signatures/$r/files/document"] as $url) {
            $this->getJson($url)->assertForbidden();
        }
        foreach (['check', 'confirm', 'cancel'] as $act) {
            $this->postJson("/signatures/$r/$act")->assertForbidden();
        }
        $this->postJson('/signatures', ['type' => 'resident', 'id' => $id])->assertStatus(422);
        $this->getJson('/signatures/waiting')->assertExactJson(['requests' => []]);
        $this->getJson("/signatures/$r/files/other")->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->getJson("/signatures/$r/files/document")->assertUnauthorized();
        $this->assertSame('open', $this->row($r)->status);
    }

    public function test_a_file_that_was_changed_on_the_disk_is_not_given_out(): void
    {
        $this->connect();
        $r = $this->send($this->ann, 'resident', $this->agreement());
        Storage::disk('local')->put($this->row($r)->document_path, "%PDF-1.4\nanother text");
        $this->actingAs($this->ann)->getJson("/signatures/$r/files/document")->assertStatus(409);
    }

    // ─── The text changes ────────────────────────────────────

    public function test_a_changed_text_ends_the_request_and_a_late_signature_counts_nowhere(): void
    {
        $this->connect();
        $id = $this->agreement();
        $r = $this->send($this->ann, 'resident', $id);
        $this->seal->sign('41', 2);
        $this->requests()->check($r);
        $red = app(RedlineService::class);
        $clause = (string) DB::table('clauses')->where('subject_id', $id)->value('id');
        $red->acceptForAgreement($red->propose(RedlineService::SUBJECT_RESIDENT, $id, $clause, 'edit', 'We trade on Mondays.', null, null, (string) $this->ann->id)['redline_id']);
        $row = $this->row($r);
        $this->assertSame(['cancelled', 'text_changed'], [$row->status, $row->closed_reason]);
        $this->assertSame([1, 0], [$this->seal->count('DELETE', '/submissions/41'), (int) $row->provider_open]);
        $this->actingAs($this->ben)->postJson("/signatures/$r/confirm")->assertStatus(422);
        $this->assertNull(DB::table('resident_agreement_signers')->where('agreement_id', $id)->where('signer_user_id', $this->ben->id)->value('signed_at'));
        // The new text goes out as a new request with another SHA-256.
        $next = $this->send($this->ann, 'resident', $id);
        $this->assertNotSame($row->text_sha256, $this->row($next)->text_sha256);
    }

    public function test_a_text_changed_behind_the_app_is_found_at_the_confirmation(): void
    {
        $this->connect();
        $id = $this->agreement();
        $r = $this->send($this->ann, 'resident', $id);
        $this->seal->sign('41', 2);
        $this->requests()->check($r);
        DB::table('clauses')->where('subject_id', $id)->update(['body' => 'We trade fairly!']);
        $this->actingAs($this->ben)->postJson("/signatures/$r/confirm")->assertStatus(422);
        $this->assertSame('cancelled', $this->row($r)->status);
        $this->assertNull(DB::table('resident_agreement_signers')->where('agreement_id', $id)->where('signer_user_id', $this->ben->id)->value('signed_at'));
    }

    public function test_a_text_that_changes_while_the_document_goes_out_is_not_sent(): void
    {
        $this->connect();
        $id = $this->agreement();
        $this->seal->during = fn () => SignatureRequests::textChanged('resident', $id);
        $this->actingAs($this->ann)->postJson('/signatures', ['type' => 'resident', 'id' => $id])->assertStatus(422);
        $this->assertSame(['cancelled', 0, 1], [DB::table('signature_requests')->value('status'), (int) DB::table('signature_requests')->value('provider_open'), $this->seal->count('DELETE', '/submissions/41')]);
    }

    public function test_when_docuseal_is_down_the_change_is_saved_and_docuseal_is_told_later(): void
    {
        $this->connect();
        $id = $this->agreement();
        $r = $this->send($this->ann, 'resident', $id);
        $this->seal->mode = 'down';
        SignatureRequests::textChanged('resident', $id);
        $this->assertSame(['cancelled', 1], [$this->row($r)->status, (int) $this->row($r)->provider_open]);
        $this->seal->mode = 'ok';
        $this->travel(3)->hours();
        $this->assertSame(1, $this->requests()->checkDue());
        $this->assertSame([0, 1], [(int) $this->row($r)->provider_open, $this->seal->count('DELETE')]);
        $this->assertSame(0, $this->requests()->checkDue());
    }

    // ─── A contract and a document of an organization ────────

    public function test_a_contract_of_an_organization_is_signed_and_confirmed(): void
    {
        $this->connect();
        [$org, $contract] = $this->contract();
        $r = $this->send($this->ann, 'org_contract', $contract);
        $this->assertSame([[(string) $this->ann->id, 'org'], [(string) $this->ben->id, 'counterparty']],
            DB::table('signature_request_signers')->where('request_id', $r)->orderBy('position')->get()->map(fn ($s) => [$s->user_id, $s->party])->all());
        $this->seal->sign('41', 1);
        $this->seal->sign('41', 2);
        $this->requests()->check($r);
        $this->assertNull(DB::table('org_contracts')->where('id', $contract)->value('signed_by_org_at'));
        $this->actingAs($this->ann)->postJson("/signatures/$r/confirm")->assertOk();
        $row = DB::table('org_contracts')->where('id', $contract)->first();
        $this->assertSame(['active', true], [$row->status, $row->signed_by_org_at !== null]);
        $this->actingAs($this->ben)->get("/signatures/$r/files/signed")->assertOk();
        $this->actingAs($this->eve)->getJson("/signatures/$r/files/signed")->assertForbidden();
        $this->assertNotNull($org);
    }

    public function test_a_document_goes_to_members_and_to_a_guest_and_a_known_address_binds_the_person(): void
    {
        $this->connect();
        [$org] = $this->contract();
        [$package, $version] = [(string) Str::uuid(), (string) Str::uuid()];
        DB::table('org_document_packages')->insert(['id' => $package, 'organization_id' => $org, 'key' => 'house', 'name' => 'House rules', 'kind' => 'other', 'status' => 'active']);
        DB::table('org_document_package_versions')->insert(['id' => $version, 'package_id' => $package, 'version_no' => 2, 'content' => 'Shut the door.', 'created_at' => now()]);
        DB::table('users')->where('id', $this->eve->id)->update(['email' => 'eve@example.test', 'email_verified_at' => null]);
        $this->actingAs($this->ann);
        $body = ['type' => 'org_document', 'id' => $version];
        $this->postJson('/signatures', $body)->assertStatus(422);
        $this->postJson('/signatures', $body + ['members' => [(string) $this->eve->id]])->assertStatus(422);
        $this->postJson('/signatures', $body + ['guests' => [['name' => 'G', 'email' => 'no address']]])->assertStatus(422);
        $made = $this->postJson('/signatures', $body + ['members' => [(string) $this->ann->id], 'guests' => [['name' => 'Eve', 'email' => 'EVE@example.test'], ['name' => 'Gus']]])->assertCreated()->json('request');
        $r = $made['id'];
        // The sender hands a guest the link. DocuSeal gets the address of a guest, and mails that person only.
        $this->assertSame([true, true], [$made['signers'][1]['link'] !== null, $made['signers'][2]['link'] !== null]);
        $people = array_values(array_filter($this->seal->calls, fn ($c) => $c[0] === 'POST'))[0][2]['submitters'];
        $this->assertSame([false, true, false], array_column($people, 'send_email'));
        $this->assertSame([null, 'eve@example.test', null], array_map(fn ($p) => $p['email'] ?? null, $people));
        // An address that is not confirmed binds nobody.
        $this->actingAs($this->eve->refresh())->getJson("/signatures/$r")->assertForbidden();
        DB::table('users')->where('id', $this->eve->id)->update(['email_verified_at' => now()]);
        $this->actingAs($this->eve->refresh())->getJson('/signatures/waiting')->assertOk()->assertJsonPath('requests.0.id', $r);
        $this->assertSame((string) $this->eve->id, DB::table('signature_request_signers')->where('request_id', $r)->where('position', 2)->value('user_id'));
        // The sender is not told that the address has an account.
        $seen = $this->actingAs($this->ann)->getJson("/signatures/$r")->json('request.signers.1');
        $this->assertSame([true, false], [$seen['guest'], $seen['me']]);
        $this->assertStringNotContainsString((string) $this->eve->id, json_encode($seen));
        foreach ([1, 2, 3] as $n) {
            $this->seal->sign('41', $n);
        }
        $this->requests()->check($r);
        $this->actingAs($this->eve)->get("/signatures/$r/files/signed")->assertOk();
        // The people who may work with the documents of the organization send it. A member may not.
        $this->assertFalse(app(SignatureSubjects::class)->maySend(app(SignatureSubjects::class)->find('org_document', $version), $this->ben));
    }

    public function test_a_guest_reads_the_document_signs_and_gets_the_signed_copy_without_an_account(): void
    {
        $this->connect();
        $r = $this->actingAs($this->ann)->postJson('/signatures', ['type' => 'resident', 'id' => $this->agreement(), 'guests' => [['name' => 'Gus {{account.name}}', 'email' => 'gus@example.test']]])->assertCreated()->json('request');
        $url = $r['signers'][2]['page'];
        $page = (string) parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
        $this->assertSame([null, null], [$r['signers'][0]['page'], $r['signers'][1]['page']], 'only a guest has such a page');
        // The mail of DocuSeal leads to the document, and a name cannot fill in words there.
        $mail = array_values(array_filter($this->seal->calls, fn ($c) => $c[1] === '/submissions'))[0][2]['submitters'];
        $this->assertStringContainsString($url, $mail[2]['message']['body']);
        $this->assertSame(1, substr_count($mail[2]['message']['body'], '{{'));
        $this->assertArrayNotHasKey('message', $mail[0]);

        auth()->logout();
        $html = $this->get($page)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')->assertSee('https://docuseal.example.org/s/slug41x3')->assertDontSee('slug41x1')->getContent();
        $this->assertStringContainsString('no-store', (string) $this->get($page)->headers->get('Cache-Control'));
        preg_match_all('#href="(/signatures/guest/[^"]+)"#', $html, $m);
        $this->assertCount(1, $m[1]);
        $document = html_entity_decode($m[1][0]);
        $this->assertStringStartsWith('%PDF', $this->get($document)->assertOk()->streamedContent());
        // A made-up address, another file with the signature of this one, and the id of a signer with an account open nothing.
        $this->get(strtok($page, '?'))->assertForbidden();
        $this->get(str_replace('/document?', '/signed?', $document))->assertForbidden();
        $party = DB::table('signature_request_signers')->where('request_id', $r['id'])->where('position', 1)->value('id');
        $this->get(substr($g = SignatureRequests::guestPage((string) $party), (int) strpos($g, '/signatures/')))->assertNotFound();

        foreach ([1, 2, 3] as $n) {
            $this->seal->sign('41', $n);
        }
        $this->requests()->check($r['id']);
        preg_match_all('#href="(/signatures/guest/[^"]+)"#', $done = $this->get($page)->assertOk()->getContent(), $m);
        $this->assertCount(3, $m[1]);
        $this->assertStringNotContainsString('/s/slug41x3', $done);
        $this->assertSame($this->seal->signed, $this->get(html_entity_decode($m[1][1]))->assertOk()->streamedContent());
    }

    public function test_a_cancelled_request_gives_a_guest_no_document_and_no_link(): void
    {
        $this->connect();
        $r = $this->actingAs($this->ann)->postJson('/signatures', ['type' => 'resident', 'id' => $this->agreement(), 'guests' => [['name' => 'Gus']]])->assertCreated()->json('request');
        $url = $r['signers'][2]['page'];
        $page = substr($url, (int) strpos($url, '/signatures/'));
        preg_match('#href="(/signatures/guest/[^"]+)"#', $this->get($page)->getContent(), $m);
        $this->postJson("/signatures/{$r['id']}/cancel")->assertOk();
        $this->get($page)->assertOk()->assertSee('A party cancelled this request.')->assertDontSee('/s/slug')->assertDontSee('href="/signatures');
        $this->get(html_entity_decode($m[1]))->assertNotFound();
    }

    public function test_a_cancel_during_a_check_is_not_undone_by_the_files_that_come_late(): void
    {
        $this->connect();
        $r = $this->send($this->ann, 'resident', $this->agreement());
        $this->seal->sign('41', 1);
        $this->seal->sign('41', 2);
        $this->seal->duringFile = fn () => $this->requests()->cancel($this->ann, $r);
        $this->requests()->check($r);
        $row = $this->row($r);
        $this->assertSame(['cancelled', 'by_person', null, null], [$row->status, $row->closed_reason, $row->signed_path, $row->completed_at]);
        Storage::disk('local')->assertMissing("signatures/$r/signed.pdf");
        $this->requests()->checkDue();
        $this->assertSame(1, $this->seal->count('DELETE', '/submissions/41'), 'DocuSeal is told of the cancel');
    }

    public function test_a_docuseal_cannot_send_the_key_or_the_box_to_another_address(): void
    {
        $asked = [];
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(function ($q) use (&$asked) {
            $asked[] = $q->url();

            return str_contains($q->url(), 'other.example') || str_contains($q->url(), '169.254.') ? Http::response("%PDF-1.4\nstolen")
                : Http::response('', 307, ['Location' => str_contains($q->url(), '/file/') ? 'http://169.254.169.254/x.pdf' : 'https://other.example/api/submissions/41']);
        });
        $seal = new \App\Services\Signing\DocuSeal(Http::baseUrl('https://docuseal.example.org/api')->withHeaders(['X-Auth-Token' => self::KEY]), 'https://docuseal.example.org/api');
        $this->assertNull($seal->read('41'));
        $this->assertSame('no_answer', $seal->problem);
        $this->assertNull($seal->file('https://docuseal.example.org/file/signed.pdf'));
        $this->assertSame(['https://docuseal.example.org/api/submissions/41', 'https://docuseal.example.org/file/signed.pdf'], $asked);
    }

    // ─── The connection ──────────────────────────────────────

    public function test_with_no_signing_program_nothing_is_sent_and_signing_in_the_app_works(): void
    {
        $id = $this->agreement();
        $this->actingAs($this->ann)->getJson('/signatures/for/resident/'.$id)->assertOk()->assertJsonPath('can_send', false)->assertJsonPath('connected', false);
        $this->postJson('/signatures', ['type' => 'resident', 'id' => $id])->assertStatus(422);
        $this->assertSame([0, []], [DB::table('signature_requests')->count(), $this->seal->calls]);
        app(ResidentAgreementService::class)->sign($id, (string) $this->ben->id);
        $this->assertSame('active', DB::table('resident_agreements')->where('id', $id)->value('status'));
        // Before the database update, a clause change works as before.
        Schema::drop('signature_request_signers');
        Schema::drop('signature_requests');
        $red = app(RedlineService::class);
        $clause = (string) DB::table('clauses')->where('subject_id', $id)->value('id');
        $done = $red->acceptForAgreement($red->propose(RedlineService::SUBJECT_RESIDENT, $id, $clause, 'edit', 'New.', null, null, (string) $this->ann->id)['redline_id']);
        $this->assertTrue($done['signatures_cleared']);
    }

    public function test_a_refused_key_a_silent_docuseal_and_a_foreign_template_send_nothing_and_free_the_document(): void
    {
        $this->connect();
        $id = $this->agreement();
        foreach (['refused', 'down'] as $mode) {
            $this->seal->mode = $mode;
            $said = $this->actingAs($this->ann)->postJson('/signatures', ['type' => 'resident', 'id' => $id])->assertStatus(422)->json('message');
            $this->assertStringNotContainsString(self::KEY, $said);
            $this->assertSame('failed', DB::table('signature_requests')->orderByDesc('created_at')->value('status'));
        }
        $this->seal->mode = 'ok';
        // A template that is not the sheet of the app is never changed.
        $this->seal->template['schema'][0]['name'] = 'my rent contract';
        $this->postJson('/signatures', ['type' => 'resident', 'id' => $id])->assertStatus(422);
        $this->assertSame([0, 0], [$this->seal->count('PUT'), $this->seal->count('POST')]);
        $this->assertSame([], Storage::disk('local')->allFiles('signatures'));
        $this->seal->template['schema'][0]['name'] = SignatureSheet::FILE;
        $this->send($this->ann, 'resident', $id);
        $this->assertCount(33 + 10, $this->seal->template['fields'] ?? []);
        $this->postJson('/signatures', ['type' => 'resident', 'id' => $id])->assertStatus(422);
        $this->assertSame(1, $this->seal->count('POST'));
    }

    public function test_a_paid_key_sends_the_whole_document_and_a_document_with_no_place_is_ended(): void
    {
        $this->connect(['plan' => 'yes', 'template_id' => null]);
        $id = $this->agreement();
        $this->seal->places = false;
        $this->actingAs($this->ann)->postJson('/signatures', ['type' => 'resident', 'id' => $id])->assertStatus(422);
        $this->assertSame(1, $this->seal->count('DELETE', '/submissions/41'));
        $this->seal->places = true;
        $r = $this->send($this->ann, 'resident', $id);
        $call = array_values(array_filter($this->seal->calls, fn ($c) => $c[1] === '/submissions/pdf'))[1][2];
        $this->assertStringStartsWith('%PDF', base64_decode($call['documents'][0]['file']));
        $this->assertArrayNotHasKey('values', $call['submitters'][0]);
        $this->assertSame('whole', $this->row($r)->way);
        // A text that holds the marks of DocuSeal does not go the whole way, and this connection has no sheet.
        $marked = $this->agreement('Read {{this}} well.');
        $this->postJson('/signatures', ['type' => 'resident', 'id' => $marked])->assertStatus(422);
    }

    // ─── The webhook and the clock ───────────────────────────

    public function test_the_webhook_needs_the_secret_and_a_repeated_call_does_nothing_twice(): void
    {
        $this->connect();
        $r = $this->send($this->ann, 'resident', $this->agreement());
        $this->app['auth']->forgetGuards();
        $call = fn (array $headers, array $body = ['event_type' => 'form.completed', 'data' => ['id' => 1, 'submission_id' => 41, 'status' => 'completed']]) => $this->postJson('/signing/webhook', $body, $headers);
        $call([])->assertForbidden();
        $secret = (string) app(SigningProgram::class)->makeWebhook();
        $this->assertStringNotContainsString($secret, (string) DB::table('instance_settings')->value('box_choices'));
        $call([SigningProgram::WEBHOOK_HEADER => 'wrong'])->assertForbidden();
        $good = [SigningProgram::WEBHOOK_HEADER => $secret];

        // The call says "completed". DocuSeal itself says that nobody signed, and that is what counts.
        $call($good)->assertNoContent();
        $this->assertSame(['open', 0], [$this->row($r)->status, DB::table('signature_request_signers')->where('status', 'signed')->count()]);
        $this->seal->sign('41', 1);
        $this->seal->sign('41', 2);
        $call($good, ['event_type' => 'submission.completed', 'data' => ['id' => 41]])->assertNoContent();
        $first = $this->row($r);
        $this->assertSame('completed', $first->status);
        $calls = count($this->seal->calls);
        $told = count($this->told);
        $call($good)->assertNoContent();
        $call($good, ['event_type' => 'submission.completed', 'data' => ['id' => 41]])->assertNoContent();
        $call($good, ['event_type' => 'form.completed', 'data' => ['submission_id' => ['x']]])->assertNoContent();
        $this->assertEquals($first, $this->row($r));
        $this->assertSame([$calls, $told], [count($this->seal->calls), count($this->told)]);
    }

    public function test_the_clock_finds_what_the_webhook_missed_and_waits_for_a_file_that_is_late(): void
    {
        $this->connect();
        $r = $this->send($this->ann, 'resident', $this->agreement());
        $this->artisan('signing:check')->assertSuccessful();
        $this->assertSame(0, $this->seal->count('GET', '/submissions'));
        $this->seal->sign('41', 1);
        $this->seal->sign('41', 2);
        $this->seal->signed = '<html>not a PDF</html>';
        $this->travel(6)->minutes();
        $this->artisan('signing:check')->assertSuccessful();
        $this->assertSame(['open', 'bad_file', null], [$this->row($r)->status, $this->row($r)->last_problem, $this->row($r)->signed_path]);
        $this->seal->signed = "%PDF-1.4\nsigned\n%%EOF";
        $this->travel(6)->minutes();
        $this->artisan('signing:check')->assertSuccessful();
        $this->assertSame(['completed', null], [$this->row($r)->status, $this->row($r)->next_check_at]);
    }

    public function test_a_signer_declines_a_party_cancels_and_an_old_request_ends(): void
    {
        $this->connect();
        $id = $this->agreement();
        $r = $this->send($this->ann, 'resident', $id);
        $this->seal->sign('41', 2, 'declined');
        $this->requests()->check($r);
        $this->assertSame('declined', $this->row($r)->status);
        $r = $this->send($this->ann, 'resident', $id);
        $this->actingAs($this->ben)->postJson("/signatures/$r/cancel")->assertOk()->assertJsonPath('request.status', 'cancelled')->assertJsonPath('request.my.link', null);
        $this->assertSame(1, $this->seal->count('DELETE', '/submissions/42'));
        $r = $this->send($this->ann, 'resident', $id);
        $this->travel(SignatureRequests::DAYS + 1)->days();
        $this->requests()->checkDue();
        $this->assertSame(['cancelled', 'too_old'], [$this->row($r)->status, $this->row($r)->closed_reason]);
    }

    // ─── The owner, the export and the paper ─────────────────

    public function test_the_owner_sets_the_sheet_and_the_webhook_and_nobody_else(): void
    {
        $this->connect();
        $this->actingAs($this->eve);
        foreach (['sheet', 'webhook'] as $act) {
            $this->postJson('/node/signing/'.$act)->assertForbidden();
        }
        $this->assertStringStartsWith('%PDF', $this->get('/signatures/sheet.pdf')->assertOk()->getContent());
        $this->actingAs($this->ann)->postJson('/node/signing/sheet')->assertOk()->assertJsonPath('tested.ok', true);
        $this->assertSame(SignatureSheet::MARK, $this->seal->template['external_id']);
        $secret = $this->postJson('/node/signing/webhook')->assertOk()->json('webhook_secret');
        $this->assertTrue(app(SigningProgram::class)->webhookKnows($secret));
        $this->assertStringNotContainsString($secret, $this->getJson('/node/signing/data')->assertOk()->getContent());
        $this->postJson('/node/signing/webhook')->assertOk();
        $this->assertFalse(app(SigningProgram::class)->webhookKnows($secret));
    }

    public function test_the_export_of_a_person_holds_the_own_documents(): void
    {
        $this->connect();
        $r = $this->send($this->ann, 'resident', $this->agreement());
        $export = app(ExportSections::class);
        $mine = $export->build('signatures', (string) $this->ben->id)['signatures/signatures.json'];
        $this->assertStringContainsString($this->row($r)->document_sha256, $mine);
        $this->assertStringNotContainsString('slug', $mine);
        $this->assertStringNotContainsString($r, $export->build('signatures', (string) $this->eve->id)['signatures/signatures.json']);
        $files = $this->requests()->export((string) $this->ben->id)['files'];
        $this->assertSame([$r.'/document.pdf'], array_column($files, 'name'));
    }

    public function test_the_places_of_the_sheet_lie_on_the_page_and_do_not_touch_each_other(): void
    {
        $sheet = SignatureSheet::arrange('page-1');
        $this->assertCount(SignatureSheet::PEOPLE, $sheet['submitters']);
        $boxes = array_map(fn ($f) => $f['areas'][0], $sheet['fields']);
        foreach ($boxes as $i => $a) {
            $this->assertTrue($a['x'] >= 0 && $a['y'] >= 0 && $a['x'] + $a['w'] <= 1 && $a['y'] + $a['h'] <= 1);
            foreach (array_slice($boxes, $i + 1) as $b) {
                $this->assertFalse($a['x'] < $b['x'] + $b['w'] && $b['x'] < $a['x'] + $a['w'] && $a['y'] < $b['y'] + $b['h'] && $b['y'] < $a['y'] + $a['h']);
            }
        }
    }

    public function test_the_paper_is_the_same_text_and_a_box_without_the_letters_says_so(): void
    {
        $papers = app(Papers::class);
        $paper = ['title' => 'Pact', 'facts' => [], 'sections' => [['heading' => null, 'body' => str_repeat("One line of the text.\n", 200)]]];
        $pdf = $papers->write($paper);
        $this->assertStringStartsWith('%PDF', $pdf);
        config(['cga.signing_paper_python' => '/not/there']);
        $this->assertStringStartsWith('%PDF', app(Papers::class)->write($paper));
        $this->expectException(\RuntimeException::class);
        app(Papers::class)->write(['title' => 'Συμφωνία', 'facts' => [], 'sections' => []]);
    }

    // ─── The pages, the assistant and the guide (lane 3) ─────

    public function test_the_page_shows_a_person_the_own_documents_only(): void
    {
        $this->get('/signatures')->assertRedirect();
        $this->connect();
        $r = $this->send($this->ann, 'resident', $this->agreement());
        $page = fn (User $u) => $this->actingAs($u)->get('/signatures')->assertOk()->viewData('page');
        $this->assertSame('Personal/Signatures', $page($this->ben)['component']);
        $this->assertSame([$r], array_column($page($this->ann)['props']['requests'], 'id'));
        $ben = $page($this->ben)['props']['requests'][0];
        $this->assertSame('https://docuseal.example.org/s/slug41x2', $ben['my']['link']);
        $this->assertStringStartsWith('/economy/resident-agreements', $ben['subject']['href']);
        $this->assertSame([], $page($this->eve)['props']['requests']);
        $this->assertContains([(string) $this->ben->id, 'A document waits for your signature', 'signature:'.$r], $this->told);
    }

    public function test_the_sender_of_a_document_picks_members_by_name_and_nobody_else_reads_the_members(): void
    {
        [$org, $version] = $this->paper();
        DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'user_id' => $this->ben->id, 'kind' => 'member', 'status' => 'active', 'applied_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->ann)->getJson("/signatures/members/$version?q=BEN")->assertOk()->assertExactJson(['people' => [['id' => (string) $this->ben->id, 'name' => 'Ben Resident']]]);
        $this->getJson("/signatures/members/$version?q=%25")->assertOk()->assertExactJson(['people' => []]);
        $this->getJson("/signatures/members/$version?q=Eve")->assertExactJson(['people' => []]);
        foreach ([$this->ben, $this->eve] as $who) {
            $this->actingAs($who)->getJson("/signatures/members/$version?q=ann")->assertForbidden();
        }
        $this->assertSame([['org_document', $version, true]], array_map(fn ($s) => [$s['type'], $s['id'], $s['people']], array_values(array_filter(app(SignatureSubjects::class)->sendable($this->ann), fn ($s) => $s['type'] === 'org_document'))));
        $this->assertSame([], app(SignatureSubjects::class)->sendable($this->eve));
    }

    public function test_the_page_of_an_organization_offers_signatures_only_with_a_signing_program(): void
    {
        [$org] = $this->paper();
        $this->assertFalse($this->requests()->offered($this->ann, $org));
        $this->connect();
        $this->assertTrue($this->requests()->offered($this->ann, $org));
    }

    public function test_the_assistant_sends_and_confirms_one_named_document_and_says_no_link(): void
    {
        $tools = app(SignatureTools::class);
        $ann = (string) $this->ann->id;
        $ben = (string) $this->ben->id;
        $this->assertSame('You have no document to send for signature.', $tools->missing((string) $this->eve->id, 'sgr_send', ['document' => 'Trade pact']));
        $this->connect();
        $id = $this->agreement();
        $args = $tools->prepared($ann, 'sgr_send', ['text' => 'Send the trade pact for signature']);
        $this->assertSame(['document' => 'Trade pact'], $args);
        $this->assertNull($tools->missing($ann, 'sgr_send', $args));
        $this->assertStringContainsString('Trade pact', (string) $tools->missing($ann, 'sgr_send', ['document' => 'Another paper']));
        $this->assertStringContainsString('out for signature', $tools->run($ann, 'sgr_send', $args)['text']);
        $r = (string) DB::table('signature_requests')->where('subject_id', $id)->value('id');

        $said = $tools->run($ben, 'sgr_list', []);
        $this->assertStringContainsString('"Trade pact" waits for your signature.', $said['text']);
        $this->assertStringNotContainsString('slug41', json_encode($said));
        $this->assertSame('No document waits for a signature.', $tools->run((string) $this->eve->id, 'sgr_list', [])['text']);
        $this->assertSame('No signature waits for your confirmation.', $tools->missing($ben, 'sgr_confirm', $args));
        $this->seal->sign('41', 2);
        $this->requests()->check($r);
        $this->assertNull($tools->missing($ben, 'sgr_confirm', $args));
        $tools->run($ben, 'sgr_confirm', $args);
        $this->assertSame('active', DB::table('resident_agreements')->where('id', $id)->value('status'));
        $this->assertNotNull($tools->missing((string) $this->eve->id, 'sgr_cancel', $args));
        $this->assertStringContainsString('cancelled', $tools->run($ann, 'sgr_cancel', $args)['text']);
        $this->assertSame('cancelled', $this->row($r)->status);
    }

    public function test_the_assistant_asks_who_signs_a_document_of_an_organization(): void
    {
        $this->connect();
        [$org, $version] = $this->paper();
        foreach ([$this->ben, $this->person('Ben Resident Junior')] as $u) {
            DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'user_id' => $u->id, 'kind' => 'member', 'status' => 'active', 'applied_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }
        $tools = app(SignatureTools::class);
        $title = app(SignatureSubjects::class)->find('org_document', $version)['title'];
        $ask = fn (string $people) => $tools->missing((string) $this->ann->id, 'sgr_send', ['document' => $title, 'people' => $people]);
        $this->assertStringContainsString('Who signs it?', (string) $ask(''));
        $this->assertStringContainsString('Eve Outsider', (string) $ask('Eve Outsider'));
        $this->assertStringContainsString('More than one member', (string) $ask('Ben'));
        $this->assertNull($ask('Ben Resident, Ann Resident'), 'a full name fits one person');
        $tools->run((string) $this->ann->id, 'sgr_send', ['document' => $title, 'people' => 'Ben Resident']);
        $this->assertSame([(string) $this->ben->id], DB::table('signature_request_signers')->pluck('user_id')->map(fn ($v) => (string) $v)->all());
    }

    public function test_the_guide_goes_from_the_waiting_document_to_the_confirmation_and_holds_no_link(): void
    {
        $this->connect();
        $id = $this->agreement();
        $guide = app(SignDocumentGuide::class);
        $as = fn (User $u, string $service, array $p = []) => $guide->run($service, FlowHolder::person($u), $p);
        $this->assertSame([[$id, 'resident']], array_map(fn ($i) => [$i['id'], $i['keep']['type']], $as($this->ann, 'paper.sendable')['items']));
        $this->assertSame('accepted', $as($this->ann, 'paper.send', ['document' => $id, 'type' => 'resident'])['status']);
        $wait = $as($this->ben, 'paper.waiting');
        $r = $wait['items'][0]['id'];
        $this->assertSame(['refused', 'refused'], [$as($this->ben, 'paper.look', ['document' => $r])['status'], $as($this->eve, 'paper.look', ['document' => $r])['status']]);
        $one = $as($this->ben, 'paper.one', ['answers' => ['pick' => ['id' => $r]]]);
        $this->assertSame('/signatures', $one['link']['href']);
        $this->assertStringNotContainsString('slug41', json_encode([$wait, $one, $as($this->ben, 'paper.kept')]));
        $this->seal->sign('41', 2);
        $this->assertSame('accepted', $as($this->ben, 'paper.look', ['document' => $r])['status']);
        $this->assertSame('accepted', $as($this->ben, 'paper.confirm', ['document' => $r])['status']);
        $this->assertSame('active', DB::table('resident_agreements')->where('id', $id)->value('status'));
        $this->assertSame([['key' => 'sd_gone']], $as($this->eve, 'paper.one', ['answers' => ['pick' => ['id' => $r]]])['lines']);
        $words = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_flow_org.json')), true);
        foreach (SignDocumentGuide::KEYS as $key) {
            $this->assertArrayHasKey($key, $words);
        }
    }

    public function test_the_backups_hold_the_request_and_its_files(): void
    {
        $this->assertSame(['through', 'signature_request_signers', 'request_id'], app(PeopleBackup::class)->parentTables()['signature_requests']);
        $this->assertContains(str_replace('\\', '/', (string) config('filesystems.disks.local.root')), app(FilesBackup::class)->stores());
    }

    // ─── Helpers ─────────────────────────────────────────────

    /** @return array{0: string, 1: string} The organization of Ann with one document: the organization and the version. */
    private function paper(): array
    {
        [$org] = $this->contract();
        [$package, $version] = [(string) Str::uuid(), (string) Str::uuid()];
        DB::table('org_document_packages')->insert(['id' => $package, 'organization_id' => $org, 'key' => 'house', 'name' => 'House rules', 'kind' => 'other', 'status' => 'active']);
        DB::table('org_document_package_versions')->insert(['id' => $version, 'package_id' => $package, 'version_no' => 1, 'content' => 'Shut the door.', 'created_at' => now()]);

        return [$org, $version];
    }

    private function requests(): SignatureRequests
    {
        return app(SignatureRequests::class);
    }

    private function row(string $id): object
    {
        return DB::table('signature_requests')->where('id', $id)->first();
    }

    private function send(User $by, string $type, string $id): string
    {
        return (string) $this->actingAs($by)->postJson('/signatures', ['type' => $type, 'id' => $id])->assertCreated()->json('request.id');
    }

    /** Ann is the owner of the box and connects a DocuSeal of another computer. It serves the box. */
    private function connect(array $config = []): void
    {
        DB::table('users')->where('id', $this->ann->id)->update(['is_operator' => true]);
        $this->ann->refresh();
        $this->actingAs($this->ann)->putJson('/connections/services/docuseal', ['config' => array_filter($config + ['base_url' => 'http://192.168.1.60:3000/api', 'template_id' => '7']), 'secret_value' => self::KEY])->assertNoContent();
        $this->postJson('/node/signing/test')->assertOk()->assertJsonPath('tested.ok', true);
        $this->seal->calls = [];
    }

    private function agreement(string $terms = 'We trade fairly.'): string
    {
        return app(ResidentAgreementService::class)->create('Trade pact', $terms, (string) $this->ann->id, [(string) $this->ben->id])['agreement_id'];
    }

    /** @return array{0: string, 1: string} Ann is the agent. Ben offered to sign, so his signature stands. */
    private function contract(): array
    {
        [$org, $contract] = [(string) Str::uuid(), (string) Str::uuid()];
        DB::table('organizations')->insert(['id' => $org, 'jurisdiction_id' => (string) Str::uuid(), 'type' => 'business', 'name' => 'Riverside Bakery', 'slug' => 'riverside-bakery', 'agent_user_id' => $this->ann->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('org_contracts')->insert(['id' => $contract, 'organization_id' => $org, 'counterparty_type' => 'users', 'counterparty_id' => $this->ben->id, 'kind' => 'commercial', 'terms' => 'Bread each day.',
            'signed_by_counterparty_at' => now(), 'status' => 'offered', 'created_at' => now(), 'updated_at' => now()]);

        return [$org, $contract];
    }
}
