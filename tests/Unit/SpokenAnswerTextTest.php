<?php

namespace Tests\Unit;

use App\Models\Election;
use App\Services\Assistant\Community\BillStatus;
use App\Services\Assistant\Community\MyCases;
use App\Services\Assistant\ThisItem;
use App\Services\Timers\TimerWords;
use App\Support\SpokenCodes;
use App\Support\SpokenTime;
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
        foreach ((new ReflectionClass(Election::class))->getConstants() as $name => $kind) {
            if (str_starts_with($name, 'KIND_') && is_string($kind)) {
                $words[] = Election::kindLabel($kind);
            }
        }
        $this->assertGreaterThan(120, count($words));
        $entries = json_decode((string) file_get_contents(base_path('lang/en.json')), true);
        $this->assertSame([], array_values(array_unique(array_filter($words, fn ($w) => ! array_key_exists($w, $entries)))));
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
