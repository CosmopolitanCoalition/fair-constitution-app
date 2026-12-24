<?php

namespace Tests\Unit;

use App\Models\Election;
use App\Services\Assistant\Approvals;
use App\Services\Assistant\Community\BillStatus;
use App\Services\Assistant\Community\MyCases;
use App\Services\Assistant\PersonalActs;
use App\Services\Assistant\ThisItem;
use App\Services\Display\ScreenLayouts;
use App\Services\Timers\TimerWords;
use App\Support\SpokenCodes;
use App\Support\SpokenTime;
use App\Support\ThemeChoice;
use Illuminate\Support\Carbon;
use ReflectionClass;
use Tests\Support\ServerText;
use Tests\Support\SpokenText;
use Tests\TestCase;

/**
 * Every part of an answer the assistant says or writes goes through the translation call: no fixed
 * English line, no English plural and no English fragment put into a sentence, no English date form.
 * ServerFixedTextTest reads whole sentences in all the server code. This test reads the parts of an
 * answer in the folders of the assistant, the timers, the watches, the displays and the routines.
 *
 * When it fails: put the whole sentence in __(), or in trans_choice() when it holds a count, use
 * App\Support\SpokenTime for a time or a day, then run
 *     php scripts/i18n/server_text.php --write
 */
class SpokenAnswerTextTest extends TestCase
{
    /** path after app/Services/ => method => why its English stays. */
    private const ALLOWED = [
        'Assistant/Brain/AgentQuestionBrain.php' => ['answer' => 'words for the model, not for a person'],
        'Assistant/Brain/CodingAgentBrain.php' => ['answer' => 'words for the model, not for a person'],
        'Assistant/Brain/BrainSwitch.php' => ['brief' => 'the brief is written for the model', 'nameOf' => 'the brief is written for the model'],
        'Assistant/OneConversation.php' => ['fold' => 'the summary is written for the model'],
        'Assistant/Brain/BridgeAgentProcess.php' => ['run' => 'a line of the log of the program'],
        'Assistant/Brain/BrainRoster.php' => ['brains' => 'the words a person says for a brain: recognition'],
        'Assistant/Content/ContentTools.php' => ['exactProject' => 'the key of a field'],
        'Assistant/Forms/FormTools.php' => ['actOn' => 'a pattern that recognises a command'],
        'Assistant/Modes/ModeBook.php' => ['clean' => 'the words that end dictation: recognition'],
        'Assistant/SpokenTasks.php' => ['addTitle' => 'patterns that recognise a command'],
        'Assistant/ThisItem.php' => ['intent' => 'patterns that recognise a command'],
        'Assistant/Voice/CaptionSpeech.php' => ['name' => 'the internal name of a speech program'],
        'Assistant/Voice/WyomingSpeech.php' => ['name' => 'the internal name of a speech program'],
        'Assistant/VoiceCommands.php' => ['questions' => 'a command the class gives itself again', 'fileReply' => 'the reply mark of a mail subject, the same in every language'],
        'Display/DisplayActs.php' => ['layoutOf' => 'words that recognise a command', 'changeMode' => 'a command given back to the command reader'],
        'Display/DisplayAlerts.php' => ['queueFor' => 'the name of a database table'],
        'Display/SpokenUndo.php' => ['mode' => 'commands that are run again to undo an action', 'room' => 'commands that are run again to undo an action', 'home' => 'commands that are run again to undo an action'],
        'Timers/SpokenTimers.php' => ['startWords' => 'a pattern that recognises a command'],
        'Watches/SpokenWatches.php' => ['handle' => 'a command given back to the command reader'],
        'Watches/WatchWords.php' => ['threshold' => 'patterns that recognise a command', 'sayUnit' => 'the symbols of a unit'],
    ];

    public function test_no_answer_is_built_from_fixed_english(): void
    {
        $tool = new SpokenText;
        $bad = [];
        $used = [];
        $files = SpokenText::files(base_path());
        $this->assertGreaterThan(150, count($files), 'The scan does not find the files of the assistant.');
        foreach ($files as $path => $file) {
            $short = substr($path, strlen('app/Services/'));
            if ($short === 'Assistant/Forms/derived_fields.php') {
                continue;   // Written by a script. FormFields sends its labels through the call.
            }
            foreach ($tool->scan((string) file_get_contents($file)) as $f) {
                if (ServerText::allowed($path, $f['fn'])) {
                    continue;
                }
                if (isset(self::ALLOWED[$short][$f['fn']])) {
                    $used[$short.':'.$f['fn']] = true;

                    continue;
                }
                $bad[] = $path.':'.$f['line'].' '.$f['kind'].' '.str_replace("\n", ' ', $f['text']);
            }
        }
        $this->assertSame([], $bad, "These parts of an answer stay English in every language:\n".implode("\n", $bad));

        // An allowed case that no longer finds anything leaves the list, so the list cannot hide a new text.
        $listed = [];
        foreach (self::ALLOWED as $short => $methods) {
            foreach (array_keys($methods) as $fn) {
                $listed[] = $short.':'.$fn;
            }
        }
        $this->assertSame([], array_values(array_diff($listed, array_keys($used))));
    }

    public function test_the_scan_finds_each_kind_of_gap_and_leaves_a_translated_sentence_alone(): void
    {
        $tool = new SpokenText;
        $kinds = fn (string $body) => array_column($tool->scan('<?php class A { function said($n, $t, $w) { '.$body.' } }'), 'kind');

        $this->assertSame(['text'], $kinds("return 'Rejected.';"));
        $this->assertSame(['text'], $kinds("return __('Added :what', ['what' => \$w.', every time']);"));
        $this->assertContains('plural', $kinds("return __(':count :what', ['count' => \$n, 'what' => Str::plural('task', \$n)]);"));
        $this->assertContains('date', $kinds("return __('It rings at :time.', ['time' => \$t->format('g:i A')]);"));

        $this->assertSame([], $kinds("return __('Rejected.');"));
        $this->assertSame([], $kinds("return trans_choice('{1} :count task|[2,*] :count tasks', \$n, ['count' => \$n]);"));
        $this->assertSame([], $kinds("return \$t->format('H:i');"));
        $this->assertSame([], $kinds("return preg_match('/^set a timer for (.+)\$/', \$w);"));
    }

    /** The words a class keeps in a constant are looked up by code, so no scan of a call finds them. */
    public function test_every_word_kept_in_a_constant_has_an_english_entry(): void
    {
        $words = [];
        foreach (SpokenCodes::WORDS as $group) {
            array_push($words, ...array_values($group));
        }
        $of = fn (string $class, string $name) => (new ReflectionClass($class))->getConstant($name);
        array_push($words, ...array_values($of(BillStatus::class, 'WORDS')));
        foreach ($of(MyCases::class, 'STEPS') as [$state, $next]) {
            array_push($words, $state, $next);
        }
        foreach ($of(ThisItem::class, 'STATES') as $states) {
            array_push($words, ...array_values($states));
        }
        // Words a constant holds as names: the layouts of a screen, the kinds of an approval card, the settings and their values.
        array_push($words, ...array_values(ScreenLayouts::NAMES), ...array_values(Approvals::KIND_NAMES), ...array_keys(PersonalActs::SETTINGS), ...ThemeChoice::OPTIONS, ...['on', 'off']);
        foreach ((new ReflectionClass(Election::class))->getConstants() as $name => $kind) {
            if (str_starts_with($name, 'KIND_') && is_string($kind)) {
                $words[] = Election::kindLabel($kind);
            }
        }
        $this->assertGreaterThan(120, count($words));
        $entries = json_decode((string) file_get_contents(base_path('lang/en.json')), true);
        $this->assertSame([], array_values(array_unique(array_filter($words, fn ($w) => ! array_key_exists($w, $entries)))));
    }

    /** path after app/Services/ => method => constant => why this read needs no call. */
    private const RAW_READS = [
        'Assistant/AssistantService.php' => ['toolSchemas' => ['PersonalActs::SETTINGS' => 'the list of names the model chooses from']],
        'Assistant/BallotTools.php' => ['runBoardChair' => ['BallotTools::PAGES' => 'reads the address of the page, not its title']],
        'Assistant/Brain/AgentQuestionBrain.php' => ['prompt' => ['AgentQuestionBrain::SPOKEN' => 'words for the model, not for a person']],
        'Assistant/Content/ContentTools.php' => ['range' => ['ContentTools::NUMBER_WORDS' => 'words that recognise a number'], 'count' => ['ContentTools::NUMBER_WORDS' => 'words that recognise a number']],
        'Assistant/Forms/FormFields.php' => [
            'byHand' => ['FormFields::FORMS' => 'reads the ids of the forms'],
            'raw' => ['FormFields::FORMS' => 'FormFields::fields sends each label through the call', 'FormFields::HINTS' => 'FormFields::fields sends each label through the call'],
            'refusal' => ['FormFields::FORMS' => 'reads the names of the fields'],
        ],
        'Assistant/Modes/ModeVoice.php' => ['marks' => ['ModeVoice::SPOKEN_MARKS' => 'the words a person says for a mark: recognition']],
        'Assistant/ModuleDocs.php' => [
            'modules' => ['ToolCatalog::TOOLKITS' => 'writes the English documents in docs/guides'],
            'document' => ['ModuleDocs::KIT_WORDS' => 'writes the English documents in docs/guides', 'ModuleDocs::SURFACE_GUIDES' => 'writes the English documents in docs/guides',
                'ModuleDocs::CLASS_WORDS' => 'writes the English documents in docs/guides', 'ModuleDocs::LEVEL_WORDS' => 'writes the English documents in docs/guides',
                'ModuleDocs::STATUS_WORDS' => 'writes the English documents in docs/guides'],
            'index' => ['ModuleDocs::SURFACE_GUIDES' => 'writes the English documents in docs/guides'],
        ],
        'Assistant/NodeAssistant.php' => ['save' => ['NodeAssistant::SECRET_NAME' => 'the name a stored key is kept under']],
        'Assistant/OneConversation.php' => ['blankLastUserTurn' => ['TurnRedactor::BALLOT' => 'the default of an argument; the method sends it through the call']],
        'Assistant/PersonalActs.php' => [
            'settingPlan' => ['PersonalActs::SETTINGS' => 'each name goes through the call in the same line'],
            'change' => ['PersonalActs::SETTINGS' => 'reads the kind and the field of a setting'],
            'settingKey' => ['PersonalActs::SETTING_WORDS' => 'the words a person says for a setting: recognition'],
            'settingValue' => ['PersonalActs::SETTINGS' => 'reads the kind of a setting'],
            'valueHelp' => ['PersonalActs::SETTINGS' => 'reads the kind of a setting'],
        ],
        'Assistant/SetupGuide.php' => ['asks' => ['SetupGuide::PHRASES' => 'the words that start the guide: recognition']],
        'Assistant/ThisItem.php' => ['sheet' => ['ThisItem::WORDS' => 'the kind of the item in the words for the model']],
        'Assistant/ToolCatalog.php' => [
            'all' => ['ToolCatalog::TOOLS' => 'the method sends the names through App\Support\Words'],
            'claimedBuilt' => ['ToolCatalog::TOOLS' => 'reads the ids of the tools'],
            'legacyRows' => ['ToolCatalog::TOOLS' => 'the method sends the names through App\Support\Words'],
            'personOff' => ['ToolCatalog::TOOLS' => 'reads the ids of the tools'],
            'listing' => ['ToolCatalog::TOOLKITS' => 'the method sends the names through App\Support\Words'],
        ],
        'Assistant/Voice/PersonalRoomVoice.php' => ['choice' => ['PersonalRoomVoice::BOX_WORDS' => 'the words a person says for this box: recognition']],
        'Assistant/VoiceCommands.php' => ['number' => ['VoiceCommands::NUMBERS' => 'words that recognise a number']],
        'Display/BoxCopies.php' => ['start' => ['BoxCopies::FOLDER' => 'the name of a folder on the disk']],
        'Display/DisplayActs.php' => ['layoutWord' => ['DisplayActs::LAYOUT_WORDS' => 'the words a person says for a layout: recognition'], 'layoutOf' => ['DisplayActs::LAYOUT_WORDS' => 'the words a person says for a layout: recognition']],
        'Display/Launcher.php' => ['pages' => ['Launcher::PAGES' => 'reads the address and the group of a page'], 'spoken' => ['Launcher::PAGES' => 'the words a person says for a page: recognition']],
        'Flows/Spoken/SpokenLexicon.php' => ['__construct' => ['VoiceFailures::SENTENCES' => 'reads the codes; VoiceFailures::sentence sends the text through the call']],
        'Routines/Pack/RoutinePack.php' => [
            'list' => ['RoutinePack::TEMPLATES' => 'the values a template starts with, which the person changes'],
            'filled' => ['RoutinePack::TEMPLATES' => 'the values a template starts with, which the person changes'],
            'check' => ['RoutineTools::ARGS' => 'reads the type of a value'],
        ],
        'Routines/RoutineTools.php' => ['cleanArgs' => ['RoutineTools::ARGS' => 'the method sends each label through the call']],
        'Routines/Steps/ToolStep.php' => ['clean' => ['RoutineTools::ARGS' => 'reads the names and the types of the values']],
        'Watches/WatchWords.php' => ['device' => ['WatchWords::VERBS' => 'the words a person says for a state: recognition']],
        'Workouts/ExerciseCatalogue.php' => ['all' => ['ExerciseCatalogue::ROWS' => 'the rows of the exercise list, kept as data']],
    ];

    /**
     * PHP allows no call in a constant, so the scan above leaves a constant alone. This test reads the
     * other side: the code that takes a text out of a constant sends it through the call.
     */
    public function test_a_text_kept_in_a_constant_is_read_through_the_call(): void
    {
        $bad = [];
        $used = [];
        foreach ((new SpokenText)->rawReads(SpokenText::files(base_path())) as $r) {
            $short = substr($r['path'], strlen('app/Services/'));
            if (isset(self::RAW_READS[$short][$r['fn']][$r['const']])) {
                $used[$short.':'.$r['fn'].' '.$r['const']] = true;

                continue;
            }
            $bad[] = $r['path'].':'.$r['line'].' '.$r['const'].' holds "'.mb_substr($r['text'], 0, 60).'"';
        }
        $this->assertSame([], array_values(array_unique($bad)), "These lines take English out of a constant and do not send it through __() or App\\Support\\Words::of():\n".implode("\n", $bad));

        $listed = [];
        foreach (self::RAW_READS as $short => $methods) {
            foreach ($methods as $fn => $constants) {
                foreach (array_keys($constants) as $const) {
                    $listed[] = $short.':'.$fn.' '.$const;
                }
            }
        }
        $this->assertSame([], array_values(array_diff($listed, array_keys($used))), 'A listed read finds nothing any more. Take it from the list.');
    }

    public function test_the_scan_of_constants_knows_a_read_through_the_call_from_a_raw_read(): void
    {
        $dir = sys_get_temp_dir().'/spoken_text_'.bin2hex(random_bytes(4));
        mkdir($dir);
        $file = $dir.'/A.php';
        file_put_contents($file, <<<'PHP'
            <?php
            class A {
                const NAMES = ['split' => 'side by side'];
                const CHANGED = 'It changed on another screen.';
                const CODES = ['a' => 'not_ready'];
                function good($k) { return __(self::NAMES[$k] ?? $k).__('It is :what.', ['what' => __(self::CHANGED)]).\App\Support\Words::of(self::NAMES).self::CODES[$k]; }
                function test($k) { return isset(self::NAMES[$k]) && $k === self::CHANGED; }
                function value($k) { return __('The layout is now :names.', ['names' => self::NAMES[$k]]); }
                function plain() { return ['error' => self::CHANGED]; }
            }
            PHP);
        try {
            $found = array_map(fn ($r) => $r['fn'].' '.$r['const'], (new SpokenText)->rawReads(['app/Services/Assistant/A.php' => $file]));
        } finally {
            unlink($file);
            rmdir($dir);
        }
        $this->assertSame(['value A::NAMES', 'plain A::CHANGED'], $found);
    }

    /** method => why the English comparison stays, by the path after app/Services/. */
    private const COMPARES = [
        'Assistant/OneConversation.php' => ['untitled' => 'a title made by a typed chat is English; the method reads the language of the person too'],
    ];

    /** An answer is said through the call, so a comparison with its English text is false in every other language. */
    public function test_no_answer_is_compared_with_its_english_text(): void
    {
        $tool = new SpokenText;
        $entries = json_decode((string) file_get_contents(base_path('lang/en.json')), true);
        $one = fn (string $body) => array_column($tool->compares('<?php class A { function f($saved, $t) { '.$body.' } }', $entries), 'text');
        $this->assertSame(['You have no timers.'], $one("return \$saved !== 'You have no timers.';"));
        $this->assertSame(['You have no timers.'], $one("return str_contains(\$t, 'You have no timers.');"));
        $this->assertSame([], $one("return \$saved !== __('You have no timers.') && \$t === 'not_ready';"));

        $bad = [];
        $used = [];
        foreach (SpokenText::files(base_path()) as $path => $file) {
            $short = substr($path, strlen('app/Services/'));
            foreach ($tool->compares((string) file_get_contents($file), $entries) as $f) {
                if (isset(self::COMPARES[$short][$f['fn']])) {
                    $used[$short.':'.$f['fn']] = true;

                    continue;
                }
                $bad[] = $path.':'.$f['line'].' '.$f['text'];
            }
        }
        $this->assertSame([], $bad, "These lines compare a text with an English sentence. Compare with __() of it:\n".implode("\n", $bad));
        $this->assertSame(['Assistant/OneConversation.php:untitled'], array_keys($used));
    }

    public function test_a_word_from_a_constant_is_said_in_the_language_of_the_reader(): void
    {
        app('translator')->addLines(['*.side by side' => 'XX-SPLIT', '*.one screen' => 'XX-ONE', '*.eight screens' => 'XX-EIGHT'], 'xx');
        $this->assertSame('side by side', ScreenLayouts::name('split'));
        app()->setLocale('xx');
        $this->assertSame('XX-SPLIT', ScreenLayouts::name('split'));
        $this->assertSame('The XX-EIGHT layout does not fit this screen. Each part would be too small to read. This screen fits: XX-ONE.', ScreenLayouts::tooLarge('eight', 400, 300));
    }

    public function test_a_time_and_a_day_are_said_in_the_language_of_the_reader(): void
    {
        $at = Carbon::parse('2026-12-03 19:05:00', 'UTC');
        app()->setLocale('en');
        $this->assertSame('7:05 PM', SpokenTime::time($at));
        $this->assertSame('Thursday December 3', SpokenTime::day($at));
        $this->assertSame('Thu 3 Dec 2026', SpokenTime::date($at, 'D j M Y'));

        app()->setLocale('de');
        $this->assertSame('19:05', SpokenTime::time($at));
        $this->assertStringContainsString('Donnerstag', SpokenTime::day($at));
        $this->assertStringNotContainsString('December', SpokenTime::day($at));
    }

    public function test_a_count_is_said_with_the_plural_form_of_the_reader(): void
    {
        // A language with its own order and three forms: the sentence and its words come from the catalogue only.
        app('translator')->addLines(['*.{1} :count minute|[2,*] :count minutes' => '{1} M1 :count|[2,4] M2 :count|[5,*] M5 :count'], 'xx');
        app()->setLocale('xx');
        foreach ([1 => 'M1 1', 3 => 'M2 3', 5 => 'M5 5'] as $n => $words) {
            $this->assertSame($words, TimerWords::say($n * 60));
        }
    }
}
