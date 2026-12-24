<?php

namespace Tests\Feature;

use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\BallotTools;
use App\Services\Assistant\Content\ContentTools;
use App\Services\Assistant\Memory\KeywordRecall;
use App\Services\Assistant\Modes\ModeVoice;
use App\Services\Assistant\Publish\PublishTools;
use App\Services\Assistant\TurnRedactor;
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
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\SpokenCommandBox;
use Tests\TestCase;

/**
 * What a person says to the box in Spanish, Portuguese, French and Italian: the informal form, the
 * polite form and the infinitive, with the words of the countries. For each language two fixtures
 * stand in tests/fixtures/spoken_voice:
 *
 *   <language>.txt   sentences, each with the command that answers. Every one goes through the same
 *                    code as in the voice route (ModeVoice, VoiceCommands, then the phrases of the tools).
 *   <language>.php   words with their meaning: weak words, a clear yes, times, lengths, rooms, guides, clips,
 *                    posts and ballots.
 *
 * The word lists are resources/js/i18n/locales/<language>/c_spoken.json and c_flow.json. A new
 * language is two fixtures and one line in languages().
 */
class SpokenLanguagesTest extends TestCase
{
    use SpokenCommandBox;

    /** @return array<string, array{0: string}> */
    public static function languages(): array
    {
        return ['Spanish' => ['es'], 'Portuguese' => ['pt'], 'French' => ['fr'], 'Italian' => ['it']];
    }

    /** @return array<string, mixed> the words of a language with their meaning */
    private function words(string $locale): array
    {
        app()->setLocale($locale);

        return (require base_path("tests/fixtures/spoken_voice/$locale.php"))(fn (int $n): string => now('UTC')->addDays($n)->toDateString());
    }

    /** @return list<array{by: string, act: string, tool: string, keep: bool, words: string}> */
    private static function sentences(string $locale): array
    {
        $out = [];
        foreach (file(base_path("tests/fixtures/spoken_voice/$locale.txt"), FILE_IGNORE_NEW_LINES) as $line) {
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

    /** Every pair of a table is read by $read. All wrong ones are named at once. */
    private function reads(array $table, callable $read, string $what): void
    {
        $this->assertNotSame([], $table, $what);
        $wrong = [];
        foreach ($table as $said => $want) {
            $got = $read((string) $said);
            if ($got !== $want) {
                $wrong[] = "$said: wanted ".json_encode($want).', got '.json_encode($got);
            }
        }
        $this->assertSame([], $wrong, $what.":\n".implode("\n", $wrong));
    }

    /** The same answer for a list of words. */
    private function all(array $said, callable $read, mixed $want, string $what): void
    {
        $this->reads(array_fill_keys($said, $want), $read, $what);
    }

    #[DataProvider('languages')]
    public function test_each_sentence_is_answered_by_its_own_command(string $locale): void
    {
        app()->setLocale($locale);
        $ann = $this->person('ana@example.test');
        [, $keyId] = $this->voiceKey($ann);
        $uid = (string) $ann->id;
        // A tool answers with its name and runs nothing.
        $access = Mockery::mock(AssistantAccess::class)->makePartial();
        $access->shouldReceive('call')->andReturnUsing(fn () => ['allowed' => false, 'reason' => 'test', 'text' => '', 'permit' => null]);
        $wrong = [];
        $all = self::sentences($locale);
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

    #[DataProvider('languages')]
    public function test_a_weak_word_confirms_no_act(string $locale): void
    {
        $weak = $this->words($locale)['weak'];
        $this->assertGreaterThanOrEqual(40, count(array_unique($weak)));
        $lex = CommandWords::current();
        $wrong = [];
        foreach ($weak as $words) {
            $t = CommandWords::norm($words);
            foreach (['approve_yes', 'approve_clear_yes', 'confirm_yes', 'mail_reply_send', 'window_yes'] as $list) {
                if ($lex->is($list, $t)) {
                    $wrong[] = "\"$words\" is in the list $list";
                }
            }
            if (SpokenConfirmation::clearYes($t) || ApprovalWindow::yesNo($words) === true) {
                $wrong[] = "\"$words\" confirms an act";
            }
            if (SpokenLexicon::current()->is('act_yes', SpokenAnswers::norm($words)) || SpokenAnswers::actYes($words)) {
                $wrong[] = "\"$words\" does an act of a guide";
            }
        }
        $this->assertSame([], $wrong, implode("\n", $wrong));
    }

    #[DataProvider('languages')]
    public function test_a_clear_word_confirms_and_a_clear_no_refuses(string $locale): void
    {
        $w = $this->words($locale);
        $lex = CommandWords::current();
        $in = fn (string $list): callable => fn (string $said): bool => $lex->is($list, CommandWords::norm($said));
        $this->all($w['clear_yes'], fn ($s) => SpokenConfirmation::clearYes(CommandWords::norm($s)), true, 'a clear yes');
        $this->all($w['window_yes'], ApprovalWindow::yesNo(...), true, 'a yes in the approval window');
        $this->all($w['window_no'], ApprovalWindow::yesNo(...), false, 'a no in the approval window');
        $this->all($w['confirm_yes'], $in('confirm_yes'), true, 'a yes to a call');
        $this->all($w['confirm_no'], $in('confirm_no'), true, 'a no to a call');
        $this->all($w['confirm_no'], $in('confirm_yes'), false, 'a no to a call is no yes');
        $this->all($w['send'], $in('mail_reply_send'), true, 'send the reply');
        $this->all(array_merge($w['window_no'], $w['confirm_no']), fn ($s) => $lex->is('mail_reply_send', CommandWords::norm($s)) || SpokenAnswers::actYes($s), false, 'a no sends nothing');
    }

    #[DataProvider('languages')]
    public function test_times_and_lengths(string $locale): void
    {
        $w = $this->words($locale);
        $this->reads($w['clock'], fn ($s) => TimerWords::clock(CommandWords::norm($s), 'UTC')?->format('H:i'), 'a time of day');
        $this->reads($w['length'], fn ($s) => TimerWords::duration(CommandWords::norm($s)), 'a length of time');
    }

    #[DataProvider('languages')]
    public function test_the_words_of_a_room_and_of_a_workout(string $locale): void
    {
        $w = $this->words($locale);
        $this->reads($w['civic_room'], RoomVoice::phrase(...), 'a civic room');
        $this->reads($w['own_room'], PersonalRoomVoice::phrase(...), 'a room of a person');
        $this->reads($w['workout'], fn ($s) => SpokenWorkout::act(CommandWords::norm($s)), 'a workout');
    }

    #[DataProvider('languages')]
    public function test_the_words_of_the_guides_and_of_the_room_loop(string $locale): void
    {
        $w = $this->words($locale);
        $lex = SpokenLexicon::current();
        $this->reads($w['guide'], SpokenAnswers::control(...), 'a control word of a guide');
        $this->reads($w['intents'], function (string $s): string {
            $got = SpokenIntents::parse($s);

            return ($got['kind'] ?? 'none').' '.($got['flow'] ?? '');
        }, 'the words that open a guide');
        $served = $lex->served();
        $this->assertEquals(json_decode((string) file_get_contents(base_path("voice-assistant/tests/fixtures/spoken_words_$locale.json")), true), $served,
            "voice-assistant/tests/fixtures/spoken_words_$locale.json is what the node serves to the voice loop");
        $heard = fn (string $kind, string $s): bool => preg_match('/'.$served['loop'][$kind].'/u', SpokenLexicon::plain($s)) === 1;
        foreach ($w['loop'] as $kind => $said) {
            $this->all($said, fn ($s) => $heard($kind, $s), true, "the room loop: $kind");
        }
        $this->all($w['no_cancel'], fn ($s) => $heard('cancel', $s), false, 'a command is no cancel word');
    }

    #[DataProvider('languages')]
    public function test_the_words_of_a_clip_and_a_post(string $locale): void
    {
        $w = $this->words($locale);
        $this->reads($w['clip'], fn ($s) => ContentTools::range($s, 600.0), 'the part of a video');
        $this->reads($w['clip_time'], ContentTools::timeOf(...), 'a place in a video');
        $this->reads($w['shape'], fn ($s) => ContentTools::shape($s, false), 'the shape of a clip');
        $this->reads($w['language'], fn ($s) => ContentTools::languageIn($s)['code'] ?? null, 'a language');
        $written = fn (string $s): ?string => PublishTools::readTime($s, 'UTC')?->format('Y-m-d H:i l');
        $wrong = [];
        foreach ($w['when'] as $said => $want) {
            $at = PublishTools::readTime((string) $said, 'UTC');
            if ($want === null ? $at !== null : ! in_array($want, [$at?->format('Y-m-d H:i'), $at?->format('l H:i'), $at?->format('j F H:i')], true)) {
                $wrong[] = "$said: wanted ".json_encode($want).', got '.json_encode($written((string) $said));
            }
        }
        $this->assertSame([], $wrong, "the time of a post:\n".implode("\n", $wrong));
        // The name of the platform stands between the post and its time.
        $after = new \ReflectionMethod(PublishTools::class, 'timeAfter');
        foreach ($w['post'] as [$said, $platform, $want]) {
            $this->assertSame($want, $after->invoke(app(PublishTools::class), $said, $platform, 'UTC'), $said);
        }
        $lex = CommandWords::current();
        $deck = new \ReflectionMethod(PublishTools::class, 'aboutIn');
        $this->assertSame($w['deck'][1], $deck->invoke(null, $w['deck'][0]));
        $this->all($w['from_note'], fn ($s) => $lex->holdsRaw('publish_from_note', $s), true, 'from a note');
        $this->all($w['not_from_note'], fn ($s) => $lex->holdsRaw('publish_from_note', $s), false, 'a word like a note');
    }

    #[DataProvider('languages')]
    public function test_a_spoken_ballot_choice_is_read_and_never_kept(string $locale): void
    {
        $w = $this->words($locale);
        $lex = CommandWords::current();
        $this->reads($w['referendum'], fn ($s) => BallotTools::yesOrNo('', $s), 'a yes or a no to a question');
        $this->assertGreaterThanOrEqual(12, count($w['not_kept']));
        $this->all($w['not_kept'], fn ($s) => TurnRedactor::isBallot($s), true, 'a ballot choice');
        $this->all($w['kept'], fn ($s) => TurnRedactor::isBallot($s), false, 'no ballot choice');
        // Every word that is read as a vote, with every word for the question, before it and after it.
        $said = [];
        foreach ($lex->words('ballot_question_words') as $question) {
            foreach (array_merge($lex->words('referendum_yes'), $lex->words('referendum_no'), $lex->words('ballot_yes_no')) as $vote) {
                array_push($said, "$vote $question", "$question $vote");
            }
        }
        // Every way a person ranks, approves, reads or casts a ballot, with a name in the place of the name.
        $lists = json_decode((string) file_get_contents(base_path("resources/js/i18n/locales/$locale/c_flow.json")), true);
        foreach (['ballot_rank', 'mark_approve'] as $list) {
            foreach (SpokenLexicon::entries((string) ($lists['spoken_words_'.$list] ?? '')) as $entry) {
                foreach (CommandWords::expand($entry) as $form) {
                    if ($list === 'ballot_rank') {
                        $said[] = str_replace('{name}', 'Maria', $form);
                    }
                }
            }
        }
        $this->all($said, fn ($s) => TurnRedactor::isBallot($s), true, 'a word that counts as a vote');
        [$words, $names, $order] = $w['not_a_name'];
        $people = array_map(fn ($n, $i) => ['id' => (string) $i, 'name' => $n], $names, array_keys($names));
        $this->assertSame(array_map('strval', $order), BallotTools::inOrder($words, $people), 'a word of a request is not a part of a name');
    }

    #[DataProvider('languages')]
    public function test_a_goodbye_and_the_words_that_are_remembered(string $locale): void
    {
        $w = $this->words($locale);
        $this->all($w['goodbye'], fn ($s) => CommandWords::current()->is('phone_goodbye', CommandWords::norm($s)), true, 'a goodbye');
        $this->assertSame($w['recall'][1], KeywordRecall::words($w['recall'][0]));
    }

    #[DataProvider('languages')]
    public function test_dictation_starts_and_ends(string $locale): void
    {
        $w = $this->words($locale)['dictation'];
        $ann = $this->person('ana@example.test');
        [, $keyId] = $this->voiceKey($ann);
        $turn = fn (string $said) => app(ModeVoice::class)->turn((string) $ann->id, $keyId, $said);
        $on = $turn($w['on']);
        $this->assertTrue($on['mode']['dictation']);
        $this->assertStringContainsString($w['hint'], $on['reply']['text']);
        $this->assertTrue($turn($w['words'])['dictated']);
        $this->assertFalse($turn($w['off'])['mode']['dictation']);
        $this->assertTrue($turn($w['on'])['mode']['dictation']);
        $this->assertFalse($turn('end dictation')['mode']['dictation'], 'the words of the mode itself still end it');
    }
}
