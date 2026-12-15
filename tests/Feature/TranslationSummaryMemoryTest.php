<?php

namespace Tests\Feature;

use App\Services\TranslationReviewService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * PIN (2027-01-09, the /system/translations 500): the board's matrix counts
 * every language without holding every language's catalogue in memory. Each
 * language is read one namespace file at a time and released; only English
 * stays. The row is cached by the files' modification times and sizes and the
 * language's verdicts, so a changed file gives a new row.
 *
 * A small fake catalogue set under a temporary folder stands in for the 76
 * real languages. Runs on the sqlite fixture connection only.
 */
class TranslationSummaryMemoryTest extends TestCase
{
    private const LANGUAGES = 24;

    private const NAMESPACES = ['c_shell', 'chrome', 'civic', 'economy'];

    private const KEYS = 1200;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame('sqlite', DB::connection()->getDriverName());

        Schema::dropIfExists('translation_verifications');
        Schema::create('translation_verifications', function ($t) {
            $t->uuid('id')->primary();
            $t->string('locale');
            $t->string('namespace');
            $t->string('message_key');
            $t->uuid('verified_by');
            $t->string('source_hash');
            $t->string('verdict');
            $t->text('machine_text')->nullable();
            $t->text('verified_text')->nullable();
            $t->text('note')->nullable();
            $t->timestamp('verified_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        $this->root = sys_get_temp_dir().'/cga-i18n-'.Str::random(8);
        $this->writeLanguage('en', self::KEYS);
        for ($i = 1; $i <= self::LANGUAGES; $i++) {
            // Each language carries a different share of the strings.
            $this->writeLanguage($this->code($i), (int) (self::KEYS * $i / self::LANGUAGES));
        }
        File::ensureDirectoryExists($this->root.'/resources/js/i18n/glossary');
        file_put_contents($this->root.'/resources/js/i18n/glossary/term-base.json', json_encode([
            'quorum' => ['translations' => [$this->code(1) => 'quorum-x']],
        ]));
        Cache::flush();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_the_matrix_counts_every_language_inside_a_small_memory_budget(): void
    {
        $codes = array_map(fn (int $i) => $this->code($i), range(1, self::LANGUAGES));
        $service = new TranslationReviewService($this->root);

        // The memory one language costs when its catalogue and meta are both held.
        $before = memory_get_usage();
        $held = [];
        foreach (['locales', 'meta'] as $kind) {
            foreach (self::NAMESPACES as $ns) {
                $held[$kind][$ns] = json_decode((string) file_get_contents($this->root."/resources/js/i18n/{$kind}/".$this->code(self::LANGUAGES)."/{$ns}.json"), true);
            }
        }
        $oneLanguage = memory_get_usage() - $before;
        unset($held);
        $this->assertGreaterThan(0, $oneLanguage);

        memory_reset_peak_usage();
        $base = memory_get_usage();
        $rows = $service->matrix($codes);
        $peak = memory_get_peak_usage() - $base;

        // English (catalogue + meta) stays, one other language at a time is read.
        // Holding all of them would cost about LANGUAGES times one language.
        $this->assertLessThan($oneLanguage * 6, $peak, sprintf(
            'the matrix held %d bytes; one language is %d bytes; all %d would be about %d',
            $peak, $oneLanguage, self::LANGUAGES, $oneLanguage * self::LANGUAGES,
        ));

        $this->assertCount(self::LANGUAGES, $rows);
        $last = $rows[self::LANGUAGES - 1];
        $this->assertSame($this->code(self::LANGUAGES), $last['code']);
        $total = self::KEYS * 2;   // two ui namespaces: c_shell and chrome
        $this->assertSame($total, $last['cells']['ui']['total']);
        $this->assertSame($total, $last['cells']['ui']['carried']);
        $this->assertSame(100, $last['cells']['ui']['pct']);
        $this->assertSame((int) (self::KEYS * 1 / self::LANGUAGES) * 2, $rows[0]['cells']['ui']['carried']);
        $this->assertSame(1, $rows[0]['terms_total']);

        // The counts equal the whole-language queue's counts.
        $this->assertSame(
            $service->queue($this->code(3), null, 5)['counts'],
            $service->queue($this->code(3), null, 0)['counts'],
        );
    }

    public function test_a_changed_file_gives_a_new_row_and_an_unchanged_one_is_reused(): void
    {
        $code = $this->code(2);
        $first = (new TranslationReviewService($this->root))->matrix([$code])[0];

        // Unchanged files: the cached row answers, the counting does not run again.
        $file = $this->root."/resources/js/i18n/locales/{$code}/chrome.json";
        $counting = new class($this->root) extends TranslationReviewService
        {
            public int $reads = 0;

            public function summary(string $locale): array
            {
                $this->reads++;

                return parent::summary($locale);
            }
        };
        $this->assertSame($first, $counting->matrix([$code])[0]);
        $this->assertSame(0, $counting->reads);

        // A changed file: the language now carries every chrome string.
        $all = [];
        for ($k = 0; $k < self::KEYS; $k++) {
            $all["key_{$k}"] = "translated {$k}";
        }
        file_put_contents($file, json_encode($all));
        touch($file, time() + 60);
        clearstatcache();
        $second = $counting->matrix([$code])[0];

        $this->assertSame(1, $counting->reads);
        $this->assertGreaterThan($first['cells']['ui']['carried'], $second['cells']['ui']['carried']);
    }

    private function code(int $i): string
    {
        return sprintf('x%02d', $i);
    }

    /** One language: each namespace's catalogue and meta, the first $carried keys translated. */
    private function writeLanguage(string $code, int $carried): void
    {
        foreach (['locales', 'meta'] as $kind) {
            File::ensureDirectoryExists($this->root."/resources/js/i18n/{$kind}/{$code}");
        }
        foreach (self::NAMESPACES as $ns) {
            $catalogue = [];
            $meta = [];
            for ($k = 0; $k < $carried; $k++) {
                $text = $code === 'en' ? "The English text of string {$k} in {$ns}" : "Translated {$code} text of string {$k} in {$ns}";
                $catalogue["key_{$k}"] = $text;
                $meta["key_{$k}"] = ['status' => $k % 50 === 0 ? 'review' : 'ok', 'provider' => 'fake',
                    'source_hash' => hash('sha256', "The English text of string {$k} in {$ns}")];
            }
            file_put_contents($this->root."/resources/js/i18n/locales/{$code}/{$ns}.json", json_encode($catalogue));
            file_put_contents($this->root."/resources/js/i18n/meta/{$code}/{$ns}.json", json_encode($meta));
        }
    }
}
