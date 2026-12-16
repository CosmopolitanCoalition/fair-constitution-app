<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * W-0616 - the guide for a new node owner. The guide opens on the Learn page at
 * /learn?guide=new-owner. Its steps, pages and text keys are in resources/js/lib/ownerGuide.js.
 * This test reads that file as text and checks that every page it names has a registry row
 * with an address, and that every text key exists in the English catalogue.
 * tests/js/ownerGuide.test.mjs holds the same checks on the JavaScript side.
 * Runs on the sqlite fixture connection with minimal hand-made tables.
 */
class OwnerGuideTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('users');
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        // The Learn page lists the live tracks. These are the columns it reads.
        Schema::dropIfExists('education_modules');
        Schema::dropIfExists('education_tracks');
        Schema::create('education_tracks', function ($t) {
            $t->uuid('id')->primary();
            $t->string('key', 64);
            $t->string('title', 160);
            $t->string('status', 16)->default('live');
            $t->unsignedSmallInteger('ordering')->default(0);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('education_modules', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('track_id');
            $t->string('key', 64);
            $t->string('title', 160);
            $t->string('surface_id')->nullable();
            $t->unsignedSmallInteger('minutes')->nullable();
            $t->string('status', 16)->default('live');
            $t->unsignedSmallInteger('ordering')->default(0);
            $t->timestamps();
            $t->softDeletes();
        });
        // A box with no application key still runs these tests: the session cookie needs one.
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
        // The page shell reads the build manifest. A test box may have no build.
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function source(string $rel): string
    {
        return (string) file_get_contents(base_path($rel));
    }

    /** The step rows of the guide: id, number of lines, pages, and whether it has a note. */
    private function steps(): array
    {
        $js = $this->source('resources/js/lib/ownerGuide.js');
        preg_match_all("/\\{ id: '([a-z]+)', lines: (\\d+), pages: \\[([^\\]]*)\\]([^}]*)\\}/", $js, $rows, PREG_SET_ORDER);
        $steps = [];
        foreach ($rows as $row) {
            preg_match_all("/'([a-z0-9-]+)'/", $row[3], $pages);
            $steps[] = ['id' => $row[1], 'lines' => (int) $row[2], 'pages' => $pages[1], 'note' => str_contains($row[4], 'note: true')];
        }

        return $steps;
    }

    public function test_the_learn_page_serves_the_guide_address_to_a_guest(): void
    {
        $this->get('/learn?guide=new-owner')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Learn/LearnHome')->has('tracks'));
    }

    public function test_the_guide_has_the_eight_steps_in_order(): void
    {
        $this->assertSame(
            ['need', 'install', 'signin', 'name', 'outside', 'connect', 'household', 'help'],
            array_column($this->steps(), 'id'),
        );
    }

    public function test_every_page_the_guide_links_to_has_a_registry_row_with_an_address(): void
    {
        $registry = $this->source('resources/js/registry/surfaces.js');
        foreach ($this->steps() as $step) {
            $this->assertNotEmpty($step['pages'], "Step {$step['id']} names no page.");
            foreach ($step['pages'] as $id) {
                $found = preg_match("/\\{ id: '".preg_quote($id, '/')."',[^\\n]*href: '(\\/[^']*)'/", $registry, $m);
                $this->assertSame(1, $found, "Page {$id} of step {$step['id']} has no registry row with an address.");
            }
        }
        // The guide address itself is the Learn page row.
        $this->assertMatchesRegularExpression("/\\{ id: 'learn',[^\\n]*href: '\\/learn'/", $registry);
        $this->assertStringContainsString("OWNER_GUIDE_HREF = '/learn?guide=' + OWNER_GUIDE_SLUG", $this->source('resources/js/lib/ownerGuide.js'));
    }

    public function test_every_text_key_of_the_guide_exists_in_the_english_catalogue(): void
    {
        $catalogue = json_decode($this->source('resources/js/i18n/locales/en/c_personal.json'), true);
        $this->assertIsArray($catalogue);

        $keys = [];
        foreach ($this->steps() as $step) {
            $keys[] = "ogd_{$step['id']}_title";
            for ($i = 1; $i <= $step['lines']; $i++) {
                $keys[] = "ogd_{$step['id']}_{$i}";
            }
            if ($step['note']) {
                $keys[] = "ogd_{$step['id']}_note";
            }
        }
        preg_match('/OWNER_GUIDE_PAGE_KEYS = \[([^\]]*)\]/', $this->source('resources/js/lib/ownerGuide.js'), $block);
        preg_match_all("/'(ogd_[a-z_]+)'/", $block[1] ?? '', $pageKeys);
        $this->assertNotEmpty($pageKeys[1]);
        $keys = array_merge($keys, $pageKeys[1]);

        foreach ($keys as $key) {
            $this->assertArrayHasKey($key, $catalogue, "Missing key c_personal.{$key}.");
            $this->assertNotSame('', trim((string) $catalogue[$key]), "Empty key c_personal.{$key}.");
        }
    }

    public function test_the_first_run_page_links_to_the_guide(): void
    {
        $this->assertStringContainsString(':href="OWNER_GUIDE_HREF"', $this->source('resources/js/Pages/Setup/PersonalFirstRun.vue'));
        $this->assertStringContainsString('<OwnerGuide />', $this->source('resources/js/Pages/Learn/LearnHome.vue'));
    }
}
