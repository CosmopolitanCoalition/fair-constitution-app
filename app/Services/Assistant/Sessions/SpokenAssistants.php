<?php

namespace App\Services\Assistant\Sessions;

use App\Models\SocialSpace;
use App\Models\User;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\Conversations;
use App\Services\Assistant\Rooms\RoomAssistants;
use App\Services\Assistant\Voice\CommandWords;
use App\Services\Assistant\VoiceCommands;
use App\Services\Flows\Spoken\SpokenWords;
use App\Support\ReaderLanguage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * W-1113, lane 3 - the assistants of a person by voice.
 *
 *   "talk to the network administrator"   opens it on the screen; the next words go to it
 *   "back to my assistant"                the next words go to the person's own assistant again
 *   "list my assistants"                  their names
 *   "who am I talking to"                 the one that holds the voice now
 *   "make a writer assistant"             makes a personal one, from a template when the words name one
 *   "new conversation", "keep this assistant"   for the one that holds the voice now
 *   "add the writer assistant to the family room", "which assistants are in the family room",
 *   "i agree to the writer assistant in the family room"   the assistants of a private room (Rooms\RoomAssistants)
 *   "pin the writer assistant", "archive the writer assistant"   the marks on the person's own list
 *
 * Only a name of an assistant the person can read acts. Other words go on, so "talk to Ann" stays a
 * call. The choice belongs to one voice key and ends after MINUTES without a word. The right to talk
 * is asked again at every turn. When it is gone the choice ends, and the person hears why.
 *
 * Words said to a shared assistant are read by other people. The answer to "talk to ..." says so
 * before the first word is kept there. No delete by voice: that is done on the page.
 *
 * The words of the commands are the lists ast_* of c_spoken. The answers are in c_assistants.
 */
class SpokenAssistants
{
    public const TOOL = 'ast_assistants';

    public const PAGE = '/workspace/jarvis';

    /** The minutes without a word after which the voice goes back to the person's own assistant. */
    public const MINUTES = 30;

    /**
     * The fixed commands that still run while an assistant holds the voice: this class, the screen, the
     * sound of the room, timers and calls. Every other word goes to that assistant, whose tool list decides.
     */
    public const STEPS = ['confirm', 'workout', 'timers', 'screen_words', 'navigate', 'assistants', 'room', 'player', 'devices', 'panel', 'sound', 'call'];

    /** The most names one spoken list holds. */
    private const NAMED = 8;

    /** The page of the last answer, for a typed turn: { title, link }. @var array{title: string, link: string}|null */
    public ?array $page = null;

    public function __construct(
        private readonly SharedSessions $sessions,
        private readonly AssistantRights $rights,
        private readonly AssistantBook $book,
        private readonly AssistantShelf $shelf,
        private readonly AssistantTemplates $templates,
        private readonly SpokenWords $words,
    ) {}

    // -- The words ------------------------------------------------------------------------------

    /** What to say back, or null when the words are not about an assistant. $t is lower case with no punctuation. */
    public function handle(string $uid, string $t): ?string
    {
        $this->page = null;
        $lex = CommandWords::current();
        foreach (['add', 'remove', 'list', 'no', 'yes'] as $act) {
            // The words name a room, so they are read before the shorter commands that can hold them.
            if (($m = $lex->match('ast_room_'.$act, $t)) !== null) {
                return ! $this->sessions->ready() ? null : $this->allowed($uid, fn () => $this->inRoom($uid, $act, (string) ($m['name'] ?? ''), (string) ($m['room'] ?? ''), $t));
            }
        }
        $act = match (true) {
            $lex->is('ast_list', $t) => ['list', ''],
            $lex->is('ast_who', $t) => ['who', ''],
            $lex->match('ast_back', $t) !== null => ['back', ''],
            $lex->is('ast_keep', $t) => ['keep', ''],
            $lex->is('ast_make_blank', $t) => ['blank', ''],
            default => null,
        };
        if ($act === null) {
            foreach (['unpin' => 'ast_unpin', 'pin' => 'ast_pin', 'restore' => 'ast_restore', 'archive' => 'ast_archive', 'make' => 'ast_make', 'open' => 'ast_open'] as $name => $list) {
                if (($said = $lex->name($list, $t)) !== null) {
                    $act = [$name, $said];
                    break;
                }
            }
        }
        if ($act === null) {
            // "Open ..." and "talk to ..." can mean many things: only the full name of an assistant acts.
            $said = $lex->name('ast_try', $t);
            $found = $said !== null && ! $this->pageWords($said) ? $this->named($uid, $said, true) : [];

            return $found === [] ? null : $this->allowed($uid, fn () => $this->open($uid, $found));
        }
        // "Back to my assistant" and "keep this one" mean something only while another assistant holds the voice.
        if (in_array($act[0], ['back', 'keep'], true) && $this->held($uid) === null) {
            return $act[0] === 'back' ? $this->say('say_back_already') : null;
        }
        if (! $this->sessions->ready()) {
            return null;
        }

        return $this->allowed($uid, fn () => $this->act($uid, $act[0], $act[1]));
    }

    /**
     * The tool of the assistant. It reads the person's own words.
     *
     * @return array{text: string, data: array<string, mixed>}
     */
    public function tool(string $uid, array $args): array
    {
        $lex = CommandWords::current();
        $said = $this->handle($uid, $lex->heard((string) ($args['text'] ?? ''), 'command_lead', 'command_tail'));
        if ($said === null && trim((string) ($args['name'] ?? '')) !== '') {
            $said = $this->act($uid, 'open', CommandWords::norm((string) $args['name']));
        }

        return ['text' => $said ?? $this->list($uid), 'data' => $this->page !== null ? ['page' => $this->page['link']] : []];
    }

    private function act(string $uid, string $act, string $name): string
    {
        switch ($act) {
            case 'list':
                return $this->list($uid);
            case 'who':
                $a = $this->held($uid);

                return $a === null ? $this->say('say_who_own') : $this->say('say_who', ['name' => $this->title($a)]);
            case 'back':
                $this->forget($uid);

                return $this->say('say_back');
            case 'keep':
                return $this->keep($uid);
            case 'blank':
                $this->show($uid, self::PAGE.'?new=1', $this->say('title'));

                return $this->say('say_make_blank');
            case 'make':
                return $this->make($uid, $name);
        }
        $found = $this->named($uid, $name);
        if ($found === []) {
            return $this->say('say_none_named', ['name' => $name]);
        }
        if ($act === 'open') {
            return $this->open($uid, $found);
        }
        if (count($found) > 1) {
            return $this->which($found);
        }
        $a = $found[0];
        $this->shelf->mark($uid, (string) $a->id, ['pin' => true, 'unpin' => false][$act] ?? null, ['archive' => true, 'restore' => false][$act] ?? null);

        return $this->say('say_'.$act, ['name' => $this->title($a)]);
    }

    // -- Who holds the voice --------------------------------------------------------------------

    /**
     * The assistant the words of this voice key go to now. Null is the person's own assistant. When the
     * person lost the right to talk to it, "said" is the sentence for that and the voice is free again.
     *
     * @return array{assistant: object, conversation: ?string}|array{said: string}|null
     */
    public function at(string $uid): ?array
    {
        $held = Cache::get(self::key($uid));
        if (! is_array($held)) {
            return null;
        }
        $a = $this->book->find((string) $held['assistant']);
        if ($a === null || ! $this->rights->of($a, $uid)['talk']) {
            $this->forget($uid);

            return ['said' => $this->say('say_lost', ['name' => (string) $held['name']])];
        }

        return ['assistant' => $a, 'conversation' => $held['conversation'] ?? null];
    }

    /**
     * One spoken turn with the assistant that holds the voice.
     *
     * @param  array{assistant: object, conversation: ?string}  $at
     * @param  array{id: ?string, kind: string}  $device
     * @return array<string, mixed> the reply, as AssistantService gives it
     */
    public function turn(array $at, string $uid, string $message, array $device): array
    {
        $a = $at['assistant'];
        try {
            $c = $this->thread($a, $uid, $at['conversation']);
            $this->hold($uid, $a, (string) $c->id);
            $reply = app(Conversations::class)->turn($c, $uid, $message, false, $device, ['channel' => 'spoken']);
        } catch (HttpExceptionInterface|\DomainException) {
            // The right ended between the question and the answer.
            $this->forget($uid);

            return ['text' => $this->say('say_lost', ['name' => $this->title($a)]), 'mode' => 'command', 'tool' => null, 'denied' => null, 'answered_by' => 'rules', 'answered_model' => null];
        }

        return $reply + ['assistant' => ['id' => (string) $a->id, 'name' => $this->title($a)]];
    }

    /** "New conversation" while an assistant holds the voice. */
    public function fresh(array $at, string $uid, string $message): ?string
    {
        $t = CommandWords::current()->heard($message, 'command_lead', 'command_tail');
        if (! CommandWords::current()->is('chat_new', $t)) {
            return null;
        }
        $a = $at['assistant'];
        $id = $this->sessions->start($a, $uid);
        $this->hold($uid, $a, $id);
        $this->show($uid, self::link((string) $a->id, $id), $this->title($a));

        return $this->say('say_fresh', ['name' => $this->title($a)]);
    }

    /**
     * The conversation the words go to: the one in use, else the newest one this person wrote in. A
     * sensitive one is never opened by voice, because a room hears the answer.
     */
    private function thread(object $a, string $uid, ?string $current): object
    {
        $mine = $a->owner_kind === AssistantBook::PERSON ? 'user_id' : 'started_by';
        $q = fn () => DB::table('assistant_conversations')->where('assistant_id', $a->id)->where($mine, $uid)->whereNull('deleted_at')->whereNull('sensitive_at');

        return ($current !== null ? $q()->where('id', $current)->first() : null)
            ?? $q()->orderByDesc('updated_at')->first()
            ?? DB::table('assistant_conversations')->where('id', $this->sessions->start($a, $uid))->first();
    }

    private function held(string $uid): ?object
    {
        return $this->at($uid)['assistant'] ?? null;
    }

    private function hold(string $uid, object $a, ?string $conversation = null): void
    {
        // An id and a name. No word of a conversation is kept here.
        Cache::put(self::key($uid), ['assistant' => (string) $a->id, 'conversation' => $conversation, 'name' => $this->title($a)], self::MINUTES * 60);
    }

    private function forget(string $uid): void
    {
        Cache::forget(self::key($uid));
    }

    private static function key(string $uid): string
    {
        return 'jarvis:assistant:'.$uid.':'.self::voiceKey();
    }

    /** The voice key of this request. Empty for words typed on a page. */
    private static function voiceKey(): string
    {
        return substr((string) request()->attributes->get('api_key_id', ''), 0, 64);
    }

    // -- The acts -------------------------------------------------------------------------------

    /** @param list<object> $found */
    private function open(string $uid, array $found): string
    {
        if (count($found) > 1) {
            return $this->which($found);
        }
        $a = $found[0];
        $r = $this->rights->of($a, $uid);
        $name = $this->title($a);
        $this->show($uid, self::link((string) $a->id), $name);
        if (! $r['talk']) {
            return $this->say('say_open_read', ['name' => $name]);
        }
        if (self::voiceKey() === '') {
            return $this->say('say_open_typed', ['name' => $name]);
        }
        $this->hold($uid, $a);
        // The people who read a shared conversation are named before the first word is said there.
        $owner = (string) $this->sessions->ownerName((string) $a->owner_kind, (string) $a->owner_id);

        return $this->say('say_open', ['name' => $name]).match (true) {
            $a->owner_kind === AssistantBook::PERSON => '',
            $a->owner_kind === 'community' => ' '.$this->say('say_open_public', ['owner' => $owner]),
            default => ' '.$this->say('say_open_shared', ['owner' => $owner]),
        }.' '.$this->say('say_open_end');
    }

    private function make(string $uid, string $name): string
    {
        $template = $this->templates->named($name);
        $values = $template !== null ? $this->templates->values($template) : ['name' => mb_convert_case(mb_substr($name, 0, 1), MB_CASE_UPPER).mb_substr($name, 1)];
        if ($this->named($uid, (string) $values['name'], true) !== []) {
            return $this->say('say_make_again', ['name' => (string) $values['name']]);
        }
        try {
            $id = $this->sessions->create($uid, AssistantBook::PERSON, $uid, $values);
        } catch (\DomainException $e) {
            return $e->getMessage();
        }

        return $this->say('say_made', ['name' => (string) $values['name']]).' '.$this->open($uid, [$this->book->find($id)]);
    }

    private function keep(string $uid): string
    {
        $a = $this->held($uid);
        if ($a->keep !== AssistantBook::THROWAWAY) {
            return $this->say('say_keep_already', ['name' => $this->title($a)]);
        }
        try {
            $this->sessions->update($a, $uid, ['keep' => AssistantBook::KEPT]);
        } catch (\DomainException $e) {
            return $e->getMessage();
        }

        return $this->say('say_keep', ['name' => $this->title($a)]);
    }

    private function list(string $uid): string
    {
        $all = $this->readable($uid);
        if ($all === []) {
            return $this->say('say_list_none');
        }
        $names = array_map(fn ($a) => $this->withOwner($a), array_slice($all, 0, self::NAMED));
        $this->page = ['title' => $this->say('title'), 'link' => self::PAGE];

        return $this->say('say_list', ['names' => implode('. ', $names)]).(count($all) > self::NAMED ? ' '.$this->say('say_list_more', ['n' => count($all) - self::NAMED]) : '');
    }

    /** @param list<object> $found */
    private function which(array $found): string
    {
        return $this->say('say_which', ['names' => implode('. ', array_map(fn ($a) => $this->withOwner($a), $found))]);
    }

    // -- In a private room ----------------------------------------------------------------------

    /**
     * An assistant of a private room by voice. The person hears the terms with every yes and every add: who
     * runs the model, where the messages go and what it looks up. When the person has more than one model,
     * the page of the room opens and the model is chosen there. $words is everything the person said.
     */
    private function inRoom(string $uid, string $act, string $name, string $room, string $words): string
    {
        $seats = app(RoomAssistants::class);
        $me = User::query()->find($uid);
        $mine = ! $seats->ready() || $me === null ? collect() : SocialSpace::query()->where('is_private', true)
            ->whereIn('id', DB::table('social_memberships')->select('space_id')->where('user_id', $uid)->whereNull('deleted_at'))->orderByDesc('created_at')->limit(200)->get();
        $rooms = $mine->filter(fn ($s) => CommandWords::norm((string) $s->title) === $room)->values();
        if ($rooms->isEmpty() && $room !== '') {
            // The title itself can hold the word "room" ("Test room"). The command took that word away, so the whole title is looked for in what was said.
            $rooms = $mine->filter(fn ($s) => str_contains($title = CommandWords::norm((string) $s->title), $room) && str_contains($words, $title))->values();
        }
        if ($rooms->count() !== 1) {
            return $this->say($rooms->isEmpty() ? 'say_room_none' : 'say_room_which', ['room' => $room]);
        }
        $space = $rooms->first();
        $in = ['room' => (string) $space->title];
        $this->page = ['title' => (string) $space->title, 'link' => $space->shortPath()];
        if ($act === 'list') {
            $all = $seats->view($space, $me)['seats'] ?? [];

            return $all === [] ? $this->say('say_room_empty', $in)
                : $this->say('say_room_list', $in + ['names' => ReaderLanguage::list(array_column($all, 'name'))]).' '.implode(' ', array_map(fn ($s) => $s['name'].': '.$this->terms($s), $all));
        }
        try {
            if ($act === 'add') {
                $found = $this->named($uid, $name);
                if (count($found) !== 1) {
                    return $found === [] ? $this->say('say_none_named', ['name' => $name]) : $this->which($found);
                }
                $models = $seats->view($space, $me)['models'] ?? [];
                if (count($models) > 1) {
                    $this->show($uid, $space->shortPath(), (string) $space->title);

                    return $this->say('say_room_choose', $in + ['name' => $this->title($found[0])]);
                }
                $id = $seats->add($space, $me, (string) $found[0]->id, (string) ($models[0]['key'] ?? ''));

                return $this->say('say_room_added', $in + ['name' => $this->title($found[0])]).' '.$this->terms($this->seatOf($seats, $space, $me, $id));
            }
            $seat = null;
            foreach ($seats->seats((string) $space->id) as $s) {
                $seat = in_array($name, [CommandWords::norm((string) $s->name), CommandWords::current()->withoutTail('ast_word', CommandWords::norm((string) $s->name))], true) ? $s : $seat;
            }
            if ($seat === null) {
                return $this->say('say_room_no_seat', $in + ['name' => $name]);
            }
            $in += ['name' => (string) $seat->name];
            if ($act === 'remove') {
                $seats->remove($space, $me, $seat);

                return $this->say('say_room_removed', $in);
            }
            $seats->answer($space, $me, $seat, $act === 'yes', (string) $seat->terms_hash);

            return $this->say('say_room_'.$act, $in).($act === 'yes' ? ' '.$this->terms($this->seatOf($seats, $space, $me, (string) $seat->id)) : '');
        } catch (\DomainException $e) {
            return $e->getMessage();
        }
    }

    /** @return array<string, mixed> one seat as the page of the room shows it */
    private function seatOf(RoomAssistants $seats, SocialSpace $space, User $me, string $id): array
    {
        return collect($seats->view($space, $me)['seats'] ?? [])->firstWhere('id', $id) ?? [];
    }

    /** What the room is told about an assistant, in the sentences the page shows. @param array<string, mixed> $seat */
    private function terms(array $seat): string
    {
        if (($seat['runner'] ?? null) === null || ($seat['kind'] ?? '') === '') {
            return $this->say('room_state_gone');
        }

        return implode(' ', array_filter([
            $this->say('room_runs_'.$seat['kind'], ['runner' => ltrim((string) $seat['runner'], '@'), 'model' => (string) $seat['model']]),
            $seat['host'] !== null ? $this->say('room_goes_host', ['host' => (string) $seat['host']]) : $this->say('room_goes_home'),
            $seat['tools'] === [] ? $this->say('room_tools_none') : $this->say('room_tools', ['tools' => ReaderLanguage::list($seat['tools'])]),
            $seat['state'] === 'ready' ? '' : $this->say('room_state_'.$seat['state']),
        ]));
    }

    // -- The names ------------------------------------------------------------------------------

    /**
     * The assistants with this name. "writer of harbor club" and "harbor club writer" name one of an owner.
     * Without $whole a part at the start of one name is enough, when only one fits.
     *
     * @return list<object>
     */
    private function named(string $uid, string $said, bool $whole = false): array
    {
        $said = CommandWords::norm($said);
        $by = [];
        foreach ($this->readable($uid) as $a) {
            $name = CommandWords::norm((string) $a->name);
            $owner = CommandWords::norm((string) $this->sessions->ownerName((string) $a->owner_kind, (string) $a->owner_id));
            $by[] = [$a, $name, $owner];
        }
        $pick = fn (callable $fits) => array_values(array_map(fn ($r) => $r[0], array_filter($by, $fits)));
        // The word "assistant" at the end of a name is left out in speech.
        $lex = CommandWords::current();
        $short = fn (string $n) => $lex->withoutTail('ast_word', $n);
        $exact = $pick(fn ($r) => $r[1] === $said || $short($r[1]) === $said);
        if ($exact !== []) {
            return $exact;
        }
        $ofOwner = $pick(fn ($r) => $r[2] !== '' && in_array($said, [trim($r[2].' '.$r[1]), trim($r[2].' '.$short($r[1])), ...array_map(fn ($of) => trim($r[1].' '.$of.' '.$r[2]), $lex->words('ast_of'))], true));
        if ($ofOwner !== [] || $whole || mb_strlen($said) < 3) {
            return $ofOwner;
        }
        $part = $pick(fn ($r) => str_starts_with($r[1], $said.' '));

        return count($part) === 1 ? $part : [];
    }

    /** @return list<object> the named assistants the person can read now, the last used first */
    private function readable(string $uid): array
    {
        if (! $this->sessions->ready()) {
            return [];
        }

        return $this->sessions->rowsFor($uid)->whereNotNull('name')->orderByDesc('last_used_at')->orderBy('id')->limit(SharedSessions::MAX)->get()
            ->filter(fn ($a) => $this->rights->of($a, $uid)['read'])->values()->all();
    }

    /** The name of a page wins over the name of an assistant: "open calendar" is the calendar. */
    private function pageWords(string $said): bool
    {
        return CommandWords::current()->value('nav_pages', $said) !== null || app(\App\Services\Display\Launcher::class)->spoken($said) !== null;
    }

    private function title(object $a): string
    {
        return (string) ($a->name ?? $this->say('title'));
    }

    private function withOwner(object $a): string
    {
        $owner = $a->owner_kind === AssistantBook::PERSON ? null : $this->sessions->ownerName((string) $a->owner_kind, (string) $a->owner_id);

        return $owner === null ? $this->title($a) : $this->say('say_of_owner', ['name' => $this->title($a), 'owner' => $owner]);
    }

    // -- Inside ---------------------------------------------------------------------------------

    private static function link(string $assistant, ?string $conversation = null): string
    {
        return self::PAGE.'?assistant='.$assistant.($conversation !== null ? '&conversation='.$conversation : '');
    }

    private function show(string $uid, string $link, string $title): void
    {
        $this->page = ['title' => $title, 'link' => $link];
        if (self::voiceKey() !== '') {
            VoiceCommands::sendToScreen($uid, 'nav', $link);
        }
    }

    /** The act, or the sentence of the permission check: a person who switched this tool off uses it neither way. */
    private function allowed(string $uid, callable $act): string
    {
        $d = app(AssistantAccess::class)->call($uid, self::TOOL);

        return $d['allowed'] ? $act() : (string) $d['text'];
    }

    /** @param array<string, string|int> $args */
    private function say(string $key, array $args = []): string
    {
        return $this->words->t(['catalogue' => AssistantTemplates::CATALOGUE], $key, $args);
    }
}
