<?php

namespace Tests\Unit;

use App\Http\Middleware\SetLocale;
use App\Support\MarkedText;
use App\Support\StoredText;
use App\Support\Words;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Lang;
use Tests\Support\CatalogueValue;
use Tests\Support\ServerText;
use Tests\TestCase;

/**
 * W-0983: no server message and no view holds English text outside the translation call.
 *
 * The scanner reads the syntax tree of every PHP file of app/, routes/ and config/, and the
 * compiled form of every view. When this test fails after new code joined, run
 * `php scripts/i18n/server_text.php --write` in the app container, read the diff and run the
 * test again. The allowed cases, each with its reason, are in Tests\Support\ServerText::ALLOWED.
 *
 * Reads files only. No database. No translation is made.
 */
class ServerFixedTextTest extends TestCase
{
    /**
     * Text in a constant that its own class hands out through a variable, so the name of the
     * constant is not inside the call: "path#CONSTANT" => where the text goes through the call.
     */
    private const READ_BY = [
        'app/Services/Operator/OperatorApplyService.php#APPLYABLE' => 'app/Services/Operator/OperatorApplyService.php',
        'app/Support/InstitutionActWorkspace.php#ACTIONS' => 'app/Support/InstitutionActWorkspace.php',
        'app/Domain/Achievements/AchievementCatalog.php#AWARDS' => 'app/Http/Controllers/Social/AchievementsController.php',
        'app/Domain/Milestones/PlaceMilestoneCatalog.php#MILESTONES' => 'app/Domain/Milestones/PlaceMilestoneCatalog.php',
        'app/Services/Account/ExportSections.php#README' => 'app/Services/Account/DataExport.php',
        'app/Services/Assistant/Forms/FormFields.php#FORMS' => 'app/Services/Assistant/Forms/FormFields.php',
        'app/Services/Assistant/Forms/FormFields.php#HINTS' => 'app/Services/Assistant/Forms/FormFields.php',
        'app/Services/Assistant/ToolCatalog.php#TOOLS' => 'app/Services/Assistant/ToolCatalog.php',
        'app/Services/Assistant/TurnRedactor.php#BALLOT' => 'app/Services/Assistant/OneConversation.php',
        'app/Services/Publishing/Platforms/MetaErrors.php#CODES' => 'app/Services/Publishing/Platforms/MetaErrors.php',
        'app/Support/MarkedText.php#TEMPLATES' => 'app/Support/MarkedText.php',
        'app/Support/MarkedText.php#LINES' => 'app/Support/MarkedText.php',
        'app/Services/Workouts/ExerciseCatalogue.php#ROWS' => 'app/Services/Workouts/ExerciseLibrary.php',
    ];

    /**
     * Files whose exact text ConstitutionalVersionService marks. A sentence that stands bare in one
     * of them is in App\Support\MarkedText, and the place that shows it asks that class.
     */
    private const MARKED = ['app/Domain/Counting/', 'app/Services/VoteCountingService.php', 'app/Services/ConstitutionalValidator.php', 'app/Services/DistrictingService.php',
        'app/Services/ElectionLifecycleService.php', 'app/Services/ApprovalService.php', 'app/Services/Organizations/CoDeterminationService.php'];

    /** Views no route shows. */
    private const VIEWS_LEFT_OUT = ['welcome.blade.php' => 'The sample page of the framework.'];

    /** @var ?array{fixed: list<string>, static: array<string, string>, needed: array<string, string>, code: string} */
    private static ?array $read = null;

    /** @return array{fixed: list<string>, static: array<string, string>, needed: array<string, string>, code: string} */
    private function read(): array
    {
        if (self::$read !== null) {
            return self::$read;
        }
        $tool = new ServerText;
        $out = ['fixed' => [], 'static' => [], 'needed' => [], 'code' => ''];
        foreach (ServerText::files(base_path()) as $path => $file) {
            $code = (string) file_get_contents($file);
            foreach ($tool->findings($path, $code) as $f) {
                if ($f['kind'] === 'fixed') {
                    $out['fixed'][] = $path.':'.$f['line'].'  '.$f['text'];
                } elseif (str_starts_with($path, 'app/')) {
                    $out['static'][$path.'#'.$f['fn']] = $f['text'];
                }
            }
            foreach ($tool->needed($path, $code) as $text) {
                $out['needed'][$text] ??= $path;
            }
            // The lines where a constant goes through the call.
            if (preg_match_all('/(?:__|Words::of)\([^\n]*::[A-Z_]+[^\n]*/', $code, $m)) {
                $out['code'] .= "\n@".$path."\n".implode("\n", $m[0]);
            }
        }

        return self::$read = $out;
    }

    /** @return array<string, string> */
    private function catalogue(): array
    {
        return json_decode((string) file_get_contents(base_path('lang/en.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_the_scanner_finds_fixed_text_and_leaves_the_rest(): void
    {
        $tool = new ServerText;
        $fixed = fn (string $body) => array_column(array_filter($tool->scan('<?php class A { function f($name, $n) { '.$body.' } }'), fn ($f) => $f['kind'] === 'fixed'), 'text');

        $this->assertSame(['The box did not answer.'], $fixed("return 'The box did not answer.';"));
        $this->assertSame([':name did not answer.'], $fixed('return "{$name} did not answer.";'));
        $this->assertSame(['It has :count parts of :name.'], $fixed("return 'It has '.\$n.' parts of '.\$name.'.';"));
        $this->assertSame(['It has :count parts of :name.'], $fixed("return sprintf('It has %d parts of %s.', \$n, \$name);"));
        $this->assertSame(['Not saved'], $fixed("return ['error' => 'Not saved'];"));
        $this->assertSame(['Saved'], $fixed("return back()->with('status', 'Saved');"));
        $this->assertSame(['No page here.'], $fixed("abort(404, 'No page here.');"));
        // Not text for a person: in the call already, a log, a query, a comparison, a code, a citation, a fault.
        foreach (["return __('The box did not answer.');", "Log::info('The job ran to the end.');", "DB::select('SELECT id FROM users WHERE id = 1.');",
            "\$sql = \$n ? 'AND ld.map_id = ?' : '';", "return \$name.'\t{\"type\":\"Feature\",\"id\":'.\$n.',\"geometry\":null}';",
            "return \$name === 'The box did not answer.';", "return ['error' => 'not_found'];", "return ['label' => 'Art. II §2'];",
            "throw new \\LogicException('This path is never taken here.');", "\$this->records->publish('The act is law now.');"] as $body) {
            $this->assertSame([], $fixed($body), $body);
        }
        $static = $tool->scan("<?php class A { const NO = 'Only the owner does this.'; }");
        $this->assertSame(['static', 'NO'], [$static[0]['kind'], $static[0]['fn']]);
    }

    public function test_the_command_moves_a_text_into_the_call_once(): void
    {
        $tool = new ServerText;
        $before = '<?php class A { function f($user, $n) { return \'Hello \'.$user->name.\'. You have \'.($n === 1 ? \'one new item\' : $n.\' new items\').\'.\'; } }';
        $after = $tool->rewrite('app/A.php', $before);
        $this->assertStringContainsString("__('Hello :name. You have :value.', ['name' => \$user->name, 'value' => ", $after);
        $this->assertSame($after, $tool->rewrite('app/A.php', $after), 'A second run changes nothing.');
        $this->assertSame($before, $tool->rewrite('app/Console/Commands/A.php', $before), 'An allowed place stays as it is.');
    }

    public function test_no_server_file_holds_fixed_english_text(): void
    {
        $fixed = $this->read()['fixed'];
        $this->assertSame([], $fixed, count($fixed)." texts outside __(). Run: php scripts/i18n/server_text.php --write\n".implode("\n", array_slice($fixed, 0, 60)));
    }

    public function test_every_server_text_has_an_english_entry(): void
    {
        $catalogue = $this->catalogue();
        $needed = $this->read()['needed'];
        $this->assertGreaterThan(8000, count($needed), 'The scan reads the server code.');
        $wrong = [];
        foreach ($needed as $text => $path) {
            if (! CatalogueValue::fits((string) $text, $catalogue[$text] ?? null)) {
                $wrong[] = $path.'  '.$text;
            }
        }
        $this->assertSame([], $wrong, "Run: php scripts/i18n/server_text.php --write\n".implode("\n", array_slice($wrong, 0, 60)));
    }

    /** A refusal is always for a person: no ConstitutionalViolation holds a literal outside the call. */
    public function test_every_refusal_of_a_rule_goes_through_the_call(): void
    {
        $tool = new ServerText;
        $this->assertSame(['You have :count of :value.', 'No place.'], array_column($tool->bareRefusals(
            '<?php class A { function f($n, $m) { throw $n ? new ConstitutionalViolation("You have {$n} of {$m[0]}.", "x") : new ConstitutionalViolation($n ? __("Fine.") : "No place."); } }'), 'text'));

        $plain = fn (string $t): string => (string) preg_replace('/:[a-z_]+/', ':x', $t);
        $marked = array_map($plain, MarkedText::TEMPLATES);
        $open = [];
        $seen = 0;
        foreach (ServerText::files(base_path()) as $path => $file) {
            if (str_starts_with($path, 'app/Console/')) {
                continue;
            }
            $code = (string) file_get_contents($file);
            $seen += substr_count($code, 'new ConstitutionalViolation(');
            if (! preg_match('/ConstitutionalViolation|TrainingRequired/', $code)) {
                continue;
            }
            $isMarked = array_filter(self::MARKED, fn (string $m) => str_starts_with($path, $m)) !== [];
            foreach ($tool->bareRefusals($code) as $r) {
                if (! $isMarked || ! in_array($plain($r['text']), $marked, true)) {
                    $open[] = $path.':'.$r['line'].'  '.$r['text'];
                }
            }
        }
        $this->assertGreaterThan(1000, $seen);
        $this->assertSame([], $open, "Put the sentence into __(), with :name for each value. A marked file: add it to MarkedText::TEMPLATES.\n".implode("\n", $open));
    }

    /** The list of MarkedText holds the sentences the marked files write now, and each one is said in the language of the reader. */
    public function test_the_refusals_of_the_marked_files_are_known_and_translated(): void
    {
        $sources = [];
        foreach (ServerText::files(base_path()) as $path => $file) {
            if (array_filter(self::MARKED, fn (string $m) => str_starts_with($path, $m)) !== []) {
                $code = (string) file_get_contents($file);
                $sources[$path] = (string) preg_replace('/[\'"]\s*\.\s*[\'"]/', '', $code);
            }
        }
        foreach (MarkedText::TEMPLATES as $template) {
            $parts = array_filter(array_map('trim', preg_split('/:[a-z_]+/', $template)), fn ($p) => strlen($p) > 1);
            $this->assertNotEmpty(array_filter($sources, fn (string $code) => array_filter($parts, fn (string $p) => ! str_contains($code, $p)) === []), $template);
        }
        $this->inSpanish(['Race seat count :seats is not a lawful race — a race elects at least one seat.' => 'Una carrera de :seats puestos no es legal.'], function () {
            $this->assertSame('Una carrera de 0 puestos no es legal.', MarkedText::of('Race seat count 0 is not a lawful race — a race elects at least one seat.'));
            $this->assertSame('Another text.', MarkedText::of('Another text.'));
        });
    }

    /** The files of a map build whose stored lines a page shows. */
    private const BUILD = ['app/Services/DistrictingService.php', 'app/Services/Districting/LeafGiantResolver.php', 'app/Services/Autoscale/SweepScopeProcessor.php',
        'app/Services/Autoscale/SinglesBatchProcessor.php', 'app/Services/Geodata/GeodataFlagService.php'];

    /** Lines whose value is a word of the code ("the root scope"): the list holds a whole sentence for each word. */
    private const BUILD_BRANCHES = [
        'Spread repair: :x (Δ :x°)' => ['Spread repair: compensated exchange toward nearest hosts (Δ :gain°)', 'Spread repair: moved a detached piece to its nearest host (Δ :gain°)'],
        'Type B panel map missing (panel scope :x:x:x)' => ['Type B panel map missing (panel scope :status: :reason; no current active grouping)', 'Type B panel map missing (panel scope :status: :reason)',
            'Type B panel map missing (panel scope :status; no current active grouping)', 'Type B panel map missing (panel scope :status)'],
        ':x unassigned constituents at :x' => [':count unassigned constituents at the root scope', ':count unassigned constituents at :place'],
        ':x geometry-less giant constituents at :x' => [':count geometry-less giant constituents at the root scope', ':count geometry-less giant constituents at :place'],
    ];

    /** A map build stores its lines in English. MarkedText knows each line a page shows, and holds no line the build does not write. */
    public function test_the_stored_lines_of_a_map_build_are_known(): void
    {
        $tool = new ServerText;
        $this->assertSame(['Bin :count of :count_2', 'None here', 'line two', 'It is odd.', 'search on'], $tool->buildLines(
            '<?php $a = ["phase_label" => sprintf("Bin %d of %d", $i, count2($n)), "x" => "Not this one", "reasons" => ["None here", __("Said well.")]]; $reasons[] = "line two"; $x = ["title" => $n ? "It is odd." : __("Fine line.")]; $this->beat($id, "search on");'));
        $plain = fn (string $t): string => (string) preg_replace('/:[a-z_]+\d*/', ':x', $t);
        $written = [];
        foreach (self::BUILD as $path) {
            foreach ($tool->buildLines((string) file_get_contents(base_path($path))) as $line) {
                foreach (self::BUILD_BRANCHES[$plain($line)] ?? [$line] as $whole) {
                    $written[$plain($whole)] = $path;
                }
            }
        }
        // The zero-population reason stands in a constant.
        $written[\App\Services\DistrictingService::ZERO_POPULATION_REASON] = self::BUILD[0];
        $known = array_map($plain, MarkedText::LINES);
        $this->assertSame([], array_values(array_diff(array_keys($written), $known)), 'Add the line to MarkedText::LINES.');
        $this->assertSame([], array_values(array_diff($known, array_keys($written))), 'The build does not write this line. Remove it from MarkedText::LINES.');
        // Every line of the lists is found again as itself, and not as a wider line that stands before it.
        foreach ([...MarkedText::TEMPLATES, ...MarkedText::LINES] as $line) {
            $sample = (string) preg_replace('/:[a-z_]+/', '7', $line);
            $this->inSpanish([$line => 'known'], fn () => $this->assertSame('known', MarkedText::of($sample), $line));
        }
    }

    public function test_the_stored_lines_of_a_map_build_are_said_in_the_language_of_the_reader(): void
    {
        $this->inSpanish([
            ':count unassigned constituents at the root scope' => ':count sin distrito en la raíz', 'sweep produced no districts' => 'ningún distrito',
            'transient retry :count/3: :error' => 'intento :count de 3: :error', 'Mass reseed failed: :error' => 'Fallo: :error',
            'Seat budget resolver returned null for scope :scope — refusing to approximate (operator ruling 2026-08-30).' => 'Sin presupuesto en :scope.',
            'Loading children + centroids' => 'Cargando',
        ], function () {
            $this->assertSame('4 sin distrito en la raíz | ningún distrito | a new line', MarkedText::lines('4 unassigned constituents at the root scope | sweep produced no districts | a new line'));
            $this->assertSame('intento 2 de 3: ningún distrito', MarkedText::of('transient retry 2/3: sweep produced no districts'));

            // The progress of a run: written by a worker with no reader, asked for by a page.
            $label = StoredText::of('Mass reseed failed: :error', ['error' => MarkedText::stored('Seat budget resolver returned null for scope 12 — refusing to approximate (operator ruling 2026-08-30).')]);
            $read = new \ReflectionMethod(\App\Http\Controllers\LegislatureController::class, 'progressForReader');
            $page = (new \ReflectionClass(\App\Http\Controllers\LegislatureController::class))->newInstanceWithoutConstructor();
            $this->assertSame(['phase' => 'failed', 'phase_label' => 'Fallo: Sin presupuesto en 12.'], $read->invoke($page, ['phase' => 'failed', 'phase_label' => $label]));
            $this->assertSame('Cargando', $read->invoke($page, ['phase_label' => 'Loading children + centroids'])['phase_label']);
            $this->assertNull($read->invoke($page, null));
        });

        // The pages that show such a line ask for it.
        foreach (['app/Http/Controllers/LegislatureController.php' => 'progressForReader(Cache::get(', 'app/Http/Controllers/SetupController.php' => "MarkedText::lines((string) \$h['reason'])",
            'app/Http/Controllers/GeodataRepairController.php' => 'MarkedText::of((string) $f->title)'] as $path => $ask) {
            $this->assertTrue(str_contains((string) file_get_contents(base_path($path)), $ask), $path);
        }
        // A run has no reader, so a progress line is stored as a sentence and never as finished text.
        foreach (['app/Http/Controllers/LegislatureController.php', 'app/Jobs/MassReseedJob.php'] as $path) {
            $code = (string) file_get_contents(base_path($path));
            $this->assertSame([], (new ServerText)->buildLines($code), $path);
            preg_match_all("/'phase_label'\s*=>(.*?)(?:\]\);|'\w+'\s+=>)/s", $code, $m);
            $this->assertNotEmpty($m[1]);
            foreach ($m[1] as $label) {
                $this->assertDoesNotMatchRegularExpression('/(?<!\w)__\(/', $label, $path);
            }
        }
    }

    public function test_a_stored_sentence_is_read_in_the_language_of_the_reader(): void
    {
        $why = StoredText::of('The answer is too old.');
        $stored = StoredText::of('The other node answered with code :status.', ['status' => 403]).' '.$why.' x'.StoredText::of('Error: :error', ['error' => $why]);
        $this->assertSame('The other node answered with code 403. The answer is too old. xError: The answer is too old.', StoredText::read($stored));
        $this->inSpanish(['The answer is too old.' => 'La respuesta es antigua.', 'Error: :error' => 'Fallo: :error'], function () use ($stored) {
            $this->assertSame('The other node answered with code 403. La respuesta es antigua. xFallo: La respuesta es antigua.', StoredText::read($stored));
            $this->assertStringEndsWith('The answer is too old.', StoredText::read($stored, 'en'));
        });
        $this->assertSame('A row of before.', StoredText::read('A row of before.'));
        $this->assertSame('', StoredText::read(null));
        $this->assertSame('The answer', StoredText::fit($why, 10));
        $this->assertSame($why, StoredText::fit($why, 600));
    }

    /** @param array<string, string> $lines */
    private function inSpanish(array $lines, callable $do): void
    {
        // Set in memory and not in a file: the entries of lang/es.json would win over a file.
        Lang::setLoaded(['*' => ['*' => ['es' => $lines, 'en' => []]]]);
        app()->setLocale('es');
        try {
            $do();
        } finally {
            app()->setLocale('en');
            Lang::setLoaded([]);
        }
    }

    /** PHP allows no call in a constant, so the code that reads the constant makes the call. */
    public function test_text_in_a_constant_goes_through_the_call_where_it_is_read(): void
    {
        $read = $this->read();
        $open = [];
        foreach ($read['static'] as $place => $text) {
            [$path, $const] = explode('#', $place);
            if ($const === '' || $const === 'APPEAL_NOTICE') {
                // A data file (read by FormFields), and a notice that stands in the rejection record.
                continue;
            }
            if (isset(self::READ_BY[$place])) {
                $this->assertMatchesRegularExpression('/(?<![A-Za-z>:])(__|Words::of)\(\(?(string\) )?\$|Words::of\(/', (string) file_get_contents(base_path(self::READ_BY[$place])), $place);

                continue;
            }
            $class = basename($path, '.php');
            if (! preg_match('/(?:'.preg_quote($class, '/').'|self|static)::'.preg_quote($const, '/').'\b/', $read['code'])) {
                $open[] = $place.'  '.$text;
            }
        }
        $this->assertSame([], $open, "Pass the constant to __() or App\\Support\\Words::of() where it is read:\n".implode("\n", $open));
    }

    public function test_no_view_holds_fixed_english_text(): void
    {
        $catalogue = $this->catalogue();
        $tool = new ServerText;
        $found = [];
        $seen = 0;
        $root = resource_path('views');
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $name = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            if (isset(self::VIEWS_LEFT_OUT[$name])) {
                continue;
            }
            $seen++;
            $source = (string) file_get_contents($file->getPathname());
            foreach ($this->fixedInView($tool, $source) as $text) {
                $found[] = $name.'  '.$text;
            }
        }
        $this->assertGreaterThan(20, $seen);
        $this->assertSame([], $found, "Put the text through {{ __('...') }}:\n".implode("\n", $found));
        foreach (ServerText::viewTexts(base_path()) as $text) {
            $this->assertTrue(CatalogueValue::fits($text, $catalogue[$text] ?? null), $text);
        }
        // W-1107: the connector files hold text for a person too.
        $connectors = ServerText::connectorTexts(base_path());
        $this->assertGreaterThan(150, count($connectors));
        foreach ($connectors as $text) {
            $this->assertTrue(CatalogueValue::fits($text, $catalogue[$text] ?? null), $text);
        }

        // Lane guide-core: every text of every guide file that connects a service.
        $guides = ServerText::guideTexts(base_path());
        $this->assertGreaterThan(15, count($guides));
        foreach ($guides as $text) {
            $this->assertTrue(CatalogueValue::fits($text, $catalogue[$text] ?? null), $text);
        }

        // The check finds what it must find.
        $this->assertSame(['Not found', 'Site menu', 'No page is here.'], $this->fixedInView($tool, "{{-- A note --}}<h1>Not found</h1><nav aria-label=\"Site menu\"><p class=\"a b\">{{ __('Fine') }} {{ \$x ? 'No page is here.' : '' }}</p>"));
    }

    /** @return list<string> */
    private function fixedInView(ServerText $tool, string $source): array
    {
        $php = Blade::compileString($source);
        $html = '';
        foreach (token_get_all($php) as $token) {
            if (is_array($token) && $token[0] === T_INLINE_HTML) {
                $html .= $token[1];
            } elseif (is_array($token) && $token[0] === T_CLOSE_TAG) {
                $html .= ' ';
            }
        }
        $html = (string) preg_replace(['#<(style|script)\b.*?</\1>#s', '/<!DOCTYPE[^>]*>/i', '/<!--.*?-->/s'], ' ', $html);
        $out = [];
        $words = fn (string $t) => preg_match('/[A-Za-z]{2,}/', (string) preg_replace('/&[a-z]+;|&#\d+;/', '', $t)) === 1;
        foreach (preg_split('/<[^>]*>/', $html) as $text) {
            if ($words($text)) {
                $out[] = trim((string) preg_replace('/\s+/', ' ', $text));
            }
        }
        preg_match_all('/\s(?:aria-label|title|alt|placeholder|aria-description)="([^"]*)"/', $html, $m);
        foreach ($m[1] as $text) {
            if ($words($text)) {
                $out[] = trim($text);
            }
        }
        foreach ($tool->scan($php) as $f) {
            $out[] = $f['text'];
        }

        return $out;
    }

    public function test_each_allowed_case_has_a_reason_and_still_exists(): void
    {
        $paths = array_keys(ServerText::files(base_path()));
        foreach (ServerText::ALLOWED as $pattern => $reason) {
            $this->assertGreaterThan(20, strlen($reason), $pattern);
            $files = preg_replace('/\\\\#.*$/', '', substr($pattern, 1, -1));
            $this->assertNotFalse(@preg_match($pattern, ''), $pattern);
            $this->assertNotEmpty(array_filter($paths, fn ($p) => str_contains($pattern, '\\#') || preg_match($pattern, $p.'#x')), $files);
        }
    }

    public function test_words_translates_text_of_a_constant_and_leaves_codes(): void
    {
        $dir = sys_get_temp_dir().'/cga_words_'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir.'/es.json', json_encode(['Reads your mail.' => 'Lee tu correo.', 'Notes' => 'Notas']));
        try {
            Lang::addJsonPath($dir);
            Lang::setLoaded([]);
            app()->setLocale('es');
            $row = ['id' => 'mail.read', 'name' => 'Notes', 'does' => 'Reads your mail.', 'tags' => ['validation', 'Notes'], 'count' => 3, 'none' => null];
            $this->assertSame(['id' => 'mail.read', 'name' => 'Notas', 'does' => 'Lee tu correo.', 'tags' => ['validation', 'Notas'], 'count' => 3, 'none' => null], Words::of($row));
            $this->assertSame('Notes', Words::of($row, ['does'])['name']);
            $this->assertSame('Lee tu correo.', Words::of([$row], ['does'])[0]['does']);
            $this->assertSame('No entry for this one.', Words::of('No entry for this one.'));
        } finally {
            app()->setLocale('en');
            unlink($dir.'/es.json');
            rmdir($dir);
        }
    }

    public function test_a_site_page_shows_its_fixed_words_in_the_language_of_the_browser(): void
    {
        $dir = sys_get_temp_dir().'/cga_words_'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir.'/es.json', json_encode(['There is no page at this address.' => 'No hay ninguna pagina en esta direccion.']));
        try {
            Lang::addJsonPath($dir);
            Lang::setLoaded([]);
            $draw = fn () => view('sites.missing', ['nonce' => 'n'])->render();
            app()->setLocale(SetLocale::negotiate('es-MX,es;q=0.9,en;q=0.5') ?? 'en');
            $this->assertStringContainsString('<html lang="es"', $draw());
            $this->assertStringContainsString('No hay ninguna pagina en esta direccion.', $draw());
            app()->setLocale('en');
            $this->assertStringContainsString('There is no page at this address.', $draw());
        } finally {
            app()->setLocale('en');
            unlink($dir.'/es.json');
            rmdir($dir);
        }
    }
}
