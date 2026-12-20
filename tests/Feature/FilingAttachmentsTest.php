<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Judiciary\FilingAttachments;
use App\Services\RoleService;
use App\Support\DemoMode;
use App\Support\InstanceClass;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\CivicFlowFixture;
use Tests\TestCase;

/**
 * Work row W-0936: an advocate attaches a file or a camera photo to evidence (F-ADV-003) or to a
 * brief (F-ADV-004). The file is stored with the filing and shown on the docket.
 *
 *   - in demo mode (a scale_demo box with session capture on) an advocate files evidence with a
 *     photo: the filing and the file are real writes, the record of the act names the demo session
 *     and keeps the name, kind, size and SHA-256 of the file, the docket of the case shows the file
 *     and the file opens. When the row leaves with the demo session the docket shows it no more
 *     and the purge removes the file from the disk;
 *   - a brief takes a PDF; a motion takes no file; a page of HTML is refused; a filing that is
 *     refused leaves no file on the disk;
 *   - the most bytes of one file come from the setting of the box.
 *
 * Runs on the sqlite fixture connection (Flows/Concerns/CivicFlowFixture) through the real engine
 * and the real routes. The row capture trigger and the void of a demo session are PostgreSQL
 * only (DemoSessionService::installCapture); here the void is the deleted_at stamp it writes.
 */
class FilingAttachmentsTest extends TestCase
{
    use CivicFlowFixture;

    /** A PNG picture of one dot: what the camera field of a phone sends, in small. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private string $place;

    private string $court;

    private string $case;

    private User $bea;

    private User $cal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCivic(['cases', 'case_parties', 'case_filings', 'panels', 'panel_judges', 'verdicts']);
        DB::statement('DROP TABLE IF EXISTS case_filing_attachments');
        // The table of the demo sessions (its own migration also installs the PostgreSQL trigger, so the columns stand here).
        Schema::dropIfExists('demo_sessions');
        Schema::create('demo_sessions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('session_id', 255);
            $t->uuid('user_id')->nullable();
            $t->timestampTz('started_at');
            $t->timestampTz('last_seen_at');
            $t->timestampTz('void_started_at')->nullable();
            $t->timestampTz('voided_at')->nullable();
        });
        (require base_path('database/migrations/2027_01_27_110000_create_case_filing_attachments_table.php'))->up();
        Storage::fake('local');

        $this->place = (string) Str::uuid();
        $this->court = (string) Str::uuid();
        $this->case = (string) Str::uuid();
        $this->bea = $this->person('Bea');
        $this->cal = $this->person('Cal');
        $advocates = [];
        DB::table('jurisdictions')->insert(['id' => $this->place, 'name' => 'Riverton', 'slug' => 'riverton', 'adm_level' => 4]);
        DB::table('judiciaries')->insert(['id' => $this->court, 'jurisdiction_id' => $this->place, 'court_name' => 'Riverton Court', 'type' => 'appointed', 'status' => 'appointed']);
        foreach (['bea' => $this->bea, 'cal' => $this->cal] as $name => $person) {
            $advocates[$name] = (string) Str::uuid();
            DB::table('advocates')->insert(['id' => $advocates[$name], 'user_id' => $person->id, 'judiciary_id' => $this->court,
                'jurisdiction_id' => $this->place, 'status' => 'registered', 'registered_at' => now()]);
        }
        // Bea is the advocate the case names: she is joined to it. Cal is registered with the court and is not joined.
        DB::table('cases')->insert(['id' => $this->case, 'docket_no' => 'case-2027-001', 'judiciary_id' => $this->court, 'jurisdiction_id' => $this->place,
            'kind' => 'civil', 'title' => 'Hale v. Orchard', 'filed_via_form' => 'F-ADV-001', 'status' => 'paneled', 'advocate_id' => $advocates['bea']]);
        app(RoleService::class)->flush();
    }

    protected function tearDown(): void
    {
        InstanceClass::override(null);
        DB::statement('DROP TABLE IF EXISTS case_filing_attachments');
        Schema::dropIfExists('demo_sessions');
        $this->dropCivic();
        parent::tearDown();
    }

    /** This box is a demo box: every act of a signed-in person belongs to a demo session. */
    private function demoBox(): void
    {
        InstanceClass::override(InstanceClass::SCALE_DEMO);
        config(['cga.demo_session_capture' => true]);
        // PostgreSQL marks the transaction with the demo session (set_config). sqlite has no such function.
        DB::connection()->getPdo()->sqliteCreateFunction('set_config', fn ($name, $value, $local) => $value, 3);
        $this->assertTrue(DemoMode::active());
    }

    private function photo(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('IMG_0042.png', (string) base64_decode(self::PNG));
    }

    private function send(User $who, string $form, ?UploadedFile $file, string $title = 'Exhibit A')
    {
        return $this->actingAs($who)->from('/judiciary/advocate')->post('/cases/'.$this->case.'/filings',
            array_filter(['form_id' => $form, 'title' => $title, 'body' => 'What the court is asked to read.', 'attachment' => $file]));
    }

    /** @return list<string> every file on the private disk */
    private function onDisk(): array
    {
        return Storage::disk('local')->allFiles('case-filings');
    }

    public function test_in_demo_mode_an_advocate_files_evidence_with_a_photo_and_the_docket_shows_it(): void
    {
        $this->demoBox();
        $photo = $this->photo();
        $bytes = (string) base64_decode(self::PNG);

        $sent = $this->send($this->bea, 'F-ADV-003', $photo);
        $sent->assertRedirect('/judiciary/advocate');
        $sent->assertSessionHasNoErrors();
        $this->assertStringContainsString('with its file', (string) session('status'), $this->told([]));

        // The filing and its file are real writes.
        $filing = DB::table('case_filings')->where('case_id', $this->case)->where('filing_form', 'F-ADV-003')->first();
        $this->assertNotNull($filing, $this->told([]));
        $this->assertSame('evidence', $filing->filing_kind);
        $row = DB::table('case_filing_attachments')->where('filing_id', $filing->id)->first();
        $this->assertNotNull($row);
        $this->assertSame([$this->case, 'IMG_0042.png', 'image/png', strlen($bytes), hash('sha256', $bytes), (string) $this->bea->id],
            [$row->case_id, $row->name, $row->mime, (int) $row->bytes, $row->sha256, $row->uploaded_by_user_id]);
        $this->assertSame('case-filings/'.$this->case.'/'.$row->id.'.png', $row->path, 'the file is stored under its case');
        $this->assertSame([$row->path], $this->onDisk(), 'one file, and no waiting file is left');
        $this->assertSame($bytes, Storage::disk('local')->get($row->path));

        // The act belongs to a demo session, and its record keeps the figures of the file (never the place on the disk).
        $demo = DB::table('demo_sessions')->where('user_id', $this->bea->id)->first();
        $this->assertNotNull($demo, 'a demo session opened for the advocate');
        $record = json_decode((string) DB::table('audit_log')->where('ref', 'F-ADV-003')->orderByDesc('seq')->value('payload'), true)
            ?? json_decode((string) DB::table('audit_log')->orderByDesc('seq')->value('payload'), true);
        $found = $this->dig($record, '_demo');
        $this->assertSame((string) $demo->id, $found['session'] ?? null, json_encode($record));
        $kept = $this->dig($record, 'attachment');
        $this->assertEquals(['id' => (string) $row->id, 'name' => 'IMG_0042.png', 'mime' => 'image/png', 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)], $kept);
        $this->assertStringNotContainsString('case-filings/', json_encode($record));

        // The docket of the case shows the file. Any person reads it, signed in or not.
        $docket = app(FilingAttachments::class)->forFilings($this->case, [(string) $filing->id]);
        $href = '/cases/'.$this->case.'/attachments/'.$row->id;
        $this->assertSame([['id' => (string) $row->id, 'name' => 'IMG_0042.png', 'mime' => 'image/png', 'bytes' => strlen($bytes), 'image' => true, 'href' => $href]], $docket[(string) $filing->id]);
        $rows = (new \ReflectionMethod(\App\Http\Controllers\Judiciary\CaseController::class, 'filingRows'))
            ->invoke(app(\App\Http\Controllers\Judiciary\CaseController::class), \App\Models\CourtCase::query()->findOrFail($this->case), 'evidence');
        $this->assertSame('Exhibit A', $rows[0]['title']);
        $this->assertSame($href, $rows[0]['attachments'][0]['href'], 'the evidence row of the case page carries the file');
        $this->app['auth']->forgetGuards();
        $shown = $this->get($href);
        $shown->assertOk();
        $shown->assertHeader('Content-Type', 'image/png');
        $shown->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('inline', (string) $shown->headers->get('Content-Disposition'));
        $this->assertSame($bytes, $shown->streamedContent());
        // A file of another case is not found under this address.
        $this->get('/cases/'.Str::uuid().'/attachments/'.$row->id)->assertNotFound();

        // The row leaves with the demo session (the stamp the void writes). The docket shows it no more; the purge removes the file.
        DB::table('case_filing_attachments')->where('id', $row->id)->update(['deleted_at' => now()]);
        $this->assertSame([], app(FilingAttachments::class)->forFilings($this->case, [(string) $filing->id]));
        $this->get($href)->assertNotFound();
        $this->artisan('cases:purge-attachments')->assertExitCode(0);
        $this->assertSame([], $this->onDisk());
        $this->assertNotNull(DB::table('case_filing_attachments')->where('id', $row->id)->value('purged_at'));
        $this->artisan('cases:purge-attachments')->assertExitCode(0); // a second run finds nothing
    }

    public function test_a_brief_takes_a_pdf_a_motion_takes_no_file_and_a_refused_filing_leaves_no_file(): void
    {
        $pdf = UploadedFile::fake()->createWithContent('argument.pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n");
        $this->send($this->bea, 'F-ADV-004', $pdf, 'Brief for the plaintiff')->assertSessionHasNoErrors();
        $brief = DB::table('case_filing_attachments')->first();
        $this->assertNotNull($brief, $this->told([]));
        $this->assertSame(['application/pdf', 'argument.pdf'], [$brief->mime, $brief->name]);
        $this->assertSame('brief', DB::table('case_filings')->where('id', $brief->filing_id)->value('filing_kind'));
        $got = $this->get('/cases/'.$this->case.'/attachments/'.$brief->id);
        $got->assertOk()->assertHeader('Content-Type', 'application/pdf');
        // No demo box: the record carries no demo mark.
        $this->assertStringNotContainsString('_demo', (string) DB::table('audit_log')->orderByDesc('seq')->value('payload'));

        // A filing with no file is as before.
        $this->send($this->bea, 'F-ADV-003', null, 'Exhibit with words only')->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('case_filing_attachments')->count());
        $this->assertSame(2, DB::table('case_filings')->count());

        // A motion takes no file: nothing is filed and nothing is stored.
        $this->send($this->bea, 'F-ADV-002', $this->photo(), 'A motion')->assertSessionHasErrors('attachment');
        // A page of HTML with a picture name: the kind is read from the bytes, and it is refused.
        $page = UploadedFile::fake()->createWithContent('photo.png', '<!DOCTYPE html><html><body><script>alert(1)</script></body></html>');
        $this->send($this->bea, 'F-ADV-003', $page)->assertSessionHasErrors('attachment');
        // An empty file is refused.
        $this->send($this->bea, 'F-ADV-003', UploadedFile::fake()->createWithContent('empty.png', ''))->assertSessionHasErrors('attachment');
        // Cal is not joined to the case: the engine refuses the filing, and the file that waited is removed.
        $this->send($this->cal, 'F-ADV-003', $this->photo());
        $this->assertSame(0, DB::table('case_filings')->where('filed_by_user_id', $this->cal->id)->count());

        $this->assertSame(2, DB::table('case_filings')->count());
        $this->assertSame(1, DB::table('case_filing_attachments')->count());
        $this->assertSame([$brief->path], $this->onDisk(), 'only the PDF of the brief is on the disk');

        // A waiting file a lost connection left is removed by the purge after one hour.
        Storage::disk('local')->put('case-filings/held/lost.png', 'x');
        $this->assertSame(['files' => 0, 'held' => 0], app(FilingAttachments::class)->purge());
        touch(Storage::disk('local')->path('case-filings/held/lost.png'), time() - 7200);
        $this->assertSame(['files' => 0, 'held' => 1], app(FilingAttachments::class)->purge());
    }

    public function test_the_most_bytes_of_one_file_come_from_the_box(): void
    {
        $files = app(FilingAttachments::class);
        $php = min(array_filter([$this->ini('upload_max_filesize'), $this->ini('post_max_size')]) ?: [PHP_INT_MAX]);
        config(['cga.filing_attachment_max_mb' => null]);
        $this->assertSame(min(25 * 1048576, $php), $files->maxBytes());
        config(['cga.filing_attachment_max_mb' => 1]);
        $this->assertSame(min(1048576, $php), $files->maxBytes());

        // A file over the limit is refused before the form is filed.
        $large = UploadedFile::fake()->createWithContent('large.png', base64_decode(self::PNG).str_repeat("\0", $files->maxBytes()));
        $this->send($this->bea, 'F-ADV-003', $large)->assertSessionHasErrors('attachment');
        $this->assertSame(0, DB::table('case_filings')->count());
        $this->assertSame([], $this->onDisk());
    }

    private function ini(string $key): int
    {
        $value = trim((string) ini_get($key));
        if ($value === '' || (int) $value <= 0) {
            return 0;
        }

        return (int) $value * (['k' => 1024, 'm' => 1048576, 'g' => 1073741824][strtolower(substr($value, -1))] ?? 1);
    }

    /** The first value under a key, at any depth of a record. */
    private function dig(mixed $record, string $key): mixed
    {
        if (! is_array($record)) {
            return null;
        }
        if (array_key_exists($key, $record)) {
            return $record[$key];
        }
        foreach ($record as $value) {
            if (($found = $this->dig($value, $key)) !== null) {
                return $found;
            }
        }

        return null;
    }
}
