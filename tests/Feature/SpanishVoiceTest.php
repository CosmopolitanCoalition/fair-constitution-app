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

    public function test_the_words_of_a_clip_a_post_a_vote_and_a_goodbye(): void
    {
        app()->setLocale('es');
        $content = \App\Services\Assistant\Content\ContentTools::class;
        foreach ([
            'corta los primeros 30 segundos' => [0.0, 30.0], 'los 30 primeros segundos' => [0.0, 30.0], 'los treinta primeros segundos' => [0.0, 30.0], 'los 30 segundos iniciales' => [0.0, 30.0],
            'el primer minuto' => [0.0, 60.0], 'el primer medio minuto' => [0.0, 30.0], 'los primeros cuarenta y cinco segundos' => [0.0, 45.0],
            'los últimos dos minutos' => [480.0, 600.0], 'los dos últimos minutos' => [480.0, 600.0], 'el último minuto' => [540.0, 600.0], 'los 30 segundos finales' => [570.0, 600.0], 'el minuto final' => [540.0, 600.0],
            'haz un clip de 1:00 a 1:30' => [60.0, 90.0], 'desde 1:00 hasta 1:30' => [60.0, 90.0], 'entre 1:00 y 1:30' => [60.0, 90.0],
            'desde el segundo 10 hasta el segundo 40' => [10.0, 40.0], 'del segundo 10 al 40' => [10.0, 40.0], 'del minuto 1 al 2' => [60.0, 120.0], 'entre el minuto uno y el minuto dos' => [60.0, 120.0],
            'del segundo 30 al minuto 2' => [30.0, 120.0], 'del segundo 30 a 2 minutos' => [30.0, 120.0], 'del minuto 1 a 90s' => [60.0, 90.0], 'del minuto 1:20 al 1:40' => [80.0, 100.0], 'de 10 a 40 segundos' => [10.0, 40.0],
        ] as $said => $range) {
            $this->assertSame($range, $content::range($said, 600.0), $said);
        }
        $this->assertNull($content::range('haz un clip de mi video', 600.0));
        $this->assertSame(120.0, $content::timeOf('minuto 2'));
        foreach (['un video corto' => 'short', 'un clip corto vertical' => 'short', 'corta un clip vertical' => 'vertical', 'un clip cuadrado' => 'square', 'formato original' => 'clip', 'corta esto' => null] as $said => $shape) {
            $this->assertSame($shape, $content::shape($said, false), $said);
        }
        $this->assertSame('fr', $content::languageIn('traduce al francés los subtítulos en inglés')['code']);
        $this->assertSame('de', $content::languageIn('traduzca la transcripción al alemán')['code']);

        $publish = \App\Services\Assistant\Publish\PublishTools::class;
        $day = fn (int $n) => now('UTC')->addDays($n)->toDateString();
        foreach ([
            'mañana a las 9' => $day(1).' 09:00', 'mañana a las 9 de la noche' => $day(1).' 21:00', 'mañana por la tarde a las 5' => $day(1).' 17:00', 'pasado mañana a las 9' => $day(2).' 09:00',
            'mañana a las 12 de la noche' => $day(1).' 00:00', 'mañana al mediodía' => $day(1).' 12:00', 'hoy a las 21:30' => $day(0).' 21:30', 'el 20 de enero de 2030 a las 9' => '2030-01-20 09:00', '5/1/2030 a las 10:00' => '2030-01-05 10:00',
        ] as $said => $at) {
            $this->assertSame($at, $publish::readTime($said, 'UTC')?->format('Y-m-d H:i'), $said);
        }
        $this->assertSame('Friday 19:30', $publish::readTime('el viernes que viene a las 7:30 de la tarde', 'UTC')?->format('l H:i'));
        $this->assertSame('20 January 09:00', $publish::readTime('el 20 de enero a las 9', 'UTC')?->format('j F H:i'));
        $this->assertSame('5 March 16:30', $publish::readTime('5 de marzo a las 4:30 de la tarde', 'UTC')?->format('j F H:i'));
        $this->assertSame($day(1).' 07:30', $publish::readTime('mañana a las 7 y media', 'UTC')?->format('Y-m-d H:i'));
        $this->assertSame($day(1).' 20:45', $publish::readTime('mañana a las nueve menos cuarto de la noche', 'UTC')?->format('Y-m-d H:i'));
        $this->assertSame($day(0).' 21:00', $publish::readTime('hoy a las 9 p. m.', 'UTC')?->format('Y-m-d H:i'));
        $this->assertSame('20 January 21:00', $publish::readTime('el 20 de enero a las 9 de la noche', 'UTC')?->format('j F H:i'));
        $this->assertSame('20 January 09:30', $publish::readTime('a las 9 y media del 20 de enero', 'UTC')?->format('j F H:i'));
        foreach (['mañana de 9 a 10', 'mañana a las 9 o a las 10', 'dentro de 2 horas', 'el viernes por la noche'] as $said) {
            $this->assertNull($publish::readTime($said, 'UTC'), $said.': a time that is not read is asked again');
        }
        // The name of the platform stands between the post and its time.
        $after = new \ReflectionMethod($publish, 'timeAfter');
        $tools = app($publish);
        $this->assertSame('para mañana a las 9', $after->invoke($tools, 'Programa la publicación de Facebook para mañana a las 9', 'facebook', 'UTC'));
        $this->assertSame('pasado mañana a las 9', $after->invoke($tools, 'programe la publicación «Feria» en Instagram pasado mañana a las 9.', 'instagram', 'UTC'));
        $this->assertNull($after->invoke($tools, 'programa la publicación de Facebook para el primer lunes de enero a las 9', 'facebook', 'UTC'));

        $ballot = \App\Services\Assistant\BallotTools::class;
        foreach (['voto que sí' => 'yes', 'voto a favor' => 'yes', 'vota no' => 'no', 'voto en contra' => 'no', 'no voto a favor' => null, 'si puedes' => null] as $said => $vote) {
            $this->assertSame($vote, $ballot::yesOrNo('', $said), $said);
        }
        // What is read as a vote is not kept in the conversation, with or without the accent.
        foreach (['Voto a favor en el referéndum', 'en el referéndum voto en contra', 'vota sí en el referendum'] as $said) {
            $this->assertTrue(\App\Services\Assistant\TurnRedactor::isBallot($said), $said);
        }
        $this->assertFalse(\App\Services\Assistant\TurnRedactor::isBallot('¿Cuándo es el referéndum?'));
        $ana = [['id' => 'a', 'name' => 'Ana Primero'], ['id' => 'b', 'name' => 'Luis Vega']];
        $this->assertSame(['b'], $ballot::inOrder('primero pon a Vega', $ana), 'a word of a request is not a part of a name');

        $lex = CommandWords::current();
        foreach (['adiós', 'hasta luego', 'cuelgue', 'eso es todo'] as $bye) {
            $this->assertTrue($lex->is('phone_goodbye', $bye), $bye);
        }
        $this->assertSame(['cumpleaño', 'madre'], \App\Services\Assistant\Memory\KeywordRecall::words('¿Cuándo es el cumpleaños de mi madre?'));
        $deck = '/'.CommandWords::BEFORE.$lex->rawPart('publish_deck_about').'\s+(.+)$/isu';
        $this->assertSame(1, preg_match($deck, 'Haz una presentación sobre el huerto del barrio', $m));
        $this->assertSame('el huerto del barrio', $m[1]);
        $this->assertTrue($lex->holdsRaw('publish_from_note', 'Haga una presentación a partir de mi última nota'));
        $this->assertFalse($lex->holdsRaw('publish_from_note', 'Haz una presentación sobre las notas del colegio'));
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
