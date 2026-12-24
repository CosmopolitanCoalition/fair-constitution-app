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
            if (preg_match_all('/(?:__|Words::of|Words::word)\([^\n]*::[A-Z_]+[^\n]*/', $code, $m)) {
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

    /**
     * Wave R: the wide rules. A phrase with a capital, a one-word label in a list of labels by
     * code or as the answer of a method, and words given as a value to a translated sentence are
     * text for a person at every place.
     */
    public function test_the_scanner_finds_labels_and_words_inside_a_sentence(): void
    {
        $tool = new ServerText;
        $texts = fn (string $code) => array_column($tool->scan('<?php class A { '.$code.' }'), 'text');
        $fixed = fn (string $body) => $texts('function f($name, $n) { '.$body.' }');

        // A phrase with a capital: in a return, in a list under any key, in a match.
        $this->assertSame(['Exhausted ballots'], $fixed("return ['name' => 'Exhausted ballots'];"));
        $this->assertSame(['The first chamber', 'The chamber'], $fixed("return match (\$n) { 1 => 'The first chamber', default => 'The chamber' };"));
        $this->assertSame(['Something is broken', 'The courts'], $texts("const LABELS = ['broken' => 'Something is broken', 'court' => 'The courts'];"));
        // One word with a capital: a list of labels by code, and the answer of a method.
        $this->assertSame(['Draft', 'Closed'], $texts("const WORDS = ['draft' => 'Draft', 'closed' => 'Closed'];"));
        $this->assertSame(['Candidate'], $fixed("return 'Candidate';"));
        // The name shown when a record has none.
        $this->assertSame(['Member'], $fixed("return ['name' => \$name ?? 'Member'];"));
        $this->assertSame(['Organization'], $fixed("return \$name !== '' ? \$name : 'Organization';"));
        // Words given as a value to a sentence in the call, also in lower case.
        $this->assertSame(['its owner'], $fixed("return __(':who may not use it.', ['who' => \$name ?: 'its owner']);"));
        $this->assertSame(['entry does', 'entries do'], $fixed("return __(':count :value not.', ['count' => \$n, 'value' => \$n === 1 ? 'entry does' : 'entries do']);"));
        // Not text: a code, a class name in a list of classes, a rule list, a header, a date form, a path, a value that is a code.
        foreach (["return ['status' => 'not_found', 'kind' => 'general'];", "return ['a' => 'Draft', 'b' => \$name];", "return ['title' => (\$n ? 'required' : 'sometimes').'|string|max:240'];",
            "return ['Content-Type' => 'Application/json'];", "return \$name->format('D, d M Y H:i');", "return 'Storage/app/Mesh files';",
            "return __(':kind election', ['kind' => 'general_election']);", "return Words::of(['name' => 'Exhausted ballots'], ['name']);", "return \App\Support\CodeWords::of('worker cooperative');"] as $body) {
            $this->assertSame([], $fixed($body), $body);
        }
        // The command moves a value in the same run, so a second run changes nothing.
        $before = '<?php class A { function f($who) { return \'Not allowed for \'.($who ?: \'its owner\').\'.\'; } }';
        $after = $tool->rewrite('app/A.php', $before);
        $this->assertStringContainsString("__('Not allowed for :value.', ['value' => (\$who ?: __('its owner'))])", $after);
        $this->assertSame($after, $tool->rewrite('app/A.php', $after));
        // A text that reaches the call through a parameter needs an entry and is not moved again.
        $carried = '<?php class A { function f() { $link = fn (string $label, ?string $hint) => [__($label), $hint !== null ? __($hint) : null]; return $link(\'Boundary map\', $this->x ? \'the boundary\' : \'the places inside\'); } }';
        $this->assertSame([], $tool->scan($carried));
        $this->assertEqualsCanonicalizing(['Boundary map', 'the boundary', 'the places inside'], $tool->named($carried));
        // A list written inside Words::of() names its texts; a code in it is no text.
        $this->assertEqualsCanonicalizing(['who joins the household', 'Exhausted ballots'], $tool->named("<?php \$a = \\App\\Support\\Words::of(['m' => 'who joins the household', 'n' => 'Exhausted ballots', 'o' => 'not_ready']);"));
        $this->assertSame(['failed'], $tool->named("<?php \$a = \\App\\Support\\Words::word(\$x[\$k] ?? 'failed');"));
    }

    /**
     * Wave R: words outside the call that look like a code or a protocol answer: a phrase in lower
     * case, a piece of a joined sentence. The list tests/Support/server_text_loose.php holds the
     * number that stands in each method today. The number never grows: text for a person goes into __().
     */
    public function test_no_new_piece_of_english_stands_outside_the_call(): void
    {
        $tool = new ServerText;
        $say = fn (string $body) => array_column($tool->loose('app/A.php', '<?php class A { const C = "no text yet"; function f($n, $x) { '.$body.' } }'), 'text');
        $this->assertSame(['no backup yet'], $say("return \$n ? \$x : 'no backup yet';"));
        $this->assertSame([' in ', ' on this screen'], $say("return \$n.(\$x ? ' in '.\$x : ' on this screen').'.';"));
        $this->assertSame([' resident'], $say('return "a {$x} resident";'));
        $this->assertSame(['Fix: '], $say("return 'Fix: '.\$x;"));
        $this->assertSame(['Agenda:'], $say("return 'Agenda:';"));
        $this->assertSame(['worker', 'owner'], $say("return 'x: '.(\$n ? 'worker' : 'owner').'.';"));
        foreach (["return __('no backup yet');", "return DB::table('users as u');", "return \$n->select('j.name as place');", "return \App\Support\Words::word('no backup yet');", "return 'not_ready';", "return \$x === 'on hold';", "return ['Cache-Control' => 'private, no-store'];"] as $body) {
            $this->assertSame([], $say($body), $body);
        }

        $known = require base_path('tests/Support/server_text_loose.php');
        $count = $where = [];
        foreach (ServerText::files(base_path()) as $path => $file) {
            foreach ($tool->loose($path, (string) file_get_contents($file)) as $f) {
                $place = $path.'#'.$f['fn'];
                $count[$place] = ($count[$place] ?? 0) + 1;
                $where[$place][] = $path.':'.$f['line'].'  '.$f['text'];
            }
        }
        $open = [];
        foreach ($count as $place => $n) {
            if ($n > ($known[$place] ?? 0)) {
                $open[] = $place.' has '.$n.', the list says '.($known[$place] ?? 0).":\n  ".implode("\n  ", $where[$place]);
            }
        }
        $this->assertGreaterThan(100, array_sum($count), 'The scan reads the server code.');
        $this->assertSame([], $open, "Put text for a person through __(). A code or a protocol answer raises its number in tests/Support/server_text_loose.php:\n".implode("\n", $open));
    }

    /**
     * Wave R: a value inside a translated sentence is in the language of the reader too. The scan follows
     * a value through a local variable, a method of the class, a condition and a join. What it finds is a
     * code, a path or a name, and stands word for word in tests/Support/server_text_values.php.
     */
    public function test_no_english_word_enters_a_translated_sentence_as_a_value(): void
    {
        $tool = new ServerText;
        $say = fn (string $body) => array_column($tool->insideValues('app/A.php', '<?php class A { function f($n, $x) { '.$body.' } private function long($s) { return $s.\' \'.($s === 1 ? \'hour\' : \'hours\'); } }'), 'text');
        $this->assertSame(['hour', 'hours'], $say("return __('It takes :time.', ['time' => \$this->long(\$n)]);"));
        $this->assertSame(['the other node'], $say("\$name = \$x ?: 'the other node'; return __('Sent to :name.', ['name' => \$name]);"));
        $this->assertSame(['no name'], $say("\$s = ['code' => 'on_hold', 'name' => 'no name']; return __('It is :name.', ['name' => \$s['name']]);"));
        $this->assertSame([' and '], $say("return __('It mixes :list.', ['list' => implode(' and ', \$x)]);"));
        $this->assertSame([', restore has '], $say('return __(":a rows:b.", ["a" => $n, "b" => $n ? ", restore has $x" : ""]);'));
        $this->assertSame([], $say("\$name = \$x ?: __('the other node'); return __('Sent to :name.', ['name' => \$name]);"));
        $this->assertSame([], $say("return __('It is :state.', ['state' => \App\Support\CodeWords::of('on_hold')]);"));

        $known = require base_path('tests/Support/server_text_values.php');
        $open = [];
        $found = 0;
        foreach (ServerText::files(base_path()) as $path => $file) {
            foreach ($tool->insideValues($path, (string) file_get_contents($file)) as $f) {
                $found++;
                if (! in_array($f['text'], $known[$path.'#'.$f['fn']] ?? [], true)) {
                    $open[] = $path.':'.$f['line'].'  '.$f['text'];
                }
            }
        }
        $this->assertGreaterThan(50, $found, 'The scan reads the server code.');
        $this->assertSame([], $open, "Put the value through __(), Words::word or CodeWords::of. A code, a path or a name of a product goes into tests/Support/server_text_values.php:\n".implode("\n", $open));
    }

    /** Wave R: the lanes joined, so the wide rules hold in every folder. */
    public function test_the_wide_rules_hold_in_every_folder(): void
    {
        $this->assertSame([], ServerText::WAITS);
        $tool = new ServerText;
        $code = "<?php class A { function f() { return ['name' => 'Exhausted ballots']; } }";
        $this->assertCount(1, $tool->findings('app/Http/Presenters/A.php', $code));
        $this->assertCount(1, $tool->findings('app/Services/Assistant/A.php', $code));
    }

    /**
     * Wave R: text that reaches the call from data (word lists in a constant, the shared
     * exercises, the kinds of an election, the names of the powers, the words of stored codes)
     * has an English entry. Without the entry the translation run never sees it.
     */
    public function test_every_text_from_data_has_an_english_entry(): void
    {
        $catalogue = $this->catalogue();
        $texts = ServerText::dataTexts(base_path());
        $this->assertGreaterThan(200, count($texts));
        foreach (['filed', 'Push-up', 'chest, shoulders, triceps', 'none', 'general election', 'General election', 'Declaration of war', 'the people backup', 'did not finish'] as $text) {
            $this->assertContains($text, $texts);
        }
        $missing = array_values(array_filter($texts, fn ($t) => ! CatalogueValue::fits($t, $catalogue[$t] ?? null)));
        $this->assertSame([], $missing, "Run: php scripts/i18n/server_text.php --write\n".implode("\n", $missing));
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
            // Wave R: of() takes one lower-case word for a code. word() translates it: a list of plain words holds no code.
            file_put_contents($dir.'/es.json', json_encode(['filed' => 'presentado', 'under appeal' => 'en apelacion', 'worker cooperative' => 'cooperativa de trabajo', 'Ordinary bill' => 'Proyecto ordinario']));
            Lang::setLoaded([]);
            $this->assertSame('filed', Words::of('filed'));
            $this->assertSame('presentado', Words::word('filed'));
            $this->assertSame('en apelacion', Words::word('under appeal'));
            $this->assertSame('validation', Words::word('validation'), 'The name of a language file gives no list.');
            $this->assertSame('cooperativa de trabajo', \App\Support\CodeWords::of('worker_cooperative'));
            $this->assertSame('Proyecto ordinario', \App\Support\CodeWords::of('ordinary_bill', true));
            $this->assertSame('auth', \App\Support\CodeWords::of('auth'));
            $this->assertSame('', \App\Support\CodeWords::of(null));
            $this->assertSame(['presentado', 'en apelacion'], array_map(Words::word(...), ['filed', 'under appeal']));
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
            // The Spanish catalogue of the box holds these keys as well, so only the texts of the test are loaded.
            Lang::setLoaded(['*' => ['*' => ['es' => json_decode((string) file_get_contents($dir.'/es.json'), true)]]]);
            $draw = fn () => view('sites.missing', ['nonce' => 'n'])->render();
            app()->setLocale(SetLocale::negotiate('es-MX,es;q=0.9,en;q=0.5') ?? 'en');
            $this->assertStringContainsString('<html lang="es"', $draw());
            $this->assertStringContainsString('No hay ninguna pagina en esta direccion.', $draw());
            app()->setLocale('en');
            $this->assertStringContainsString('There is no page at this address.', $draw());
        } finally {
            app()->setLocale('en');
            Lang::setLoaded([]);
            unlink($dir.'/es.json');
            rmdir($dir);
        }
    }
}
