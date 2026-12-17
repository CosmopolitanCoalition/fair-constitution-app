<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Lane learn-text (W-0708, W-0520). The Learn text of the personal, settings, household, node
 * and device pages (resources/js/registry/pageLearn.js) and the set-up guides of the assistant
 * (resources/js/lib/assistantSetup.js, docs/guides/assistant/). This test reads those files as
 * text and checks that every page row is in the page registry, that every text key exists in the
 * English catalogue as plain text, and that the Learn page serves a guide address.
 * tests/js/learnCoverage.test.mjs holds the deeper checks on the JavaScript side.
 * Runs on the sqlite fixture connection with minimal hand-made tables.
 */
class LearnTextTest extends TestCase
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
        // The page shell reads the build manifest. A test box may have no build.
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function source(string $rel): string
    {
        return (string) file_get_contents(base_path($rel));
    }

    /** @return array<string, string> the English catalogue of c_personal */
    private function catalogue(): array
    {
        $catalogue = json_decode($this->source('resources/js/i18n/locales/en/c_personal.json'), true);
        $this->assertIsArray($catalogue);

        return $catalogue;
    }

    /** @return list<array{id: string, steps: int}> the rows of registry/pageLearn.js */
    private function rows(): array
    {
        preg_match_all("/^    '([a-z0-9-]+)': \\{ controls: \\[([^\\]]*)\\]/m", $this->source('resources/js/registry/pageLearn.js'), $m, PREG_SET_ORDER);
        $rows = [];
        foreach ($m as $row) {
            $rows[] = ['id' => $row[1], 'steps' => preg_match_all("/'[^']+'/", $row[2])];
        }

        return $rows;
    }

    /** @return list<array{id: string, slug: string, doc: string, parts: array<string, int>}> the guides of lib/assistantSetup.js */
    private function guides(): array
    {
        preg_match_all("/\\{ id: '([a-z]+)', slug: '([a-z-]+)', need: (\\d+), steps: (\\d+), check: (\\d+), may: (\\d+), maynot: (\\d+),([^\\n]*)/", $this->source('resources/js/lib/assistantSetup.js'), $m, PREG_SET_ORDER);
        $guides = [];
        foreach ($m as $g) {
            // A guide may name its own document (doc: '...'); the assistant guides live in docs/guides/assistant.
            $doc = preg_match("/doc: '([^']+)'/", $g[8], $d) === 1 ? $d[1] : "docs/guides/assistant/{$g[1]}.md";
            $guides[] = ['id' => $g[1], 'slug' => $g[2], 'doc' => $doc, 'parts' => ['need' => (int) $g[3], 'steps' => (int) $g[4], 'check' => (int) $g[5], 'may' => (int) $g[6], 'maynot' => (int) $g[7]]];
        }

        return $guides;
    }

    private function assertPlainText(array $catalogue, string $key): void
    {
        $this->assertArrayHasKey($key, $catalogue, "Missing key c_personal.{$key}.");
        $value = (string) $catalogue[$key];
        $this->assertNotSame('', trim($value), "Empty key c_personal.{$key}.");
        $this->assertDoesNotMatchRegularExpression('/[\x{2014}\x{2013}]/u', $value, "Dash in c_personal.{$key}.");
        $this->assertDoesNotMatchRegularExpression('/[@|{}]/', $value, "Code character in c_personal.{$key}.");
    }

    public function test_the_learn_page_serves_a_set_up_guide_address(): void
    {
        $this->get('/learn?guide=assistant-speaker')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Learn/LearnHome')->has('tracks'));
    }

    public function test_the_learn_page_serves_the_docker_guide_address(): void
    {
        $this->get('/learn?guide=docker')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Learn/LearnHome')->has('tracks'));
    }

    public function test_every_learn_row_is_a_registry_page_with_an_address(): void
    {
        $registry = $this->source('resources/js/registry/surfaces.js');
        $rows = $this->rows();
        $this->assertGreaterThanOrEqual(80, count($rows));
        foreach (['workspace-calendar', 'household', 'node-home', 'settings-sharing', 'device-settings'] as $named) {
            $this->assertContains($named, array_column($rows, 'id'), "No Learn text for {$named}.");
        }
        foreach ($rows as $row) {
            $found = preg_match("/\\{ id: '".preg_quote($row['id'], '/')."',[^\\n]*href: '(\\/[^']*)'/", $registry);
            $this->assertSame(1, $found, "Learn row {$row['id']} has no registry row with an address.");
            $this->assertGreaterThanOrEqual(1, $row['steps']);
            $this->assertLessThanOrEqual(3, $row['steps']);
        }
    }

    public function test_every_learn_key_exists_as_plain_text(): void
    {
        $catalogue = $this->catalogue();
        foreach ($this->rows() as $row) {
            $base = 'lrn_'.str_replace('-', '_', $row['id']);
            $this->assertPlainText($catalogue, $base.'_learn');
            $this->assertPlainText($catalogue, $base.'_not');
            for ($n = 1; $n <= $row['steps']; $n++) {
                $this->assertPlainText($catalogue, "{$base}_s{$n}_do");
                $this->assertPlainText($catalogue, "{$base}_s{$n}_detail");
            }
        }
        foreach (['lrn_not_title', 'lrn_go_title', 'lrn_g_need', 'lrn_g_steps', 'lrn_g_check', 'lrn_g_may', 'lrn_g_maynot', 'lrn_g_uses', 'lrn_g_commands', 'lrn_g_back', 'lrn_g_list', 'lrn_g_open'] as $key) {
            $this->assertPlainText($catalogue, $key);
        }
    }

    public function test_each_assistant_surface_has_a_guide_and_a_document(): void
    {
        $catalogue = $this->catalogue();
        $guides = $this->guides();
        $this->assertSame(['app', 'tv', 'speaker', 'phone', 'docker'], array_column($guides, 'id'));
        // W-0770: the Docker guide opens at /learn?guide=docker and its document is pinned too.
        $this->assertSame('docker', $guides[4]['slug']);
        $this->assertSame('docs/guides/setup/docker.md', $guides[4]['doc']);
        foreach ($guides as $guide) {
            $this->assertPlainText($catalogue, "lrn_g_{$guide['id']}_title");
            $this->assertPlainText($catalogue, "lrn_g_{$guide['id']}_intro");
            $doc = $this->source($guide['doc']);
            $this->assertStringContainsString((string) $catalogue["lrn_g_{$guide['id']}_title"], $doc);
            foreach ($guide['parts'] as $part => $count) {
                $this->assertGreaterThanOrEqual(2, $count, "Guide {$guide['id']} part {$part} is too short.");
                for ($n = 1; $n <= $count; $n++) {
                    $key = "lrn_g_{$guide['id']}_{$part}_{$n}";
                    $this->assertPlainText($catalogue, $key);
                    $this->assertStringContainsString((string) $catalogue[$key], $doc, "{$guide['doc']} lacks {$key}.");
                }
            }
        }
    }
}
