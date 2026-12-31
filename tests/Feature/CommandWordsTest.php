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
 *   - the commands of class 5 (tasks, texts, timers, watches, screens, music, memory, forms) match a
 *     temporary Spanish list, and the ways of matching a list hold (match, matches, after, swap)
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

    /** Speech to text writes "30" where the list says "thirty" (a test on a box, 2026-12-31). */
    public function test_a_number_in_figures_matches_the_word_of_the_list(): void
    {
        $en = \App\Services\Assistant\Voice\CommandWords::for('en');
        $this->assertTrue($en->isWithNumber('player_forward', 'forward 30 seconds'));
        $this->assertTrue($en->isWithNumber('player_forward', 'forward thirty seconds'));
        $this->assertTrue($en->isWithNumber('player_rewind', 'go back 30 seconds'));
        $this->assertFalse($en->isWithNumber('player_forward', 'forward 20 seconds'));
        $this->assertTrue(\App\Services\Assistant\Voice\CommandWords::for('es')->isWithNumber('player_forward', 'adelanta 30 segundos'));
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
            'time_after_hour' => '{minutes} y {hour}',
            'time_before_hour' => '{minutes} menos {hour}',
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

    public function test_the_ways_of_matching_a_list_with_named_places(): void
    {
        $this->spanish([
            'thing_move' => 'mueve [la] {name} (a|al) {day}; {day} [para] {name}',
            'thing_days' => 'hoy=today; (mañana|manana)=tomorrow',
            'thing_say' => 'di a {name} que {value}; di {value}',
            'thing_alarm' => 'quita [el] {name}temporizador',
            'thing_am' => 'de la mañana; de la madrugada',
        ]);
        $es = CommandWords::current();
        $day = ['day' => 'thing_days'];
        $this->assertSame(['name' => 'compra', 'day' => 'mañana'], $es->match('thing_move', 'mueve la compra a mañana', $day));
        $this->assertSame(['day' => 'hoy', 'name' => 'compra'], $es->match('thing_move', 'hoy para compra', $day), 'each language orders its places');
        $this->assertNull($es->match('thing_move', 'mueve la compra a jueves', $day), 'a place with a table takes the words of the table only');
        // Words as they were typed keep their letters and marks.
        $this->assertSame(['name' => 'Ana', 'value' => 'Llego Tarde, 5 min'], $es->match('thing_say', 'Di a Ana, que: Llego Tarde, 5 min', raw: true));
        $this->assertNull($es->match('thing_say', 'Di a Ana que llego'), 'plain words are lower case');
        $this->assertSame([['name' => 'ana', 'value' => 'ya'], ['value' => 'a ana que ya']], $es->matches('thing_say', 'di a ana que ya'));
        $this->assertSame(['value' => 'ya'], $es->match('thing_say', 'por favor di ya', anywhere: true));
        $this->assertNull($es->match('thing_say', 'por favor di ya'));
        // A place that touches a word may be empty.
        $this->assertSame('', $es->match('thing_alarm', 'quita el temporizador')['name'] ?? '');
        $this->assertNotNull($es->match('thing_alarm', 'quita el temporizador'));
        $this->assertSame('pasta', $es->match('thing_alarm', 'quita el pasta temporizador')['name']);
        // An entry at the start with the words after it, and an entry taken out or replaced.
        $this->assertSame(['name' => 'a', 'day' => 'hoy', 'rest' => 'por favor'], $es->after('thing_move', 'mueve a a hoy por favor', $day));
        $this->assertSame('7 #am hoy', $es->swap('thing_am', '7 de la mañana hoy', '#am'));
        $this->assertSame('7', $es->swap('thing_am', '7 de la madrugada'));
        $this->assertSame('tomorrow', $es->heldValue('thing_days', 'lo haré mañana por la tarde'));
        $this->assertNull($es->heldValue('thing_days', 'mañanas'));
    }

    public function test_the_other_spoken_commands_match_a_temporary_spanish_list(): void
    {
        $this->spanish([
            'timer_start' => '(pon|inicia) un temporizador de {length} [para] {name}; (pon|inicia) un temporizador de {length}',
            'length_ones' => 'uno=1; dos=2; cinco=5; diez=10', 'length_tens' => 'veinte=20; treinta=30',
            'length_units' => '(segundo|segundos)=1; (minuto|minutos)=60; (hora|horas)=3600',
            'length_and' => 'y', 'length_and_half' => 'y media', 'length_a' => 'un; una', 'length_half_of' => 'media {unit}',
            'time_am' => 'de la mañana', 'time_pm' => 'de la tarde; de la noche', 'day_tomorrow' => 'mañana', 'day_today' => 'hoy',
            'watch_lead' => 'avísame; dime', 'watch_lead_only' => 'avísame',
            'watch_when' => '{lead} (cuando|si) {rest}',
            'watch_device' => '(el|la) {name} {verb}; {verb} (el|la) {name}',
            'watch_verbs' => '(se abre|abre)=open; se cierra=closed; se enciende=on; se apaga=off; se bloquea=locked; se desbloquea=unlocked',
            'watch_tail_hold' => '{name} durante [más de] {length}',
            'watch_threshold' => '[la|el] {name} {way} [de] {amount}', 'watch_ways' => '(sube|pasa)=above; baja=below',
            'watch_units' => '(por ciento)=%; (grado|grados)=degrees',
            'task_add' => '(añade|agrega) una tarea {name}', 'task_title_day' => '{name} para {day}',
            'task_days' => 'hoy=today; mañana=tomorrow', 'task_lead' => 'por favor', 'task_tail' => 'por favor; gracias',
            'layout_set' => '[pon] pantalla {layout}', 'layout_words' => 'dividida=split; cuádruple=quad',
            'tile_place' => 'pon {name} en [la] (pantalla|ventana) {tile}', 'tile_numbers' => 'uno=1; dos=2',
            'brain_to' => 'cambia a [el|la] {name}', 'brain_carry' => 'y (sigue|continúa)',
            'workout_done' => 'hecho; listo', 'workout_pause' => 'pausa',
            'repeater_through' => 'envía mis transmisiones por {name}',
            'memory_remember' => '(recuerda|acuérdate de) que {name}', 'memory_know' => 'qué sabes de {name}; qué sabes',
            'memory_kind_person' => 'mi (esposa|marido|madre|padre)',
            'item_this' => 'esto; esta (petición|ley)', 'item_about' => '(qué es|explica) {this}',
            'page_open' => '(abre|muestra) [mi|el] {name}', 'page_words' => 'calendario=calendar; correo=mail',
            'page_article' => 'mi; el; la', 'page_noun' => 'página',
            'form_sign' => 'firma {this}', 'form_this_petition' => 'esto; esta petición',
            'form_endorse_this' => 'apoyo {this} porque {value}; apoyo {this}', 'form_this_bill' => 'esto; esta ley',
            'comms_mail' => '(envía|escribe) un correo a {name} (diciendo|que diga) {value}',
            'mark_words' => 'nueva línea=line; coma=comma; punto=stop',
            'setting_names' => 'tema=theme; idioma=language', 'setting_themes' => 'oscuro=dark; claro=light',
            'approve_clear_yes' => 'sí confirmo; confirmo',
            'mode_leave' => 'sal de este modo',
        ]);
        // Lengths of time, times of day and timers.
        $timer = \App\Services\Timers\TimerWords::class;
        $this->assertSame(600, $timer::duration('diez minutos'));
        $this->assertSame(1500, $timer::duration('veinte cinco minutos'));
        $this->assertSame(5400, $timer::duration('una hora y media'));
        $this->assertSame(1800, $timer::duration('media hora'));
        $this->assertNull($timer::duration('ten minutes'), 'Spanish holds its own words of a length');
        $this->assertSame('07:00', $timer::clock('7 de la mañana', 'UTC')->format('H:i'));
        $this->assertSame('19:00', $timer::clock('7 de la tarde', 'UTC')->format('H:i'));
        $this->assertSame(now('UTC')->addDay()->format('Y-m-d').' 07:00', $timer::clock('mañana 7 de la mañana', 'UTC')->format('Y-m-d H:i'));
        // Watches.
        $watch = \App\Services\Watches\WatchWords::parse('avísame cuando la puerta se abre');
        $this->assertSame(['puerta', 'device', 'open'], [$watch['subject'], $watch['kind'], $watch['state_word']]);
        $watch = \App\Services\Watches\WatchWords::parse('dime si se cierra la ventana durante más de diez minutos');
        $this->assertSame(['ventana', 'closed', 600], [$watch['subject'], $watch['state_word'], $watch['hold_seconds']]);
        $watch = \App\Services\Watches\WatchWords::parse('avísame si la temperatura baja de 5 grados');
        $this->assertSame(['temperatura', 'below', 5.0], [$watch['subject'], $watch['condition'], (float) $watch['threshold']]);
        $this->assertNull(\App\Services\Watches\WatchWords::parse('tell me when the door opens'));
        $this->assertTrue(\App\Services\Assistant\Voice\PhraseOrder::clearlyAsksForWatch('avísame cuando llueve'));
        // Tasks, screens, the brain, a workout, a repeater.
        $task = \App\Services\Assistant\SpokenTasks::addTitle('por favor añade una tarea comprar leche para mañana');
        $this->assertStringContainsString('comprar leche', json_encode($task, JSON_UNESCAPED_UNICODE));
        $acts = \App\Services\Display\DisplayActs::class;
        $this->assertSame('split', $acts::layoutOf('dividida'));
        $this->assertSame(['what' => 'el calendario', 'tile' => 2], $acts::words('pon el calendario en la pantalla dos')[1]);
        $this->assertSame(['target' => 'claude', 'carry' => true], \App\Services\Assistant\Brain\BrainSwitch::parse('cambia a claude y sigue'));
        $this->assertSame('done', \App\Services\Workouts\SpokenWorkout::act('listo'));
        $this->assertSame(['through', 'la caja azul'], \App\Services\Broadcast\SpokenRepeater::parse('envía mis transmisiones por la caja azul'));
        // Memory: the fact keeps its letters.
        $memory = \App\Services\Assistant\Memories::class;
        $this->assertSame(['act' => 'remember', 'rest' => 'Ana vive en Roma'], $memory::phrase('Recuerda que Ana vive en Roma.'));
        $this->assertSame(['act' => 'know', 'rest' => 'Ana'], $memory::phrase('¿Qué sabes de Ana?'));
        $this->assertSame('person', $memory::guessKind('Mi esposa es Ana'));
        // The item in front, the pages, a form, a mail, dictated marks, a setting, a clear yes.
        $this->assertSame('about', \App\Services\Assistant\ThisItem::intent('¿Qué es esta petición?'));
        $this->assertSame(['page' => 'calendario'], \App\Services\Devices\ScreenActs::words('abre mi calendario'));
        $this->assertSame('workspace-calendar', \App\Services\Devices\ScreenPages::find('mi calendario')['id'] ?? null);
        $this->assertNotNull(\App\Services\Devices\ScreenPages::find('calendar'), 'the English names of the registry still find a page');
        $forms = \App\Services\Assistant\Forms\FormTools::class;
        $this->assertSame('F-IND-010', $forms::actOn('Firma esta petición', ['kind' => 'petition', 'id' => 'x'])['form_id'] ?? null);
        $this->assertSame(['subject_type' => 'bill', 'statement' => 'Limpia el Río'], $forms::actOn('Apoyo esta ley porque Limpia el Río', ['kind' => 'bill', 'id' => 'x'])['values'] ?? null);
        $this->assertSame(['to' => 'Ana', 'subject' => '', 'body' => 'Llego Tarde'], \App\Services\Assistant\CommsTools::words('draft_mail', 'Envía un correo a Ana diciendo Llego Tarde'));
        $this->assertSame("hola, Ana\nadiós.", \App\Services\Assistant\Modes\ModeVoice::marks('hola coma Ana nueva línea adiós punto'));
        $this->assertSame('theme', \App\Services\Assistant\PersonalActs::settingKey('Tema'));
        $this->assertSame('theme', \App\Services\Assistant\PersonalActs::settingKey('theme'), 'a model names a setting in English');
        $this->assertSame('dark', \App\Services\Assistant\PersonalActs::settingValue('theme', 'Oscuro'));
        $this->assertTrue(\App\Services\Assistant\Voice\SpokenConfirmation::clearYes('sí confirmo'));
        $this->assertFalse(\App\Services\Assistant\Voice\SpokenConfirmation::clearYes('tal vez'));
    }

    public function test_a_ballot_choice_and_a_secret_in_another_language_are_not_kept(): void
    {
        $redact = \App\Services\Assistant\TurnRedactor::class;
        $this->assertFalse($redact::isBallot('voto por Ana'), 'English lists only');
        $this->spanish([
            'ballot_words' => '(voto|votaré) por; (primera|segunda) opción', 'ballot_rank_words' => 'ordeno; mi papeleta', 'ballot_place_words' => 'primero; segundo',
            'ballot_question_words' => 'referéndum; referendo', 'ballot_yes_no' => 'sí; no',
            'secret_names' => 'contraseña', 'secret_names_common' => 'clave; código', 'secret_is' => 'es',
            'item_kinds' => '(proyecto de ley|ley)=bill; caso=case; (elección|elecciones)=election; organización=organization; comunidad=community', 'item_of' => 'de; llamada', 'page_article' => 'el; la; mi', 'the_my_our' => 'el; la; mi',
        ]);
        foreach (['Voto por Ana', 'Ana es mi primera opción', 'Ordeno Ana primero', 'En el referéndum digo que sí'] as $said) {
            $this->assertTrue($redact::isBallot($said), $said);
        }
        // The English rules run in every language. Other words are kept.
        $this->assertTrue($redact::isBallot('I vote for Ana'));
        $this->assertFalse($redact::isBallot('¿Cuándo es la votación?'));
        $this->assertSame('mi contraseña es '.$redact::MARK, $redact::text('mi contraseña es Secreto9'));
        $this->assertSame('la clave es '.$redact::MARK, $redact::text('la clave es 1234'));
        $this->assertSame('una clave de lectura', $redact::text('una clave de lectura'));
        $this->assertSame('my password is '.$redact::MARK, $redact::text('my password is Hunter2'));
        $this->assertSame('esclavel es una flor', $redact::text('esclavel es una flor'));
        // An item by its kind: a kind of more than one word is read.
        $items = \App\Services\Devices\NamedItems::class;
        $this->assertSame(['kind' => 'bill', 'name' => 'vivienda', 'full' => 'vivienda'], $items::parse('el proyecto de ley de vivienda'));
        $this->assertSame('community', $items::parse('la comunidad de Riverton')['kind']);
    }

    public function test_english_text_with_an_owner_ending_keeps_its_kind(): void
    {
        $this->assertSame('person', \App\Services\Assistant\Memories::guessKind("My wife's birthday is in May"));
        $this->assertSame('preference', \App\Services\Assistant\Memories::guessKind("I don't like fish"));
        $this->assertSame('routine', \App\Services\Assistant\Memories::guessKind('We run on each Monday morning'));
        $this->assertSame('fact', \App\Services\Assistant\Memories::guessKind('The box is blue'));
    }

    public function test_a_yes_a_no_a_clip_a_post_and_a_service_match_a_temporary_spanish_list(): void
    {
        $window = \App\Services\Assistant\Voice\ApprovalWindow::class;
        $content = \App\Services\Assistant\Content\ContentTools::class;
        $publish = \App\Services\Assistant\Publish\PublishTools::class;
        $guides = \App\Services\Integrations\ConnectGuides::class;
        $ballot = \App\Services\Assistant\BallotTools::class;
        // English reads as it did.
        $this->assertTrue($window::yesNo('Yes, please.'));
        $this->assertFalse($window::yesNo('Don’t do it!'));
        $this->assertNull($window::yesNo('yes and no'));
        $this->assertSame([0.0, 30.0], $content::range('cut the first 30 seconds of it'));
        $this->assertSame([60.0, 90.0], $content::range('from 1:00 to 1:30'));
        $this->assertSame([10.0, 70.0], $content::range('the closing words are the final minute', 70.0));
        $this->assertSame('vertical', $content::shape('a portrait clip', true));
        $this->assertSame('es', $content::languageIn('translate it into Spanish')['code']);
        $this->assertSame('12:00', $publish::readTime('tomorrow at noon', 'UTC')->format('H:i'));
        $this->assertSame('09:00', $publish::readTime("Friday 9 o'clock", 'UTC')->format('H:i'));
        $this->assertSame(now('UTC')->addDays(2)->toDateString().' 09:00', $publish::readTime('the day after tomorrow at 9', 'UTC')->format('Y-m-d H:i'));
        $this->assertSame('20 January 09:00', $publish::readTime('January 20 at 9', 'UTC')->format('j F H:i'));
        // The day and the hour in either order. The small word before the hour tells "9 January at 20" from "at 9 on January 20".
        foreach (['noon january 20', 'at noon on 20 january', '20 january at noon'] as $said) {
            $this->assertSame('20 January 12:00', $publish::readTime($said, 'UTC')?->format('j F H:i'), $said);
        }
        $this->assertSame('20 January 09:30', $publish::readTime('9:30 on January 20th', 'UTC')?->format('j F H:i'));
        $this->assertSame('20 January 21:00', $publish::readTime('20 January 9pm', 'UTC')?->format('j F H:i'));
        $this->assertSame('20 January 09:00', $publish::readTime('at 9 january 20', 'UTC')?->format('j F H:i'));
        $this->assertSame('20 January 09:00', $publish::readTime('9am January 20', 'UTC')?->format('j F H:i'));
        $this->assertSame('2030-01-20', $publish::readTime('January 20 2030', 'UTC')?->format('Y-m-d'), 'a year is no hour');
        $this->assertSame('9 January 20:00', $publish::readTime('9 January at 20', 'UTC')?->format('j F H:i'));
        $this->assertSame('2030-01-20 15:00', $publish::readTime('January 20, 2030 at 15:00', 'UTC')?->format('Y-m-d H:i'));
        $this->assertSame([60.0, 120.0], $content::range('from minute 1 to minute 2'));
        $this->assertSame([60.0, 90.0], $content::range('from minute 1 to 90s'));
        $this->assertSame([60.0, 120.0], $content::range('from minute 1 to 2m'));
        $this->assertSame('facebook', $guides::asked('Can you please connect our Facebook page for me'));
        $this->assertSame('stripe', $guides::asked('help me to connect Stripe'));
        $this->assertSame(['stripe', 'riverside choir'], $guides::askedFor('connect Stripe for Riverside Choir please'));
        $this->assertSame('yes', $ballot::yesOrNo('', 'I say yes'));
        $this->assertNull($ballot::yesOrNo('', 'I say nothing'));

        $this->spanish([
            'window_yes' => 'sí; si; claro; (adelante|hazlo)', 'window_no' => 'no; no gracias; cancela',
            'clip_time_words' => '(primer|primeros)=first; (último|últimos)=last; (segundo|segundos)=seconds; (minuto|minutos)=minutes; (hora|horas)=hours; (de|desde)=from; (a|hasta)=to; y=and',
            'clip_numbers' => 'dos=2; treinta=30', 'clip_shapes' => '(corto|breve)=short; vertical=vertical; cuadrado=square; clip=clip', 'clip_shapes_alone' => 'original=clip',
            'translate_into' => 'al; a', 'project_this' => 'esto; este proyecto',
            'publish_when_words' => 'hoy=today; mañana=tomorrow; lunes=monday; martes=tuesday; miércoles=wednesday; jueves=thursday; viernes=friday; sábado=saturday; domingo=sunday; enero=january; febrero=february; marzo=march; abril=april; mayo=may; junio=june; julio=july; agosto=august; septiembre=september; octubre=october; noviembre=november; diciembre=december; próximo=next; de la mañana=am; de la tarde=pm; mediodía=12:00; medianoche=00:00; (a las|al|el|de|a la)=-',
            'connect_lead' => 'por favor; quiero; por favor ayúdame a', 'connect_ask' => '(conecta|conectar|vincula) [mi|la|el] {name}', 'connect_tail' => 'por favor', 'connect_services' => '(página|cuenta) de facebook=facebook',
            'referendum_yes' => 'sí', 'referendum_no' => 'no', 'phone_goodbye' => 'adiós',
        ]);
        $this->assertTrue($window::yesNo('¡Sí!'));
        $this->assertTrue($window::yesNo('Adelante'));
        $this->assertFalse($window::yesNo('No, gracias.'));
        $this->assertNull($window::yesNo('yes'), 'Spanish holds its own words of a yes');
        $this->assertSame([0.0, 30.0], $content::range('corta los primeros 30 segundos'));
        $this->assertSame([40.0, 70.0], $content::range('los últimos treinta segundos', 70.0));
        $this->assertSame([60.0, 90.0], $content::range('desde 1:00 hasta 1:30'));
        $this->assertSame([60.0, 90.0], $content::range('from 1:00 to 1:30'), 'a model gives its words in English');
        $this->assertSame(120.0, $content::timeOf('2 minutos'));
        $this->assertSame('short', $content::shape('un vídeo breve', false));
        $this->assertSame('vertical', $content::shape('portrait', false), 'a value of a model');
        $this->assertSame('fr', $content::languageIn('traduce los subtítulos al francés')['code']);
        $this->assertSame('fr', $content::language('Francés')['code']);
        $tomorrow = now('UTC')->addDay()->toDateString();
        $this->assertSame($tomorrow.' 09:00', $publish::readTime('mañana a las 9 de la mañana', 'UTC')->format('Y-m-d H:i'));
        $this->assertSame($tomorrow.' 12:00', $publish::readTime('mañana al mediodía', 'UTC')->format('Y-m-d H:i'));
        $this->assertSame('Friday 19:30', $publish::readTime('el viernes a las 7:30 de la tarde', 'UTC')->format('l H:i'));
        $this->assertSame($tomorrow.' 09:00', $publish::readTime('tomorrow at 9', 'UTC')->format('Y-m-d H:i'), 'a model gives its words in English');
        $this->assertNull($publish::readTime('pronto', 'UTC'));
        $this->assertSame('facebook', $guides::asked('Por favor conecta mi página de Facebook'));
        $this->assertSame('stripe', $guides::asked('conecta stripe'), 'the English name of a service that the Spanish list does not hold');
        $this->assertSame('facebook', $guides::asked('por favor ayúdame a conectar la página de Facebook'), 'the longest entry is taken off first');
        $this->assertNull($guides::asked('conecta mis zapatos'));
        $this->assertSame('yes', $ballot::yesOrNo('', 'digo que sí'));
        $this->assertSame('no', $ballot::yesOrNo('no', ''));
    }

    /** One reader of what was heard drops an apostrophe and another writes a space for it. A list with one is matched in both. */
    public function test_a_word_with_an_apostrophe_is_matched_with_and_without_a_space(): void
    {
        $this->spanish([
            'thing_screen' => "(éteins|coupe) l'écran", 'thing_named' => "allume l'{name}", 'thing_days' => "aujourd'hui=today", 'thing_pair' => "mets l'écran {name} à {value}",
        ]);
        $es = CommandWords::current();
        foreach (["Éteins l'écran", 'éteins l’écran', 'éteins l écran', 'éteins lécran'] as $said) {
            $this->assertTrue($es->is('thing_screen', CommandWords::norm($said)), $said);
        }
        $this->assertSame('ampoule', $es->name('thing_named', 'allume l ampoule'));
        foreach (['aujourdhui', 'aujourd hui'] as $said) {
            $this->assertSame('today', $es->value('thing_days', $said));
        }
        $this->assertSame(['name' => 'gauche', 'value' => 'dix'], $es->pair('thing_pair', 'mets l écran gauche à dix'));
        $this->assertSame('today 9', $es->canonical('thing_days', "aujourd’hui 9"));
    }

    /** Japanese, Chinese and Thai write no space between words, and Hindi and Thai write vowel signs. */
    public function test_a_language_with_no_space_between_words_is_matched(): void
    {
        $this->spanish([
            'thing_on' => '{name}を(つけて|オンにして)', 'thing_agenda' => '今日の予定[を](教えて|見せて)', 'thing_lead' => 'ねえ', 'thing_tail' => 'ください',
            'thing_volume_set' => '{name}の音量を{value}にして', 'thing_days' => '明日=tomorrow', 'thing_hindi' => 'मेरी सूची दिखाओ', 'thing_hold' => 'เปิดไฟ',
            'tool_agenda' => '今日の予定[を](教えて|見せて)', 'window_yes' => 'はい; да',
        ]);
        $w = CommandWords::current();
        $this->assertSame('台所の電気', $w->name('thing_on', '台所の電気をつけて'));
        $this->assertSame('電気', $w->name('thing_on', '電気を オンにして'), 'speech to text may write a space');
        $this->assertTrue($w->is('thing_agenda', '今日の予定教えて'));
        $this->assertSame(['今日の予定を教えて', '今日の予定を見せて', '今日の予定教えて', '今日の予定見せて'], $w->said('thing_agenda'));
        $this->assertSame(['name' => '居間', 'value' => '四十'], $w->pair('thing_volume_set', '居間の音量を四十にして'));
        $this->assertSame('今日の予定教えて', $w->withoutTail('thing_tail', $w->withoutLead('thing_lead', 'ねえ今日の予定教えてください')));
        $this->assertTrue($w->holds('thing_hold', 'ช่วยเปิดไฟหน่อย'));
        $this->assertSame('tomorrow', $w->heldValue('thing_days', 'これは明日です'));
        $this->assertStringContainsString('tomorrow 9', (string) preg_replace('/ +/', ' ', $w->canonical('thing_days', '明日9')));
        // The router of the typed and the spoken words keeps the vowel signs.
        $normalize = new \ReflectionMethod(\App\Services\Assistant\AssistantService::class, 'normalize');
        $service = (new \ReflectionClass(\App\Services\Assistant\AssistantService::class))->newInstanceWithoutConstructor();
        $this->assertTrue($w->is('thing_hindi', $normalize->invoke($service, 'मेरी सूची दिखाओ!')));
        $this->assertSame('whats on', CommandWords::norm("What's on?"));
        // The box does not take its own voice for a yes, in any script.
        $own = \App\Services\Assistant\Voice\OwnSpeech::class;
        $this->assertTrue(\App\Services\Assistant\Voice\ApprovalWindow::yesNo('Да.'));
        $own::remember('u-1', 'Скажите да или нет');
        $this->assertTrue($own::echoes('u-1', 'да'));
        $this->assertFalse($own::echoes('u-1', 'конечно'));
        $own::remember('u-1', '「はい」と言ってください');
        $this->assertTrue($own::echoes('u-1', 'はい'));
        $this->assertSame(4, $own::count('Скажите да или нет'));
        // The name of a device keeps its letters.
        $this->assertSame('lámpara del salón', \App\Services\Integrations\DeviceActions::plainName('Lámpara del Salón'));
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
