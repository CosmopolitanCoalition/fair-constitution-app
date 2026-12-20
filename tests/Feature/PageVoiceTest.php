<?php

namespace Tests\Feature;

use App\Services\Assistant\Approvals;
use App\Services\Assistant\Voice\PageVoice;
use App\Services\Assistant\VoiceCommands;
use App\Services\Flows\Spoken\SpokenLexicon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane V1 (W-0973): the voice commands of the page in front.
 *
 *   - A room display reports the labelled controls of its page. A command acts only on a name the
 *     page reported: press, open, tab, set, focus, next, "what can I say here".
 *   - Words that name no control are no command here. They go on.
 *   - A secret field takes no value by voice. A ballot page is sealed: no control and no text.
 *   - A control that files is pressed only after the approval card is approved, once.
 *
 * Runs on the sqlite fixture connection. No model, no outside service.
 */
class PageVoiceTest extends TestCase
{
    private string $uid;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('assistant_approvals');
        Schema::dropIfExists('users');
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->string('locale')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_12_09_120000_create_assistant_approvals_table', '2026_12_13_130000_assistant_approvals_carry_a_tool',
            '2026_12_23_160000_assistant_approvals_carry_a_seal'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->uid = (string) Str::uuid();
        DB::table('users')->insert(['id' => $this->uid, 'name' => 'Ann', 'email' => 'ann@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        SpokenLexicon::forget();
    }

    protected function tearDown(): void
    {
        SpokenLexicon::forget();
        parent::tearDown();
    }

    /** The page in front, as a room display reports it. */
    private function page(array $controls, string $path = '/legislature/bills/1', bool $sealed = false): void
    {
        Cache::put('jarvis:ui:'.$this->uid, ['path' => $path, 'title' => 'Bill 12 - Statecraft', 'text' => 'The text of the bill.',
            'voice' => PageVoice::clean(['sealed' => $sealed, 'controls' => $controls], $path)], 60);
        Cache::forget('jarvis:act:'.$this->uid);
    }

    /** The act the display was sent, decoded, or null. */
    private function sent(): ?array
    {
        $a = Cache::get('jarvis:act:'.$this->uid);

        return is_array($a) && $a['act'] === 'page' ? json_decode((string) $a['arg'], true) : null;
    }

    private function say(string $words): ?string
    {
        Cache::forget('jarvis:act:'.$this->uid);

        return app(PageVoice::class)->handle($this->uid, $words);
    }

    private const BILL = [
        ['n' => 'Text', 'k' => 'tab'], ['n' => 'Amendments', 'k' => 'tab'], ['n' => 'Votes', 'k' => 'tab'],
        ['n' => 'Add a comment', 'k' => 'button'], ['n' => 'Endorse this bill', 'k' => 'act'],
        ['n' => 'Sponsor: Ann Lee', 'k' => 'link'], ['n' => 'Comment', 'k' => 'field'], ['n' => 'Show history', 'k' => 'choice'],
        ['n' => 'Access key', 'k' => 'secret'], ['n' => 'Amendment 3 by Omar Diaz', 'k' => 'row'], ['n' => 'Amendment 4 by Ann Lee', 'k' => 'row'],
        ['n' => 'Older', 'k' => 'link', 'x' => true],
    ];

    public function test_a_command_acts_on_a_control_of_the_page_in_front_by_its_name(): void
    {
        $this->page(self::BILL);
        $this->assertSame('', $this->say('Press add a comment.'));
        $this->assertSame(['press', 'add a comment', 'button'], [$this->sent()['verb'], $this->sent()['name'], $this->sent()['kind']]);
        $this->assertSame('', $this->say('Go to the amendments tab'));
        $this->assertSame(['press', 'amendments', 'tab'], [$this->sent()['verb'], $this->sent()['name'], $this->sent()['kind']]);
        $this->assertSame('', $this->say('open the votes tab'));
        $this->assertSame('votes', $this->sent()['name']);
        // Words only one control holds name it.
        $this->assertSame('', $this->say('Open amendment 3'));
        $this->assertSame(['press', 'amendment 3 by omar diaz', 'row'], [$this->sent()['verb'], $this->sent()['name'], $this->sent()['kind']]);
        // Words two controls hold are asked back. Nothing is pressed.
        $this->assertStringContainsString('amendment 3 by omar diaz', (string) $this->say('press amendment'));
        $this->assertNull($this->sent());
        // A field is set to the value as it was said.
        $this->assertSame('', $this->say('Set comment to I support Section 2'));
        $this->assertSame(['set', 'comment', 'I support Section 2'], [$this->sent()['verb'], $this->sent()['name'], $this->sent()['value']]);
        $this->assertSame('', $this->say('set show history to on'));
        $this->assertSame(['set', 'show history', 'choice', 'on'], [$this->sent()['verb'], $this->sent()['name'], $this->sent()['kind'], $this->sent()['value']]);
        $this->assertStringContainsString('comment', (string) $this->say('set comment'));
        $this->assertNull($this->sent(), 'a field with no value is not set');
        // The focus, and the control the page marks as next.
        $this->assertSame('', $this->say('focus on the comment field'));
        $this->assertSame(['focus', 'comment'], [$this->sent()['verb'], $this->sent()['name']]);
        $this->assertSame('', $this->say('next page'));
        $this->assertSame(['press', 'older'], [$this->sent()['verb'], $this->sent()['name']]);
        // The names of the page are said. A secret field is not named.
        $help = (string) $this->say('What can I say here?');
        $this->assertStringContainsString('amendments', $help);
        $this->assertStringNotContainsString('access key', $help);
    }

    public function test_words_that_name_no_control_go_on_and_a_page_that_is_not_seen_takes_none(): void
    {
        $this->page(self::BILL);
        foreach (['open the garage door', 'set the volume to fifty', 'press play', 'show my calendar', 'add a task buy milk', 'what is the weather'] as $words) {
            $this->assertNull($this->say($words), $words);
            $this->assertNull($this->sent(), $words);
        }
        Cache::forget('jarvis:ui:'.$this->uid);
        $this->assertNull($this->say('press add a comment'));
        $this->assertNotSame('', (string) $this->say('what can I say here'));
        $this->assertNull($this->sent());
    }

    public function test_a_secret_field_takes_no_value_and_a_ballot_page_is_sealed(): void
    {
        $this->page(self::BILL);
        $said = (string) $this->say('set access key to hunter2');
        $this->assertStringContainsString('access key', $said);
        $this->assertStringNotContainsString('hunter2', $said);
        $this->assertNull($this->sent(), 'no value of a secret field is sent to a screen');
        $this->assertStringNotContainsString('hunter2', json_encode(Cache::get('jarvis:act:'.$this->uid)));

        // A ballot page is sealed by its address, whatever the display reports.
        $path = '/elections/'.Str::uuid().'/ranked-ballot';
        $clean = PageVoice::clean(['sealed' => false, 'controls' => [['n' => 'Move Omar Diaz up', 'k' => 'button']]], $path);
        $this->assertTrue($clean['sealed']);
        Cache::put('jarvis:ui:'.$this->uid, ['path' => $path, 'title' => 'Ballot', 'text' => '1. Omar Diaz 2. Ann Lee', 'voice' => $clean], 60);
        $this->assertTrue(PageVoice::sealed(Cache::get('jarvis:ui:'.$this->uid)));
        $read = app(VoiceCommands::class)->handle($this->uid, 'read this page');
        $this->assertIsString($read);
        $this->assertStringNotContainsString('Omar', $read, 'a ballot page is not read aloud');
        $this->assertSame(strtolower(basename(dirname($path))), PageVoice::ballotInFront($this->uid));
        // What a display may report: a name and a known kind. Anything else is dropped.
        $clean = PageVoice::clean(['controls' => [['n' => 'Save', 'k' => 'button', 'href' => 'https://example.org'], ['n' => 'X', 'k' => 'script'], ['n' => '   ', 'k' => 'link'], 'text']]);
        $this->assertSame([['n' => 'save', 'k' => 'button']], $clean['controls']);
    }

    public function test_a_control_that_files_is_pressed_only_after_the_card_is_approved_and_once(): void
    {
        $this->page(self::BILL);
        $said = (string) $this->say('Press endorse this bill');
        $this->assertStringContainsString('endorse this bill', $said);
        $this->assertSame('focus', $this->sent()['verb'], 'the words alone move the focus and press nothing');
        $card = DB::table('assistant_approvals')->where('user_id', $this->uid)->sole();
        $this->assertSame(['page', 'pending', 'normal'], [$card->kind, $card->status, $card->risk]);
        $this->assertNull($card->tool);
        $pages = app(PageVoice::class);
        Cache::forget('jarvis:act:'.$this->uid);
        $pages->due($this->uid);
        $this->assertNull($this->sent(), 'a card that waits presses nothing');
        // The person approves the card (on the screen, or by the spoken "approve" of the voice key).
        $this->assertSame('Approved.', app(Approvals::class)->spoken($this->uid, 'approve'));
        $pages->due($this->uid);
        $this->assertSame(['press', 'endorse this bill', true], [$this->sent()['verb'], $this->sent()['name'], $this->sent()['ok']]);
        Cache::forget('jarvis:act:'.$this->uid);
        $pages->due($this->uid);
        $this->assertNull($this->sent(), 'the press is sent once');

        // A card that is refused presses nothing.
        $this->say('press endorse this bill');
        $second = DB::table('assistant_approvals')->where('user_id', $this->uid)->where('status', 'pending')->sole();
        app(Approvals::class)->decide($this->uid, (string) $second->id, false, 'screen');
        Cache::forget('jarvis:act:'.$this->uid);
        $pages->due($this->uid);
        $this->assertNull($this->sent());
    }

    public function test_the_page_step_stands_after_the_older_screen_commands_and_before_the_devices(): void
    {
        $this->page(self::BILL);
        $commands = app(VoiceCommands::class);
        $this->assertSame('', $commands->handle($this->uid, 'press add a comment', null, ['page']));
        $this->assertSame('page', $commands->by);
        $this->assertNull($commands->handle($this->uid, 'press play', null, ['page']));
        $this->assertSame('', $commands->handle($this->uid, 'scroll down', null, ['navigate', 'page']));
        $this->assertSame('navigate', $commands->by);
    }
}
