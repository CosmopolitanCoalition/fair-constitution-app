<?php

namespace Tests\Unit;

use App\Http\Middleware\SetLocale;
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
        'app/Services/Workouts/ExerciseCatalogue.php#ROWS' => 'app/Services/Workouts/ExerciseLibrary.php',
    ];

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
        // The name of a sample thing of practice is text for a person wherever it stands.
        $this->assertSame(['Sample town'], $fixed("return \$this->place(\$n, 'Sample town');"));
        $this->assertSame(['Sample worker :count of the shop'], $fixed("return ['name' => 'Sample worker '.\$n.' of the shop'];"));
        $this->assertSame([], $fixed("return \$this->place(\$n, __('Sample town'));"));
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

    /** The practice worlds are read by the scan, and the words of the guide files have their entries. */
    public function test_the_words_of_the_guide_files_and_practice_worlds_are_covered(): void
    {
        foreach (array_keys(ServerText::files(base_path())) as $path) {
            if (str_starts_with($path, 'app/Services/Flows/Practice/Worlds/')) {
                $this->assertFalse(ServerText::allowed($path, 'build'), $path);
            }
        }
        $catalogue = $this->catalogue();
        foreach (ServerText::guideTexts(base_path()) as $text) {
            $this->assertTrue(CatalogueValue::fits($text, $catalogue[$text] ?? null), $text);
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
        $guides = ServerText::connectGuideTexts(base_path());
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
