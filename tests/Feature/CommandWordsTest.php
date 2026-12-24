<?php

namespace Tests\Feature;

use App\Services\Assistant\SetupGuide;
use App\Services\Assistant\ToolCatalog;
use App\Services\Assistant\Voice\CommandWords;
use App\Services\Assistant\Voice\PersonalRoomVoice;
use App\Services\Assistant\Voice\RoomVoice;
use App\Services\Flows\Find\FlowMatch;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\Spoken\SpokenAnswers;
use App\Services\Flows\Spoken\SpokenLexicon;
use App\Services\Flows\Spoken\SpokenWords;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Wave R, lane voice-commands. The words a person SAYS for a command outside a guided flow are
 * word lists of the catalogue c_spoken, read in the language of the person (CommandWords).
 *
 *   - the form of a list: entries, groups, optional words, {name}, {value}, tables
 *   - English reads as it did: the start phrases of the tools, the room words, the words of a
 *     time of day and of a day, the setup words
 *   - a temporary Spanish list is matched, and a list Spanish does not hold reads English
 *   - a guide answers to its Spanish names
 *   - the sentence that takes an act back is read by the command list of the same language
 *
 * Reads catalogue files only. No database. No translation is made.
 */
class CommandWordsTest extends TestCase
{
    private string $dir = '';

    protected function tearDown(): void
    {
        if ($this->dir !== '') {
            File::deleteDirectory($this->dir);
        }
        app()->setLocale('en');
        CommandWords::forget();
        SpokenLexicon::forget();
        parent::tearDown();
    }

    /** The catalogues of the box with a temporary Spanish catalogue of spoken words beside them. */
    private function spanish(array $lists): void
    {
        $this->dir = storage_path('framework/testing/command-words-'.uniqid());
        File::copyDirectory(resource_path('js/i18n/locales/en'), $this->dir.'/en');
        File::ensureDirectoryExists($this->dir.'/es');
        $keyed = [];
        foreach ($lists as $list => $text) {
            $keyed[CommandWords::key($list)] = $text;
        }
        file_put_contents($this->dir.'/es/'.CommandWords::CATALOGUE.'.json', json_encode($keyed, JSON_UNESCAPED_UNICODE));
        $this->app->instance(SpokenWords::class, new SpokenWords($this->dir));
        CommandWords::forget();
        SpokenLexicon::forget();
        app()->setLocale('es');
    }

    public function test_the_form_of_a_list(): void
    {
        $this->spanish([
            'tool_agenda' => '(qué|que) hay [para] hoy; mi semana',
            'thing_volume_set' => 'pon el volumen de {name} (a|en) {value}',
            'nav_pages' => '(correo|buzón)=inbox; tareas=tasks',
            'command_numbers' => 'cuarenta=40; (cien|ciento)=100',
            'thing_on' => '(enciende|prende) [el|la] {name}',
        ]);
        $es = CommandWords::current();
        $this->assertSame('es', $es->locale);
        $this->assertTrue($es->owns('tool_agenda'));
        $this->assertFalse($es->owns('tool_tasks'));
        // Every way an entry is said, with its spelling kept.
        $this->assertSame(['qué hay para hoy', 'qué hay hoy', 'que hay para hoy', 'que hay hoy', 'mi semana'], $es->said('tool_agenda'));
        $this->assertTrue($es->is('tool_agenda', 'que hay hoy'));
        $this->assertTrue($es->is('tool_agenda', 'qué hay para hoy'));
        $this->assertFalse($es->is('tool_agenda', 'what is on today'), 'a language that holds a list reads its own list only');
        $this->assertTrue($es->holds('tool_agenda', 'dime que hay hoy por favor'));
        $this->assertFalse($es->holds('tool_agenda', 'porque hay hoyos'));
        // {name}, and {name} with {value}: each language puts the places in its own order.
        $this->assertSame('lámpara', $es->name('thing_on', 'enciende la lámpara'));
        $this->assertNull($es->name('thing_on', 'turn on the lamp'));
        $this->assertSame(['name' => 'la cocina', 'value' => 'cuarenta'], $es->pair('thing_volume_set', 'pon el volumen de la cocina a cuarenta'));
        $this->assertNull($es->pair('thing_volume_set', 'pon el volumen'));
        // Tables: the words of the language, the value of the program.
        $this->assertSame('inbox', $es->value('nav_pages', 'buzón'));
        $this->assertSame(['correo', 'buzón'], $es->wordsFor('nav_pages', 'inbox'));
        $this->assertSame(100, $es->number('command_numbers', 'ciento'));
        $this->assertNull($es->number('command_numbers', 'forty'));
        // A sentence made from a list.
        $this->assertSame('enciende el horno', $es->sentence('thing_on', ['name' => 'horno']));
        // What was heard: letters of any language stay.
        $this->assertSame('enciende la lámpara', $es->heard('¡Enciende la lámpara!', 'command_lead', 'command_tail'));
        $this->assertSame('open my calendar', $es->heard("Please, open my calendar — for me.", 'command_lead', 'command_tail'), 'a list Spanish does not hold reads English');
    }

    public function test_english_reads_as_it_did(): void
    {
        $en = CommandWords::for('en');
        // The start phrases of the tools: the words that were written in the tool catalog.
        $tools = collect(ToolCatalog::all())->keyBy('id');
        $this->assertSame(['What is on today', 'What is my week'], $tools['agenda']['phrases']);
        $this->assertSame(['Summarize my inbox'], $tools['inbox_summary']['phrases']);
        $this->assertSame(['Call', 'Dial', 'Phone'], $tools['phone']['phrases']);
        $this->assertSame([], $tools['volume']['phrases']);
        $this->assertGreaterThanOrEqual(186, $tools->sum(fn ($t) => count($t['phrases'])));
        $this->assertSame($tools['agenda']['phrases'], collect(ToolCatalog::legacyRows())->keyBy('id')['agenda']['phrases']);
        // The words of a room.
        $this->assertSame('raise', RoomVoice::phrase('Please raise my hand.'));
        $this->assertSame('captions_on', RoomVoice::phrase('turn on the captions now'));
        $this->assertSame('join', RoomVoice::phrase('join the sitting call'));
        $this->assertNull(RoomVoice::phrase('raise my hands'));
        $this->assertTrue(PersonalRoomVoice::opens('Could you open up my personal room call'));
        $this->assertSame('allow_live', PersonalRoomVoice::phrase('let everyone broadcast this room again'));
        $this->assertSame('invite', PersonalRoomVoice::phrase('make me a guest link'));
        $this->assertSame('leave', PersonalRoomVoice::phrase('hang up'));
        $accounts = [['key' => 'yt', 'name' => 'My channel', 'service' => 'YouTube Live (RTMP)'], ['key' => 'fb', 'name' => 'Page', 'service' => 'Facebook']];
        $this->assertSame(['box', 'yt', 'fb'], PersonalRoomVoice::choice('yes all of them', $accounts));
        $this->assertSame(['box', 'yt'], PersonalRoomVoice::choice('everything except facebook', $accounts));
        $this->assertSame(['yt'], PersonalRoomVoice::choice('only on youtube', $accounts));
        $this->assertSame(['box'], PersonalRoomVoice::choice('just this box', $accounts));
        $this->assertNull(PersonalRoomVoice::choice('youtube and the weather', $accounts));
        // A time of day and a day.
        foreach (['half past seven' => '07:30', 'quarter to eight' => '07:45', 'a quarter past nine pm' => '21:15', '9am' => '09:00', '730pm' => '19:30',
            'seven thirty in the evening' => '19:30', 'noon' => '12:00', '12 noon' => '12:00', 'midnight' => '00:00', 'twenty one fifteen' => '21:15',
            'seven oh five' => '07:05', 'at 7 o clock' => '07:00', 'twenty minutes to six' => '05:40', 'ten till nine' => '08:50', 'forty five' => null,
            'half to seven' => null, 'fourty past nine' => '09:40'] as $said => $time) {
            $this->assertSame($time, SpokenAnswers::time($said), $said);
        }
        $this->assertSame(now('UTC')->toDateString(), SpokenAnswers::day('Today'));
        $this->assertSame(now('UTC')->addDay()->toDateString(), SpokenAnswers::day('tomorrow'));
        // An option, a number and a ranking.
        $this->assertSame(2, SpokenAnswers::number('I choose option number two'));
        $this->assertSame(2, SpokenAnswers::number('the second one'));
        $this->assertSame(['one', [2]], SpokenAnswers::option('the last one', ['Red', 'Green', 'Blue']));
        $this->assertSame(['one', [0, 2]], SpokenAnswers::options('red and blue', ['Red', 'Green', 'Blue']));
        $this->assertSame(['none', []], SpokenAnswers::option('not that', ['Red', 'Green', 'Blue']));
        $this->assertSame([1, 0], SpokenAnswers::names('I rank bee first and then ay', ['Sample candidate A', 'Sample candidate B'])['order']);
        // The setup words.
        $this->assertTrue(SetupGuide::asks('please help me set up'));
        $this->assertFalse(SetupGuide::asks('help me set upstairs lights'));
        $this->assertTrue(SetupGuide::about('i am setting up the box'));
        // Every list of the English catalogue holds an entry, and names one thing the code reads.
        $catalogue = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/'.CommandWords::CATALOGUE.'.json')), true);
        $this->assertGreaterThan(300, count($catalogue));
        foreach (array_keys($catalogue) as $key) {
            $this->assertStringStartsWith(CommandWords::PREFIX, $key);
            $this->assertNotSame([], $en->entries(substr($key, strlen(CommandWords::PREFIX))), $key);
        }
    }

    public function test_a_temporary_spanish_list_is_matched_and_a_list_spanish_does_not_hold_reads_english(): void
    {
        $this->spanish([
            'tool_agenda' => '(qué|que) hay [para] hoy; mi semana',
            'room_raise' => '(levanta|levantar|levanto) [la|mi] mano; quiero hablar',
            'command_lead' => 'por favor; puedes',
            'room_tail' => 'por favor; ahora',
            'day_today' => 'hoy',
            'time_noon' => 'mediodía; al mediodía',
            'time_numbers' => 'una=1; dos=2; siete=7; (treinta|trenta)=30',
            'time_half' => 'media',
            'time_past' => 'y',
            'time_to' => 'menos',
            'answer_last' => '[la|el] (última|último) [opción]',
            'setup_help' => 'ayúdame a configurar; (sigue|continúa) [con] la configuración',
            'names_add_task' => 'añadir una tarea; una tarea; tarea; pendiente',
            'keywords_add_task' => 'quehacer; recordatorio',
        ]);
        // The start phrases of a tool are the Spanish list. A tool with no Spanish list keeps the English one.
        $tools = collect(ToolCatalog::all())->keyBy('id');
        $this->assertSame(['qué hay para hoy', 'qué hay hoy', 'que hay para hoy', 'que hay hoy', 'mi semana'], $tools['agenda']['phrases']);
        $this->assertSame(['Summarize my inbox'], $tools['inbox_summary']['phrases']);
        // The words of a room.
        $this->assertSame('raise', RoomVoice::phrase('Por favor, levanta la mano ahora'));
        $this->assertSame('raise', RoomVoice::phrase('¡Quiero hablar!'));
        $this->assertNull(RoomVoice::phrase('raise my hand'), 'Spanish holds its own list for this act');
        $this->assertSame('mute', RoomVoice::phrase('mute me'), 'a list Spanish does not hold reads English');
        // A day, a time, an option.
        $this->assertSame(now('UTC')->toDateString(), SpokenAnswers::day('hoy'));
        $this->assertNull(SpokenAnswers::day('today'));
        $this->assertSame('12:00', SpokenAnswers::time('al mediodía'));
        $this->assertSame('07:30', SpokenAnswers::time('media y siete'));
        $this->assertSame('06:30', SpokenAnswers::time('treinta menos siete'));
        $this->assertSame('07:30', SpokenAnswers::time('siete treinta'));
        $this->assertSame(['one', [2]], SpokenAnswers::option('la última', ['Rojo', 'Verde', 'Azul']));
        // The setup words.
        $this->assertTrue(SetupGuide::asks('por favor continúa con la configuración'));
        $this->assertFalse(SetupGuide::asks('help me set up'));
        // A guide answers to its Spanish names. A guide with no Spanish list keeps the names of its file.
        $words = $this->app->make(SpokenWords::class);
        $defs = $this->app->make(FlowRegistry::class);
        $task = $defs->get('add-task');
        $this->assertNotNull($task);
        $this->assertSame(['añadir una tarea', 'una tarea', 'tarea', 'pendiente'], FlowMatch::listed('add-task', $task, 'names', $words));
        $this->assertSame(['quehacer', 'recordatorio'], FlowMatch::listed('add-task', $task, 'keywords', $words));
        $this->assertContains('pendiente', FlowMatch::names('add-task', $task, $words));
        $this->assertNotContains('to do', FlowMatch::names('add-task', $task, $words));
        $petition = $defs->get('sign-petition');
        $this->assertNotNull($petition);
        $this->assertSame($petition['spoken_names'], FlowMatch::listed('sign-petition', $petition, 'names', $words));
        // English reads the guide file, and the English catalogue holds the same lists for the translation run.
        app()->setLocale('en');
        $this->assertSame($task['spoken_names'], FlowMatch::listed('add-task', $task, 'names', $words));
        $this->assertSame($task['spoken_names'], CommandWords::for('en', $words)->words('names_add_task'));
        $this->assertSame($task['keywords'], CommandWords::for('en', $words)->words('keywords_add_task'));
    }

    public function test_the_sentence_that_takes_an_act_back_is_read_by_the_command_list_of_the_language(): void
    {
        $check = function (CommandWords $lists): int {
            $catalogue = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/'.CommandWords::CATALOGUE.'.json')), true);
            $seen = 0;
            foreach (array_keys($catalogue) as $key) {
                $list = substr($key, strlen(CommandWords::PREFIX));
                if (! str_starts_with($list, 'undo_') || in_array($list, ['undo_message_words', 'undo_action_words', 'undo_page_step'], true)) {
                    continue;
                }
                $command = substr($list, strlen('undo_'));
                $named = str_contains(implode(';', $lists->entries($list)), '{name}');
                $said = $lists->sentence($list, $named ? ['name' => 'kitchen 40'] : []);
                $this->assertNotSame('', $said, $list);
                $this->assertTrue($named ? $lists->name($command, $said) === 'kitchen 40' : $lists->is($command, $said), $list.': "'.$said.'" is read by '.$command);
                $seen++;
            }

            return $seen;
        };
        $this->assertGreaterThanOrEqual(20, $check(CommandWords::for('en')));
        $this->assertSame('turn on the kitchen lights', CommandWords::for('en')->sentence('undo_thing_on', ['name' => 'kitchen lights']));
        $this->assertSame('set the volume to 40', CommandWords::for('en')->sentence('undo_sound_set', ['name' => '40']));
    }
}
