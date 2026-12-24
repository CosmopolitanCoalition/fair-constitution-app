<?php

namespace Tests\Feature;

use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\Voice\ApprovalWindow;
use App\Services\Assistant\Voice\CommandWords;
use App\Services\Assistant\Voice\PersonalRoomVoice;
use App\Services\Assistant\Voice\RoomVoice;
use App\Services\Assistant\Voice\SpokenConfirmation;
use App\Services\Assistant\VoiceCommands;
use App\Services\Flows\Spoken\SpokenAnswers;
use App\Services\Flows\Spoken\SpokenIntents;
use App\Services\Flows\Spoken\SpokenLexicon;
use App\Services\Timers\TimerWords;
use App\Services\Workouts\SpokenWorkout;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\Support\SpokenCommandBox;
use Tests\TestCase;

/**
 * What a person who speaks Spanish says to the box: tú, usted and the infinitive, words of Spain
 * and of Latin America. Every sentence of tests/fixtures/spanish_voice.txt goes through the same
 * code as in the voice route (ModeVoice, VoiceCommands, then the phrases of the tools), and the
 * command that answers is the one named beside it. The word lists are
 * resources/js/i18n/locales/es/c_spoken.json and c_flow.json.
 */
class SpanishVoiceTest extends TestCase
{
    use SpokenCommandBox;

    /** Words that agree with a talk but do not order an act. None of them may confirm one. */
    private const WEAK = ['vale', 'ok', 'okay', 'bueno', 'claro', 'claro que sí', 'por supuesto', 'ya', 'ya veo', 'eso', 'eso es', 'así es', 'bien', 'está bien',
        'muy bien', 'ajá', 'mm', 'mmm', 'eh', 'pues', 'si no', 'quizás', 'quizá', 'tal vez', 'puede ser', 'puede', 'creo que sí', 'supongo', 'supongo que sí',
        'a ver', 'entiendo', 'entendido', 'gracias', 'perfecto', 'genial', 'seguro', 'de acuerdo', 'correcto', 'listo', 'dale', 'venga', 'sí pero', 'sí y no',
        'sí o no', 'qué', 'cómo', 'espera', 'un momento', 'no sé', 'no', 'nada', 'aprobar qué', 'si', 'así', 'y sí'];

    /** @return list<array{by: string, act: string, tool: string, keep: bool, words: string}> */
    private static function sentences(): array
    {
        $out = [];
        foreach (file(base_path('tests/fixtures/spanish_voice.txt'), FILE_IGNORE_NEW_LINES) as $line) {
            if (trim($line) === '' || $line[0] === '#') {
                continue;
            }
            [$words, $by, $act] = array_pad(array_map('trim', explode('|', $line, 3)), 3, '');
            $keep = str_starts_with($words, '!');
            $tool = str_starts_with($by, '->') ? trim(substr($by, 2)) : '';
            $out[] = ['by' => $tool === '' ? $by : '', 'act' => $act, 'tool' => $tool, 'keep' => $keep, 'words' => ltrim($words, '!')];
        }

        return $out;
    }

    public function test_each_sentence_is_answered_by_its_own_command(): void
    {
        app()->setLocale('es');
        $ann = $this->person('ana@example.test');
        [, $keyId] = $this->voiceKey($ann);
        $uid = (string) $ann->id;
        // A tool answers with its name and runs nothing.
        $access = Mockery::mock(AssistantAccess::class)->makePartial();
        $access->shouldReceive('call')->andReturnUsing(fn () => ['allowed' => false, 'reason' => 'test', 'text' => '', 'permit' => null]);
        $wrong = [];
        $all = self::sentences();
        foreach ($all as $s) {
            if (! $s['keep']) {
                Cache::flush();
                DB::table('person_timers')->delete();
            }
            $by = $this->takes($ann, $keyId, $s['words']);
            $act = VoiceCommands::screenAct($uid);
            $tool = '';
            if ($by === null) {
                $this->app->instance(AssistantAccess::class, $access);
                $this->app->forgetInstance(AssistantService::class);
                $tool = (string) (app(AssistantService::class)->reply($uid, $s['words'])['tool'] ?? '');
                $this->app->forgetInstance(AssistantAccess::class);
            }
            $got = [$by ?? '', $tool, $s['act'] === '' ? '' : trim(($act['act'] ?? '').' '.($act['arg'] ?? ''))];
            if ($got !== [$s['by'], $s['tool'], $s['act']]) {
                $wrong[] = $s['words'].': wanted '.json_encode([$s['by'], $s['tool'], $s['act']], JSON_UNESCAPED_SLASHES).', got '.json_encode($got, JSON_UNESCAPED_SLASHES);
            }
        }
        $this->assertSame([], $wrong, implode("\n", $wrong));
        $this->assertGreaterThanOrEqual(300, count($all));
    }

    public function test_a_weak_word_confirms_no_act(): void
    {
        app()->setLocale('es');
        $lex = CommandWords::current();
        foreach (self::WEAK as $words) {
            $t = CommandWords::norm($words);
            foreach (['approve_yes', 'approve_clear_yes', 'confirm_yes', 'mail_reply_send', 'window_yes'] as $list) {
                $this->assertFalse($lex->is($list, $t), "\"$words\" is in the list $list");
            }
            $this->assertFalse(SpokenConfirmation::clearYes($t), $words);
            $this->assertNotTrue(ApprovalWindow::yesNo($words), $words);
            $this->assertFalse(SpokenLexicon::current()->is('act_yes', SpokenAnswers::norm($words)), "\"$words\" does an act of a guide");
        }
    }

    public function test_a_clear_word_confirms_and_a_clear_no_refuses(): void
    {
        app()->setLocale('es');
        $lex = CommandWords::current();
        foreach (['sí', 'Sí.', '¡Sí!', 'sí, confirmo', 'confirmo', 'confirme', 'apruebo', 'lo apruebo', 'apruébelo', 'sí, apruébalo'] as $yes) {
            $this->assertTrue(SpokenConfirmation::clearYes(CommandWords::norm($yes)), $yes);
        }
        foreach (['sí', 'sí, por favor', 'hazlo', 'hágalo', 'adelante', 'apruébalo', 'lo autorizo'] as $yes) {
            $this->assertTrue(ApprovalWindow::yesNo($yes), $yes);
        }
        foreach (['no', 'no, gracias', 'no lo hagas', 'no lo haga', 'cancela', 'recházalo', 'rechácelo', 'mejor no'] as $no) {
            $this->assertFalse(ApprovalWindow::yesNo($no), $no);
        }
        foreach (['sí', 'llama', 'sí, llama', 'llámala', 'llámalo', 'adelante'] as $yes) {
            $this->assertTrue($lex->is('confirm_yes', CommandWords::norm($yes)), $yes);
        }
        foreach (['no', 'no llames', 'no llame', 'mejor no', 'cancela'] as $no) {
            $this->assertTrue($lex->is('confirm_no', CommandWords::norm($no)), $no);
            $this->assertFalse($lex->is('confirm_yes', CommandWords::norm($no)), $no);
        }
        foreach (['envíalo', 'envíelo', 'mándalo', 'enviar la respuesta'] as $send) {
            $this->assertTrue($lex->is('mail_reply_send', CommandWords::norm($send)), $send);
        }
    }

    public function test_times_and_lengths(): void
    {
        app()->setLocale('es');
        foreach (['siete' => '19:00', 'las siete y media' => '19:30', 'siete y cuarto de la mañana' => '07:15', 'ocho menos cuarto' => '19:45', 'ocho menos diez' => '19:50',
            'seis de la tarde' => '18:00', 'mediodía' => '12:00', 'medianoche' => '00:00', 'doce de la noche' => '00:00', 'las siete y treinta y cinco' => '19:35',
            'cinco para las ocho' => '19:55', 'un cuarto para las ocho' => '19:45', 'las veintiuna treinta' => '21:30', 'mañana a las siete' => '07:00', '7 30' => '19:30'] as $words => $want) {
            $this->assertSame($want, TimerWords::clock($words, 'UTC')?->format('H:i'), $words);
        }
        foreach (['diez minutos' => 600, 'media hora' => 1800, 'un cuarto de hora' => 900, 'tres cuartos de hora' => 2700, 'una hora y media' => 5400, 'una hora y cuarto' => 4500,
            'dos minutos y medio' => 150, 'treinta y cinco segundos' => 35, 'una hora y veinte minutos' => 4800, 'veinticinco minutos' => 1500] as $words => $want) {
            $this->assertSame($want, TimerWords::duration($words), $words);
        }
    }

    public function test_the_words_of_a_room_and_of_a_workout(): void
    {
        app()->setLocale('es');
        foreach (['levanta la mano', 'levante la mano', 'pido la palabra', 'quiero hablar', 'quisiera hablar'] as $words) {
            $this->assertNotNull(RoomVoice::phrase(CommandWords::norm($words)), $words);
        }
        foreach (['enciende la cámara' => 'camera_on', 'apague la cámara' => 'camera_off', 'silencia mi micrófono' => 'mute', 'activa el micrófono' => 'unmute',
            'transmitir en vivo' => 'go_live', 'sal de la llamada' => 'leave', 'invita a un invitado' => 'invite', 'activa los subtítulos' => 'captions_on'] as $words => $act) {
            $this->assertSame($act, PersonalRoomVoice::phrase($words), $words);
        }
        foreach (['hecho' => 'done', 'terminé' => 'done', 'siguiente' => 'next', 'pausa' => 'pause', 'continúa' => 'resume', 'termina el entrenamiento' => 'end'] as $words => $act) {
            $this->assertSame($act, SpokenWorkout::act(CommandWords::norm($words)), $words);
        }
    }

    public function test_the_words_of_the_guides_and_of_the_room_loop(): void
    {
        app()->setLocale('es');
        $lex = SpokenLexicon::current();
        foreach (['siguiente' => 'next', 'continúe' => 'next', 'atrás' => 'back', 'repítelo' => 'repeat', 'otra vez' => 'repeat', 'para' => 'stop', 'detente' => 'stop',
            'salta este paso' => 'skip', 'ayuda' => 'help', 'desde el principio' => 'restart', 'por qué' => 'why'] as $words => $control) {
            $this->assertSame($control, $lex->control(SpokenAnswers::norm($words)), $words);
        }
        foreach (['quiero votar' => 'act ranked-ballot', 'quisiera votar' => 'act ranked-ballot', 'abre mi papeleta' => 'act ranked-ballot', 'muéstreme la boleta' => 'act ranked-ballot',
            'quiero emitir mi voto' => 'act ranked-ballot', 'quiero votar en el referéndum' => 'act vote-referendum', 'quiero apoyar a un candidato' => 'act endorse-candidate',
            'lee mi papeleta' => 'ballot ranked-ballot', 'léame mi boleta' => 'ballot ranked-ballot', 'emite mi voto' => 'ballot ranked-ballot',
            'qué puedo practicar' => 'list ', 'qué guías hay' => 'list ', 'continúa la guía' => 'resume ', 'sigue donde me quedé' => 'resume ',
            'quiero practicar cómo votar' => 'start ', 'enséñame a votar' => 'start ', 'empieza la guía de votar' => 'start ', 'cómo puedo votar' => 'start ',
            'muéstrame el calendario' => 'none ', 'enséñame las tareas' => 'none ', 'enséñeme mis notas' => 'none '] as $words => $want) {
            $got = SpokenIntents::parse($words);
            $this->assertSame($want, ($got['kind'] ?? 'none').' '.($got['flow'] ?? ''), $words);
        }
        $served = $lex->served();
        $this->assertEquals(json_decode((string) file_get_contents(base_path('voice-assistant/tests/fixtures/spoken_words_es.json')), true), $served,
            'the Spanish fixture of the voice loop tests is what the node serves');
        $heard = fn (string $kind, string $words): bool => preg_match('/'.$served['loop'][$kind].'/u', SpokenLexicon::plain($words)) === 1;
        foreach (['cancel' => ['para', 'cállate', 'basta', 'olvídalo', 'silencio'], 'learn' => ['aprende mi voz', 'registre mi voz'], 'dictate' => ['toma dictado', 'empieza a dictar'],
            'dictate_end' => ['termina el dictado', 'fin del dictado'], 'time' => ['¿Qué hora es?', 'dime la hora'], 'date' => ['¿Qué día es hoy?', '¿a qué fecha estamos?'],
            'workout' => ['hecho', 'siguiente', 'pausa', 'continúa']] as $kind => $said) {
            foreach ($said as $words) {
                $this->assertTrue($heard($kind, $words), "$kind: $words");
            }
        }
        foreach (['siguiente', 'alto el volumen', 'canciones', 'sube', 'sí', 'listo'] as $words) {
            $this->assertFalse($heard('cancel', $words), $words);
        }
    }

    public function test_dictation_starts_and_ends_in_spanish(): void
    {
        app()->setLocale('es');
        $ann = $this->person('ana@example.test');
        [, $keyId] = $this->voiceKey($ann);
        $turn = fn (string $w) => app(\App\Services\Assistant\Modes\ModeVoice::class)->turn((string) $ann->id, $keyId, $w);
        $on = $turn('modo dictado');
        $this->assertTrue($on['mode']['dictation']);
        $this->assertStringContainsString('terminar dictado', $on['reply']['text']);
        $this->assertTrue($turn('compra pan y leche')['dictated']);
        $this->assertFalse($turn('termina el dictado')['mode']['dictation']);
        $this->assertTrue($turn('modo dictado')['mode']['dictation']);
        $this->assertFalse($turn('end dictation')['mode']['dictation'], 'the words of the mode itself still end it');
    }
}
