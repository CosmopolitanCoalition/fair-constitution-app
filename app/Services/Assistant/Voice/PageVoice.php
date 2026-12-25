<?php

namespace App\Services\Assistant\Voice;

use App\Services\Assistant\Approvals;
use App\Services\Assistant\VoiceCommands;
use App\Services\Flows\Spoken\SpokenLexicon;
use App\Services\Flows\Spoken\SpokenWords;
use App\Support\ReaderLanguage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane V1 (W-0973): the voice commands of the page in front.
 *
 * THE CONTRACT OF A PAGE IS DERIVED FROM THE PAGE. The shell collects the labelled controls of the
 * page in front (resources/js/lib/pageVoice.js): buttons, links, tabs, labelled fields and named
 * rows, each as a name and a kind. A room display reports them with what it shows
 * (POST /workspace/overlay/ui, "voice"). They are held one minute in the cache with the rest of
 * the screen report and are never stored.
 *
 * WHAT A PERSON SAYS (the lists spoken_words_page_* of the person's language, SpokenLexicon):
 *   press <name>            a button, a link, a tab, a choice or a row is pressed
 *   open <name>             a link, a row or a button is pressed
 *   go to the <name> tab    a tab is pressed
 *   set <field> to <value>  a labelled field, a choice or a list is set
 *   focus <name>            the focus moves to the control
 *   next page               the control the page marks as next
 *   what can I say here     the names of the controls are said
 * "Read this page", "scroll down" and "go back" are the older commands of VoiceCommands.
 *
 * A command acts only when its name is a control of the page in front: the whole name, or words
 * only one control holds. Words that name no control go on to the other commands and the
 * assistant. The page does the act itself, through the same channel as "open my calendar"
 * (VoiceCommands::sendToScreen, act "page"), so a press by voice is the press of the same control.
 *
 * NEVER BY VOICE
 *   - a secret field (a password, a key, a code, a card number) is never set and never read. The
 *     page lists it by its name only, with the kind "secret"; the page refuses a value again.
 *   - a page that shows a ballot is sealed: it reports no text and no control of the ballot. The
 *     ballot is ranked, read back and cast in the sealed turns of the ballot guide (SpokenFlows).
 *   - a control that files (kind "act": a submit button, the main button of a form) is not pressed
 *     on the words alone. The existing approval card is made (Approvals); the person approves it on
 *     the screen or says "approve". Only then does the page press the control, once.
 */
class PageVoice
{
    /** The kinds of control a page may report. */
    public const KINDS = ['button', 'act', 'link', 'tab', 'field', 'choice', 'select', 'row', 'secret'];

    /** The most controls of one report, and the most characters of one name. */
    public const MAX = 150;

    public const NAME = 60;

    /** The kinds each command may act on, in the order they are tried. */
    private const TAKES = [
        'press' => ['button', 'act', 'tab', 'link', 'choice', 'row'],
        'open' => ['link', 'row', 'tab', 'button'],
        'tab' => ['tab', 'link', 'button'],
        'focus' => ['field', 'select', 'choice', 'secret', 'button', 'act', 'link', 'tab', 'row'],
        'set' => ['field', 'select', 'choice', 'secret'],
    ];

    private const PRESS = 'jarvis:pagepress:';

    /** Work row W-1027: the report of the page in front of the drawer, held one minute in the cache, never stored. */
    public const DRAWER = 'jarvis:ui-drawer:';

    /** Work row W-1027: the press a drawer card waits for. It goes back to the drawer that asked, never to a display. */
    private const DRAWER_PRESS = 'jarvis:pagepress-drawer:';

    /** Work row W-1027: while a drawer turn runs, the acts go here and back with the answer, not to a display. */
    private ?array $sink = null;

    /** Work row W-1027: the approval card a drawer turn made, if any. */
    private ?object $card = null;

    /** The ballot pages. A report from one is sealed whatever it says. */
    private const BALLOT_PATH = '#^/elections/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})/(ranked-ballot|open-ballot)$#i';

    public function __construct(private readonly SpokenWords $words) {}

    /**
     * What a display reported, kept in a safe form: a sealed mark and a list of [name, kind, next].
     * Anything else is dropped. A ballot page is sealed by its address.
     *
     * @return array{sealed: bool, controls: list<array{n: string, k: string, x?: bool}>}
     */
    public static function clean(mixed $sent, string $path = ''): array
    {
        $sealed = preg_match(self::BALLOT_PATH, $path) === 1 || (is_array($sent) && ! empty($sent['sealed']));
        $out = [];
        foreach (is_array($sent) && is_array($sent['controls'] ?? null) ? $sent['controls'] : [] as $c) {
            if (count($out) >= self::MAX) {
                break;
            }
            if (! is_array($c) || ! is_string($c['n'] ?? null) || ! in_array($c['k'] ?? null, self::KINDS, true)) {
                continue;
            }
            $name = mb_substr(SpokenLexicon::plain($c['n']), 0, self::NAME);
            if ($name !== '') {
                $out[] = ['n' => $name, 'k' => (string) $c['k']] + (! empty($c['x']) ? ['x' => true] : []);
            }
        }

        return ['sealed' => $sealed, 'controls' => $out];
    }

    /** True when the page in front shows a ballot. Its words are never read aloud outside a sealed turn. */
    public static function sealed(?array $ui): bool
    {
        return is_array($ui) && (! empty($ui['voice']['sealed']) || preg_match(self::BALLOT_PATH, (string) ($ui['path'] ?? '')) === 1);
    }

    /**
     * Work row W-0962: the ballot page the drawer of THIS request is open on, by person. It is held in the
     * memory of the request only (BallotPageVoice sets it for one turn and clears it).
     *
     * @var array<string, string> person id => election id
     */
    private static array $here = [];

    /** Work row W-0962: names (or, with null, forgets) the election of the ballot page the drawer of this request is on. */
    public static function ballotHere(string $uid, ?string $election): void
    {
        if ($election === null) {
            unset(self::$here[$uid]);
        } else {
            self::$here[$uid] = strtolower($election);
        }
    }

    /**
     * Work row W-0962: the election and the kind of a ballot page address, or null for any other address.
     *
     * @return array{election: string, page: 'ranked-ballot'|'open-ballot'}|null
     */
    public static function ballotPage(string $path): ?array
    {
        return preg_match(self::BALLOT_PATH, (string) strtok($path, '?'), $m) === 1 ? ['election' => strtolower($m[1]), 'page' => strtolower($m[2])] : null;
    }

    /** The election of the ballot page a display of the person shows now, or null. */
    public static function ballotInFront(string $uid): ?string
    {
        if (isset(self::$here[$uid])) {
            return self::$here[$uid];
        }
        $ui = Cache::get('jarvis:ui:'.$uid);

        return is_array($ui) && preg_match(self::BALLOT_PATH, (string) ($ui['path'] ?? ''), $m) ? strtolower($m[1]) : null;
    }

    /** The sentence said for "read this page" on a sealed page. */
    public function sealedLine(string $uid): string
    {
        return $this->t($uid, 'spoken_page_sealed');
    }

    /**
     * One spoken turn. Null when the words are no command of the page in front: they go on.
     * An empty string means done, nothing to say.
     */
    public function handle(string $uid, string $raw, ?array $ui = null): ?string
    {
        $lex = SpokenLexicon::for($this->locale($uid));
        $hits = $lex->pages($lex->trim(SpokenLexicon::plain($raw)));
        if ($hits === []) {
            return null;
        }
        $ui ??= Cache::get('jarvis:ui:'.$uid);
        $seen = is_array($ui) && is_array($ui['voice'] ?? null);
        $controls = $seen ? (array) ($ui['voice']['controls'] ?? []) : [];
        foreach ($hits as $hit) {
            $said = match ($hit['kind']) {
                'help' => $seen ? $this->help($uid, $controls, self::sealed($ui)) : $this->t($uid, 'spoken_page_none_seen'),
                'next' => $this->next($uid, $ui, $controls, $lex),
                'set' => $this->set($uid, $ui, $controls, $hit['name'], $lex, $raw),
                default => $this->act($uid, $ui, $controls, $hit['kind'], $hit['name']),
            };
            if ($said !== null) {
                return $said;
            }
        }

        return null;
    }

    /**
     * A press the person approved: the page presses the control now, once. Read by the poll of the
     * display (OverlayController::state). A card that was refused or is past its time presses nothing.
     */
    public function due(string $uid): void
    {
        $p = Cache::get(self::PRESS.$uid);
        if (! is_array($p)) {
            return;
        }
        $a = app(Approvals::class)->find($uid, (string) ($p['card'] ?? ''));
        if ($a === null || in_array($a->status, ['rejected', 'expired'], true)) {
            Cache::forget(self::PRESS.$uid);

            return;
        }
        if ($a->status !== 'approved') {
            return;
        }
        Cache::forget(self::PRESS.$uid);
        $this->send($uid, ['verb' => 'press', 'name' => (string) $p['name'], 'path' => (string) $p['path'], 'ok' => true]);
    }

    /**
     * Work row W-1027: a turn typed or said in the assistant drawer of a phone or a desktop browser.
     * The drawer sends the labelled controls of the page in front with the turn (the same report a box
     * display sends). The report is held one minute in the cache and is stored nowhere. The act goes
     * back with the answer as page_act; the drawer gives it to its own page (lib/pageVoice.js), which
     * presses, opens, sets or focuses the control as a box display does. A control that files makes the
     * approval card; the drawer presses it only after the card is approved (drawerDue).
     * Null when the words are no command of the page in front: they go on.
     *
     * @param  array<string, mixed>  $screen  the screen the drawer sent: path, title, voice
     * @return array<string, mixed>|null
     */
    public function typed(string $uid, string $raw, array $screen): ?array
    {
        if (! is_array($screen['voice'] ?? null)) {
            return null;
        }
        $path = (string) strtok((string) ($screen['path'] ?? ''), '?');
        $ui = ['path' => $path, 'title' => mb_substr((string) ($screen['title'] ?? ''), 0, 200), 'voice' => self::clean($screen['voice'], $path)];
        Cache::put(self::DRAWER.$uid, $ui, 60);
        $this->sink = [];
        $this->card = null;
        try {
            $said = $this->handle($uid, $raw, $ui);
            $acts = $this->sink;
        } finally {
            $this->sink = null;
        }
        if ($said === null) {
            return null;
        }
        $out = ['text' => $said !== '' ? $said : $this->t($uid, 'spoken_page_done'), 'mode' => 'command', 'tool' => null, 'denied' => null];
        if ($acts !== []) {
            $out['page_act'] = (string) json_encode(end($acts), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if ($this->card !== null) {
            $a = $this->card;
            $out['denied'] = 'approval-pending';
            $out['approval'] = ['id' => (string) $a->id, 'title' => (string) $a->title, 'detail' => $a->detail, 'risk' => (string) $a->risk, 'expires_at' => (string) $a->expires_at];
            $this->card = null;
        }

        return $out;
    }

    /**
     * Work row W-1027: the press a drawer card waited for, once the person approved that card. The act
     * goes back to the drawer that decided it, with the approval mark. Null for any other card, a
     * refused card or a card past its time.
     */
    public function drawerDue(string $uid, string $cardId): ?string
    {
        $p = Cache::get(self::DRAWER_PRESS.$uid);
        if (! is_array($p) || (string) ($p['card'] ?? '') !== $cardId) {
            return null;
        }
        $a = app(Approvals::class)->find($uid, $cardId);
        if ($a === null || $a->status !== 'approved') {
            if ($a === null || in_array($a->status, ['rejected', 'expired'], true)) {
                Cache::forget(self::DRAWER_PRESS.$uid);
            }

            return null;
        }
        Cache::forget(self::DRAWER_PRESS.$uid);

        return (string) json_encode(['verb' => 'press', 'name' => (string) $p['name'], 'path' => (string) $p['path'], 'ok' => true], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    // ------------------------------------------------------------------ the commands

    private function help(string $uid, array $controls, bool $sealed): string
    {
        $names = [];
        foreach ($controls as $c) {
            if ($c['k'] !== 'secret' && ! in_array($c['n'], $names, true)) {
                $names[] = $c['n'];
            }
            if (count($names) >= 12) {
                break;
            }
        }
        $lines = $sealed ? [$this->t($uid, 'spoken_page_sealed')] : [];
        $lines[] = $names === [] ? $this->t($uid, 'spoken_page_help_empty') : $this->t($uid, 'spoken_page_help', ['list' => ReaderLanguage::list($names)]);
        $lines[] = $this->t($uid, 'spoken_page_help_more');

        return implode(' ', $lines);
    }

    private function next(string $uid, ?array $ui, array $controls, SpokenLexicon $lex): ?string
    {
        $pick = null;
        foreach ($controls as $c) {
            if (! in_array($c['k'], ['button', 'act', 'link'], true)) {
                continue;
            }
            if (! empty($c['x'])) {
                $pick = $c;
                break;
            }
            if ($pick === null && $lex->is('next', $c['n'])) {
                $pick = $c;
            }
        }

        return $pick === null ? null : $this->press($uid, $ui, $pick);
    }

    private function act(string $uid, ?array $ui, array $controls, string $verb, string $name): ?string
    {
        [$kind, $found] = $this->find($controls, $name, self::TAKES[$verb] ?? []);
        if ($kind === 'many' && in_array($verb, ['press', 'tab'], true)) {
            return $this->t($uid, 'spoken_page_two', ['name' => $name, 'list' => ReaderLanguage::list(array_slice(array_unique(array_column($found, 'n')), 0, 5))]);
        }
        if ($kind !== 'one') {
            return null;
        }
        $c = $found[0];
        if ($verb === 'focus' || $c['k'] === 'secret') {
            $this->send($uid, ['verb' => 'focus', 'name' => $c['n'], 'kind' => $c['k'], 'path' => (string) ($ui['path'] ?? '')]);

            return '';
        }

        return $this->press($uid, $ui, $c);
    }

    /** Presses a control. A control that files waits for the approval card. */
    private function press(string $uid, ?array $ui, array $c): string
    {
        $path = (string) ($ui['path'] ?? '');
        if ($c['k'] !== 'act') {
            $this->send($uid, ['verb' => 'press', 'name' => $c['n'], 'kind' => $c['k'], 'path' => $path]);

            return '';
        }
        // The control files something. The focus goes to it, and the existing approval card asks for the yes.
        $this->send($uid, ['verb' => 'focus', 'name' => $c['n'], 'kind' => 'act', 'path' => $path]);
        if (! rescue(fn () => Schema::hasTable('assistant_approvals'), false, false)) {
            return $this->t($uid, 'spoken_page_act_hand', ['name' => $c['n']]);
        }
        $title = trim((string) preg_replace('/\s+/', ' ', (string) ($ui['title'] ?? '')));
        $card = $this->card = app(Approvals::class)->create($uid, [
            'kind' => 'page', 'risk' => 'normal', 'minutes' => 5,
            'title' => mb_substr($this->t($uid, 'spoken_page_card', ['name' => $c['n']]), 0, 250),
            'detail' => $title !== '' ? mb_substr($title, 0, 200) : null,
        ]);
        Cache::put(($this->sink !== null ? self::DRAWER_PRESS : self::PRESS).$uid, ['card' => (string) $card->id, 'name' => $c['n'], 'path' => $path], 300);

        return $this->t($uid, 'spoken_page_act', ['name' => $c['n']]);
    }

    /**
     * "Set <field> to <value>". The words are cut at each place a field name may end, the longest
     * name first ("set first name to ann" names the field "first name"). A secret field takes no value.
     */
    private function set(string $uid, ?array $ui, array $controls, string $rest, SpokenLexicon $lex, string $raw): ?string
    {
        foreach (\App\Services\Flows\Spoken\SpokenScript::cuts($rest) as [$name, $value]) {
            [$kind, $found] = $this->find($controls, $name, self::TAKES['set'], true);
            if ($kind !== 'one') {
                continue;
            }
            if ($found[0]['k'] === 'secret') {
                return $this->t($uid, 'spoken_page_secret', ['name' => $found[0]['n']]);
            }
            foreach ($lex->joins() as $join) {
                if (\App\Services\Flows\Spoken\SpokenScript::starts($value, $join)) {
                    $value = trim(substr($value, strlen($join)));
                    break;
                }
            }
            if ($value === '') {
                return $this->t($uid, 'spoken_page_value', ['name' => $found[0]['n']]);
            }
            // The value as it was said, with its capital letters, when the last words of the request are the same words.
            $text = $value;
            foreach (array_reverse(\App\Services\Flows\Spoken\SpokenScript::cuts((string) preg_replace('/\s+/u', ' ', trim($raw)))) as [$whole, $tail]) {
                $tail = $tail === '' ? $whole : $tail;
                if (SpokenLexicon::plain($tail) === $value) {
                    $text = (string) preg_replace('/[.!?,;。！？、，；؟،؛।۔]+$/u', '', $tail);
                    break;
                }
            }
            $this->send($uid, ['verb' => 'set', 'name' => $found[0]['n'], 'kind' => $found[0]['k'], 'value' => mb_substr($text, 0, 200),
                'path' => (string) ($ui['path'] ?? '')]);

            return '';
        }

        return null;
    }

    /**
     * The controls a said name fits: the whole name, else the controls that hold every word of it.
     *
     * @param  list<string>  $kinds
     * @return array{0: 'one'|'none'|'many', 1: list<array{n: string, k: string}>}
     */
    public function find(array $controls, string $name, array $kinds, bool $exact = false): array
    {
        $name = \App\Services\Assistant\Voice\CommandWords::current()->withoutLead('control_article', SpokenLexicon::plain($name));
        if ($name === '') {
            return ['none', []];
        }
        $of = array_values(array_filter($controls, fn ($c) => in_array($c['k'], $kinds, true)));
        $whole = array_values(array_filter($of, fn ($c) => $c['n'] === $name));
        if ($whole !== []) {
            // The same name twice is one control for the listener: the page presses the first it shows.
            usort($whole, fn ($a, $b) => array_search($a['k'], $kinds, true) <=> array_search($b['k'], $kinds, true));

            return ['one', [$whole[0]]];
        }
        if ($exact) {
            return ['none', []];
        }
        $part = array_values(array_filter($of, fn ($c) => \App\Services\Flows\Spoken\SpokenScript::within($name, $c['n'])));
        $names = array_values(array_unique(array_column($part, 'n')));

        return match (true) {
            $names === [] => ['none', []],
            count($names) === 1 => ['one', [$part[0]]],
            default => ['many', $part],
        };
    }

    private function send(string $uid, array $act): void
    {
        if ($this->sink !== null) {
            $this->sink[] = $act;

            return;
        }
        VoiceCommands::sendToScreen($uid, 'page', (string) json_encode($act, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function t(string $uid, string $key, array $args = []): string
    {
        return $this->words->t(['catalogue' => SpokenWords::SHARED], $key, $args, $this->locale($uid));
    }

    private function locale(string $uid): string
    {
        $locale = rescue(fn () => DB::table('users')->where('id', $uid)->value('locale'), null, false);

        return is_string($locale) && preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/', $locale) ? $locale : 'en';
    }
}
