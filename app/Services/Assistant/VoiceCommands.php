<?php

namespace App\Services\Assistant;

use App\Services\Integrations\Integrations;
use App\Services\Node\NodeChoices;
use App\Support\ReaderLanguage;
use App\Support\SpokenTime;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Spoken commands that need no model: move around the screen, the calendar, the player, the room
 * devices, the call, the answer style, and mail read aloud with a dictated reply. A command that is not known here returns null and goes on
 * to the assistant. Every command acts as the key's owner on their own rows.
 * A command that reads the calendar, the mail or the contacts asks the assistant permission check first.
 */
class VoiceCommands
{
    /*
     * Wave R: the words of these commands are word lists of the person's language (Voice\CommandWords,
     * keys spoken_words_* of the catalogue c_spoken). This file names a list and matches against it.
     * A language with no list of its own reads the English list.
     */

    /**
     * The pages a person names, by the code of the table list nav_pages ("(mail|email|inbox)=inbox").
     * The words are in the list. The code and the address are here.
     */
    private const PAGES = [
        'home' => '/workspace', 'phone' => '/workspace/phone', 'receptionist' => '/workspace/receptionist', 'calendar' => '/workspace/calendar',
        'texts' => '/workspace/texts', 'contacts' => '/workspace/contacts', 'inbox' => '/workspace/inbox',
        'jarvis' => '/workspace/jarvis', 'voice' => '/workspace/voice', 'pipelines' => '/workspace/pipelines',
        'media' => '/workspace/media', 'music' => '/workspace/music',
        'notes' => '/workspace/notes', 'tasks' => '/workspace/tasks', 'health' => '/node/health',
        'devices' => '/workspace/devices', 'questions' => '/workspace/questions', 'routines' => '/workspace/routines',
        'services' => '/connections/services',
        // Work row W-1108: the list of every connection with a guide.
        'offer' => '/connections/offer',
        // W-1118: the page where a person links an own outside chat account.
        'chatlinks' => '/connections/chats',
        // Lane timers (W-0623).
        'timers' => '/workspace/timers',
    ];

    private string $tz = 'UTC';

    /** A web address the display should open over Statecraft, or "close". The room loop does it. */
    public ?string $open = null;

    /** Lane voice-join: the name of the command that answered the last words, or null when none did and the words go on to the assistant. */
    public ?string $by = null;

    /** W-1113: the page a typed answer links to, { title, link }, or null. @var array{title: string, link: string}|null */
    public ?array $page = null;

    public function __construct(
        private readonly RoomDevices $room,
        private readonly NodeChoices $choices,
        private readonly Integrations $integrations,
    ) {}

    /** Wave R: the word lists of the language of this turn. */
    private function lex(): Voice\CommandWords
    {
        return Voice\CommandWords::current();
    }

    /** The last screen action asked for, with its age in seconds. */
    public static function screenAct(string $uid): ?array
    {
        $a = Cache::get('jarvis:act:'.$uid);

        return $a ? $a + ['age' => max(0, time() - (int) $a['at'])] : null;
    }

    /**
     * The sentence to say when the assistant may not read this store for the person now, or null
     * when it may. The one permission check decides it and records a refusal.
     */
    private function refused(string $uid, string $store): ?string
    {
        return app(AssistantAccess::class)->refusal($uid, $store);
    }

    /** @return list<string> the shared calendars the assistant may read for the person now */
    private function sharedCalendars(string $uid): array
    {
        $households = app(AssistantAccess::class)->households($uid, 'household_calendar');

        // Lane audience-rings: the audience class (W-0504) says which calendars those households let the person see.
        return $households === [] ? [] : app(\App\Services\Sharing\Audience::class)->readable($uid, 'calendar', $households);
    }

    private function screen(string $uid, string $act, string $arg = ''): void
    {
        self::sendToScreen($uid, $act, $arg);
    }

    /** The last screen command of a turn that came from another box of the person, or null when the turn is of this box. */
    private static ?array $away = null;

    /**
     * Runs a turn that another box of the person sent here. Its screen command does not act on a display of this box:
     * it goes back with the answer, so the screen of the box the person speaks to follows it.
     *
     * @return array{0: mixed, 1: array{act: string, arg: string}|null} the answer of the turn, and its screen command
     */
    public static function forOtherBox(\Closure $turn): array
    {
        self::$away = ['act' => '', 'arg' => ''];
        try {
            $answer = $turn();

            return [$answer, self::$away['act'] !== '' ? self::$away : null];
        } finally {
            self::$away = null;
        }
    }

    /** Asks the person's display to do one thing. The display follows it within a few seconds. */
    public static function sendToScreen(string $uid, string $act, string $arg = ''): void
    {
        // A title was started for this person not long ago: a single typed word ("pause") then means the player.
        if ($act === 'media' && $arg === 'close') {
            Cache::forget('jarvis:plays:'.$uid);
        } elseif ($act === 'media' && in_array(strstr($arg, ':', true), ['open', 'mix', 'main'], true)) {
            Cache::put('jarvis:plays:'.$uid, 1, 14400);
        }
        if (self::$away !== null) {
            self::$away = ['act' => $act, 'arg' => $arg];

            return;
        }
        Cache::put('jarvis:act:'.$uid, ['n' => (string) Str::uuid(), 'act' => $act, 'arg' => $arg, 'at' => time()], 60);
    }

    /** What to say back, or null when this is not a command. An empty string means: done, say nothing. */
    public function handle(string $uid, string $text, ?string $tz = null, ?array $only = null): ?string
    {
        $this->tz = $tz && in_array($tz, \DateTimeZone::listIdentifiers(), true) ? $tz : (string) config('app.timezone');
        // Wave R: lower case, no marks, letters of any language; then "please" and "can you" are taken off (lists command_lead, command_tail).
        $t = $this->lex()->heard($text, 'command_lead', 'command_tail');
        $this->by = $this->page = null;
        if ($t === '') {
            return null;
        }
        // Lane brain-voices (W-0732): a switch of the brain goes on to the assistant turn, which keeps it with the conversation.
        if (app(Brain\BrainSwitch::class)->claims($uid, $text)) {
            return null;
        }

        // Lane wl-assistant-faults: a caller that names steps ($only, CommandTurn::TYPED_STEPS) runs only those steps, in their
        // order below. The network, layout and screen words stay with their tools on that path.
        if ($only !== null) {
            return $this->first($uid, $t, $text, $only);
        }

        // Lane network-voice (W-0738): the open problems, acknowledge, graph and access point words run the network tools,
        // through the permission check and the one handler entry. Other words go on.
        if (($network = app(Network\NetworkTools::class)->phrase($uid, $t)) !== null) {
            $this->by = 'network';

            return $network;
        }

        // Lane connections-scopes (W-0509): a spoken command reaches an outside service with the named use "assistant_tools".
        // A use the person did not give answers with the refusal, which names the permission and the page.
        // Lane layouts-undo (W-0734, W-0735): screen layouts, "back" to the earlier layout and "undo that" come first.
        // Every other command runs inside around(), which records the state a device, media or mode command replaces.
        $layouts = app(\App\Services\Display\SpokenLayouts::class);

        return \App\Services\Credentials\ServiceUses::forWords(function () use ($uid, $t, $text, $layouts): ?string {
            if (($said = $layouts->handle($uid, $t)) !== null) {
                $this->by = 'layouts';

                return $said;
            }

            return $layouts->around($uid, $t, fn () => $this->first($uid, $t, $text));
        });
    }

    /**
     * Lane voice-join: the spoken commands in their order. The first one that knows the words answers,
     * and its name is kept in $by. The order is pinned by tests/Feature/VoicePhraseOrderTest.php.
     */
    private function first(string $uid, string $t, string $raw, ?array $only = null): ?string
    {
        $steps = [
            'mail' => fn () => $this->mail($uid, $t, $raw),
            'confirm' => fn () => $this->confirm($uid, $t),
            // W-0568: "read my mail draft", "change my mail draft to ..." and "delete my mail draft", each change after a yes.
            'drafts' => fn () => app(SpokenDrafts::class)->handle($uid, $t, $raw),
            'questions' => fn () => $this->questions($uid, $t, $raw),
            // Lane workout-mode (W-0629): "done", "next" and "pause" act on the speaker's live workout first. With none they go on.
            'workout' => fn () => \App\Services\Workouts\SpokenWorkout::act($t) !== null ? app(\App\Services\Workouts\SpokenWorkout::class)->handle($uid, $t) : null,
            // Lane watches (W-0737): "tell me when ...", "list my watches" and "cancel that watch". Other words go on.
            'watches' => fn () => app(\App\Services\Watches\SpokenWatches::class)->handle($uid, $t, $this->tz),
            // Lane timers (W-0623): timer and alarm commands come next, so "stop" silences a ringing timer before it reaches the player.
            'timers' => fn () => app(\App\Services\Timers\SpokenTimers::class)->handle($uid, $t, $this->tz),
            'clock' => fn () => $this->clock($t),
            // Work row W-1108: "what is connected", "remind me tomorrow to connect Telegram", "do not offer Telegram again". It
            // stands before the tasks, so a reminder that names a connection and a day is the reminder of that connection.
            'connections' => fn () => app(\App\Services\Integrations\SpokenConnections::class)->handle($uid, $raw),
            // Spoken tasks, routines by name, and text messages. Each lives in its own class.
            'tasks' => fn () => app(SpokenTasks::class)->handle($uid, $t, $this->tz),
            'routines' => fn () => app(SpokenRoutines::class)->handle($uid, $t, $this->tz),
            'texts' => fn () => app(SpokenTexts::class)->handle($uid, $t),
            // Work row W-1111: "change the code so that ...", "how is my code change going", "show my code changes". The request goes to the
            // coding agent of the box. An approval is never spoken: "approve the code change" opens the page.
            'code' => fn () => app(\App\Services\Admin\Code\SpokenCodeWork::class)->handle($uid, $t, $raw),
            'screen_words' => fn () => $this->screenWords($uid, $t),
            // Lane guide-core: "connect my Facebook page", "set up Twilio": the guide of that service opens on the screen.
            'connect' => fn () => $this->connect($uid, $raw),
            'navigate' => fn () => $this->navigate($uid, $t),
            // W-1113: "talk to the network administrator", "list my assistants", "make a writer assistant". It stands after the
            // pages, so "open the calendar" is the calendar, and only the name of an assistant the person can read acts.
            'assistants' => function () use ($uid, $t): ?string {
                $spoken = app(Sessions\SpokenAssistants::class);
                $said = $spoken->handle($uid, $t);
                $this->page = $said !== null ? $spoken->page : null;

                return $said;
            },
            // Lane display (W-0741, W-0730): "eject the USB drive", "pair a Bluetooth speaker", "connect my headset". A device nobody paired goes on.
            'box' => fn () => app(\App\Services\Display\BoxTools::class)->handle($uid, $t),
            // Lane V1 (W-0973): the controls of the page in front by their names ("press save", "go to the members tab",
            // "set name to Ann"). Only a name the page reported acts; other words go on.
            'page' => fn () => app(Voice\PageVoice::class)->handle($uid, $raw),
            // Work row W-0914: with a live civic room in front, "raise my hand", "lower my hand", "join the hearing", "leave the room"
            // and "mute me" act in that room (Voice\RoomVoice). With no room in front the words go on ("mute me" to a phone call).
            // Work row W-0545: then the person's own room: "start my personal room", and with a private room in front "go live",
            // "turn on my camera", "invite a guest" and "end the call" (Voice\PersonalRoomVoice). A live civic room is asked first.
            'room' => fn () => app(Voice\RoomVoice::class)->spoken($uid, $raw) ?? app(Voice\PersonalRoomVoice::class)->spoken($uid, $raw)
                // Work row W-1119: then the call that runs in the app and the stream that plays, from any page (Voice\CallWindowVoice).
                ?? app(Voice\CallWindowVoice::class)->spoken($uid, $raw),
            // Work row W-0544: "send my streams through Birch box", "send my streams straight from this box".
            'repeater' => fn () => app(\App\Services\Broadcast\SpokenRepeater::class)->handle($uid, $t),
            'lists' => fn () => $this->lists($uid, $t),
            'calendar' => fn () => $this->calendar($uid, $t),
            // One typed word with nothing started is talk ("next", "pause"), and goes on to the assistant.
            'player' => fn () => $only !== null && ! str_contains($t, ' ') && ! Cache::has('jarvis:plays:'.$uid) ? null : $this->player($uid, $t),
            'devices' => fn () => $this->devices($uid, $t),
            'apps' => fn () => $this->apps($uid, $t),
            'panel' => fn () => $this->panel($uid, $t),
            'sound' => fn () => $this->sound($uid, $t),
            'things' => fn () => $this->things($uid, $t),
            'home' => fn () => $this->home($uid, $t),
            // W-0622: "forward my calls to Ann", "stop forwarding my calls" and "who called me" act on the person's own number (PhoneLine).
            'dial' => fn () => app(\App\Services\Outside\PhoneLine::class)->spoken($uid, $t, fn (array $c) => Cache::put('jarvis:confirm:'.$uid, $c, 45)) ?? $this->dialByName($uid, $t),
            'people' => fn () => $this->people($uid, $t),
            'brain' => fn () => $this->brain($uid, $t),
            'call' => fn () => $this->call($uid, $t),
            'style' => fn () => $this->style($uid, $t),
            'read_out' => fn () => $this->readOut($uid, $t),
            'routine_phrase' => fn () => app(SpokenRoutines::class)->phrase($uid, $t, $this->tz),
        ];
        foreach ($steps as $name => $step) {
            if ($only !== null && ! in_array($name, $only, true)) {
                continue;
            }
            $said = $step();
            if ($said !== null) {
                $this->by = $name;

                return $said;
            }
        }

        return null;
    }

    private function connect(string $uid, string $raw): ?string
    {
        $guide = app(\App\Services\Integrations\ConnectGuideDesk::class)->spoken($uid, $raw);
        if ($guide !== null && $guide['href'] !== null) {
            $this->screen($uid, 'nav', $guide['href']);
        }

        return $guide['text'] ?? null;
    }

    private function navigate(string $uid, string $t): ?string
    {
        if ($this->lex()->is('nav_back', $t)) {
            $this->screen($uid, 'back');

            return '';
        }
        if (($page = $this->lex()->name('nav_open', $t)) !== null && ($code = $this->lex()->value('nav_pages', $page)) !== null && isset(self::PAGES[$code])) {
            $this->screen($uid, 'nav', self::PAGES[$code]);

            return '';
        }
        // Lane voice-join: the launcher pages by their spoken names ("open machines and network", "open the display box").
        if (($page = $this->lex()->name('nav_open_any', $t)) !== null
            && ($href = app(\App\Services\Display\Launcher::class)->spoken($page)) !== null) {
            $this->screen($uid, 'nav', $href);

            return '';
        }
        if ($this->lex()->is('nav_home', $t)) {
            $this->open = 'close';
            $this->screen($uid, 'nav', '/workspace');

            return '';
        }
        foreach (['up', 'down'] as $way) {
            if ($this->lex()->is('nav_scroll_'.$way, $t)) {
                $this->screen($uid, 'scroll', $way);

                return '';
            }
        }
        if ($this->lex()->is('nav_hide', $t)) {
            $this->screen($uid, 'hide');

            return '';
        }
        if ($this->lex()->is('nav_commands', $t)) {
            $this->screen($uid, 'nav', '/workspace/voice');

            return __('You can say things like: show my calendar, next week, volume up, pause, take a note, or what is next. The list is on the screen.');
        }

        return null;
    }

    /** Asking for the waiting questions out loud, answering in your own words, or putting one off. */
    private function questions(string $uid, string $t, string $raw): ?string
    {
        $open = fn () => DB::table('assistant_questions')->where('user_id', $uid)->where('status', 'open')->orderByDesc('created_at')->first();
        if ($this->lex()->is('chat_new', $t)) {
            $this->screen($uid, 'chat', 'new');

            return '';
        }
        if ($this->lex()->is('questions_ask', $t)) {
            $q = $open();
            if (! $q) {
                return __('I have no questions for you.');
            }
            Cache::put('jarvis:ask:'.$uid, 1, 600);
            $options = json_decode($q->options ?? 'null', true) ?: [];
            $list = collect($options)->values()->map(fn ($o, $i) => __('Option :number, :option.', ['number' => $i + 1, 'option' => $o]))->implode(' ');

            return trim($q->question.' '.$list);
        }
        if ($this->lex()->begins('questions_later', $t)) {
            $q = $open();
            if (! $q) {
                return null;
            }
            DB::table('assistant_questions')->where('id', $q->id)->update(['status' => 'deferred', 'updated_at' => now()]);

            return __('Saved for later.');
        }
        if ($this->lex()->is('questions_detail', $t)) {
            $q = $open();
            if (! $q) {
                return null;
            }
            DB::table('assistant_questions')->where('id', $q->id)->update(['status' => 'later_detail', 'updated_at' => now()]);

            return __('Saved until there is more detail.');
        }
        if ($this->lex()->is('questions_saved', $t)) {
            $n = DB::table('assistant_questions')->where('user_id', $uid)->whereIn('status', ['deferred', 'later_detail'])->update(['status' => 'open', 'updated_at' => now()]);
            if (! $n) {
                return __('There are no saved questions.');
            }
            Cache::put('jarvis:ask:'.$uid, 1, 600);

            return trans_choice('{1} :count saved question brought back.|[2,*] :count saved questions brought back.', $n, ['count' => $n]).' '.(string) $this->questions($uid, $this->lex()->words('questions_ask')[0] ?? '', '');
        }
        if (preg_match('/^\W*'.$this->lex()->rawPart('questions_answer_lead').\App\Services\Assistant\Voice\CommandWords::TYPED_END.'(.{2,})$/iu', trim($raw), $m)) {
            $q = $open();
            if (! $q) {
                return null;
            }
            app(Approvals::class)->answer($uid, $q, trim($m[1]));

            return __('Answer saved.');
        }

        return null;
    }

    private function screenWords(string $uid, string $t): ?string
    {
        $read = $this->lex()->is('screen_read', $t);
        if (! $read && ! $this->lex()->is('screen_what', $t)) {
            return null;
        }
        $ui = Cache::get('jarvis:ui:'.$uid);
        // Lane V1: a page that shows a ballot is never read aloud here. The ballot guide reads it back in a private turn.
        if (Voice\PageVoice::sealed(is_array($ui) ? $ui : null)) {
            return app(Voice\PageVoice::class)->sealedLine($uid);
        }
        if (! $ui || trim((string) ($ui['text'] ?? '')) === '') {
            return __('I cannot see a screen right now.');
        }
        $title = trim(Str::before((string) ($ui['title'] ?? ''), ' - '));

        return trim(($title !== '' ? $title.'. ' : '').Str::limit((string) $ui['text'], $read ? 900 : 300, ''));
    }

    private function brain(string $uid, string $t): ?string
    {
        $local = $this->lex()->is('brain_local', $t);
        if (! $local && ! $this->lex()->is('brain_main', $t)) {
            return null;
        }
        if ($local && ! $this->integrations->load($uid, 'local_model')) {
            return __('No local model is connected. Connect it under Connected services.');
        }
        $this->choices->put($uid, 'voice', ['brain' => $local ? 'local' : 'main'] + ($this->choices->get($uid, 'voice') ?? []));

        return $local ? __('Using the local model.') : __('Using the main model.');
    }

    /** "Call Ann" reads the name back and waits for a spoken yes before anything is dialled. */
    private function dialByName(string $uid, string $t): ?string
    {
        $who = $this->lex()->name('dial_name', $t);
        if ($who === null || $this->lex()->is('dial_self', $who) || mb_strlen($who) < 2 || mb_strlen($who) > 60) {
            return null;
        }
        $digits = preg_replace('/[^0-9]/', '', $who);
        if (strlen($digits) >= 7 && preg_match('/^[0-9 ]+$/', $who)) {
            [$name, $number] = [implode(' ', str_split($digits)), $digits];
        } else {
            if (($no = $this->refused($uid, 'contacts')) !== null) {
                return $no;
            }
            $found = DB::table('crm_contacts')->where('user_id', $uid)->whereNull('deleted_at')->whereNotNull('phone')->where('contact_class', '!=', 'blocked')
                ->whereRaw('lower(name) like ?', ['%'.addcslashes($who, '%_\\').'%'])
                // Lane locked-assistant (W-0608): a locked contact is not found by a spoken command.
                ->tap(fn ($q) => app(\App\Services\Assistant\Locked\LockedAnswers::class)->filter($q, $uid, 'contact'))->orderBy('name')->limit(4)->get(['name', 'phone']);
            if ($found->isEmpty()) {
                return __('I do not have a number for :who.', ['who' => $who]);
            }
            if ($found->count() > 1) {
                return __('I found more than one: :list. Say the full name.', ['list' => $found->pluck('name')->pipe(ReaderLanguage::list(...))]);
            }
            [$name, $number] = [$found[0]->name, $found[0]->phone];
        }
        // The softphone dials when it is connected. Without it the person's own number places the call (W-0622).
        if (! $this->integrations->load($uid, 'phone') && ! app(\App\Services\Outside\PhoneLine::class)->ready($uid)) {
            return __('The phone is not connected.');
        }
        Cache::put('jarvis:confirm:'.$uid, ['number' => $number, 'name' => $name], 45);

        return __('Call :name? Say yes or no.', ['name' => $name]);
    }

    private function confirm(string $uid, string $t): ?string
    {
        $c = Cache::get('jarvis:confirm:'.$uid);
        $no = $this->lex()->is('confirm_no', $t);
        if (! $c || (! $no && ! $this->lex()->is('confirm_yes', $t))) {
            return null;
        }
        Cache::forget('jarvis:confirm:'.$uid);
        if ($no) {
            return empty($c['act']) ? __('Not calling.') : __('Your calls stay as they are.');
        }
        $line = app(\App\Services\Outside\PhoneLine::class);
        if (! empty($c['act'])) {
            return $line->apply($uid, (string) $c['act'], (string) $c['name'], (string) $c['number']);
        }
        if (! $this->integrations->load($uid, 'phone') && $line->ready($uid)) {
            return $line->refusal($uid) ?? $line->call($uid, (string) $c['name'], (string) $c['number'])[1];
        }

        return match (app(\App\Services\Outside\Softphone::class)->dial($uid, (string) $c['number'], (string) $c['name'])) {
            'ok' => __('Calling :name.', ['name' => $c['name']]),
            'setup' => __('The phone is not fully set up.'),
            'silent' => __('The phone service did not answer.'),
            default => __('The phone service refused the call.'),
        };
    }

    /** The television and the lights, through the person's own Home Assistant. Locks are never touched by voice. */
    /** A device the person connected directly, by the name they gave it. Null when no device has that name, so other commands can take the words. */
    private function things(string $uid, string $t): ?string
    {
        $lex = $this->lex();
        $n = $role = $name = null;
        // The lists are tried in this order. The first list that the words are gives the act and the name of the device.
        foreach (['pause', 'play', 'stop', 'mute', 'unmute', 'next', 'previous'] as $act) {
            if ($role === null && ($name = $lex->name('thing_'.$act, $t)) !== null) {
                $role = $act;
            }
        }
        if ($role === null && ($set = $lex->pair('thing_volume_set', $t)) !== null && ($n = $this->number($set['value'])) !== null) {
            [$role, $name] = ['set_volume', $set['name']];
        }
        foreach (['volume_up' => 'volume_up', 'volume_down' => 'volume_down', 'volume_up_on' => 'volume_up', 'volume_down_on' => 'volume_down',
            'on' => 'power_on', 'off' => 'power_off', 'on_after' => 'power_on', 'off_after' => 'power_off'] as $list => $act) {
            if ($role === null && ($name = $lex->name('thing_'.$list, $t)) !== null) {
                $role = $act;
            }
        }
        if ($role === null || $name === null || $this->noThing($t, $name)) {
            return null;
        }

        return app(\App\Services\Integrations\DeviceActions::class)->run($uid, $name, $role, $n !== null ? max(0, min(100, $n)) : null);
    }

    /** Play, pause, skip and volume on a speaker by its name, and "play a title on a speaker" (W-0554). The media tools run them after the permission check. */
    private function sound(string $uid, string $t): ?string
    {
        // Lane music-library (W-0621): rooms, playlists and the music library first. Words they do not know go on to the speaker tools.
        return rescue(fn () => app(\App\Services\Music\MusicTools::class)->phrase($uid, $t), null, false)
            ?? rescue(fn () => app(\App\Services\Media\SoundTools::class)->phrase($uid, $t), null, false);
    }

    /**
     * True when the words name no device. In some languages one word is "turn on" and "call" ("liga para Ana"), or
     * "turn off" and "hang up" ("desliga a chamada") or "delete" ("apaga a tarefa"): the list that takes more of the
     * words has them, and a call or a task is no device.
     */
    private function noThing(string $t, string $name): bool
    {
        $lex = $this->lex();
        $who = $lex->name('dial_name', $t);

        return $lex->is('call_hangup', $t) || ($who !== null && mb_strlen($who) < mb_strlen($name))
            || ($lex->withoutLead('task_words', $name) !== $name && $lex->withoutTail('home_light', $name) === $name);
    }

    private function home(string $uid, string $t): ?string
    {
        $tv = null;
        $name = null;
        $lex = $this->lex();
        $on = null;
        foreach (['on' => ['turn_on', []], 'off' => ['turn_off', []], 'volume_up' => ['volume_up', []], 'volume_down' => ['volume_down', []],
            'pause' => ['media_pause', []], 'play' => ['media_play', []],
            'mute' => ['volume_mute', ['is_volume_muted' => true]], 'unmute' => ['volume_mute', ['is_volume_muted' => false]]] as $list => $act) {
            if ($tv === null && $lex->is('tv_'.$list, $t)) {
                $tv = $act;
            }
        }
        if ($tv === null && ($source = $lex->name('tv_source', $t)) !== null) {
            $tv = ['select_source', ['source' => $source]];
        }
        // A light or a switch by its name. The lists are tried in this order.
        foreach (['on' => 'on', 'off' => 'off', 'on_after' => 'on', 'off_after' => 'off'] as $list => $way) {
            if ($tv === null && $name === null && ($name = $lex->name('thing_'.$list, $t)) !== null) {
                $on = $way;
            }
        }
        if ($tv === null && ($name === null || $this->noThing($t, $name))) {
            return null;
        }
        $client = $this->integrations->client($uid, 'home_assistant');
        if (! $client) {
            return __('Home Assistant is not connected.');
        }
        try {
            if ($tv !== null) {
                $entity = (string) ($this->integrations->load($uid, 'home_assistant')['config']['tv_entity'] ?? '');
                if ($entity === '') {
                    return __('Set the TV entity under Connected services.');
                }
                [$service, $data] = $tv;
                if ($service === 'select_source') {
                    $sources = $client->get('/api/states/'.$entity)->json('attributes.source_list') ?? [];
                    $match = collect($sources)->first(fn ($s) => str_replace(' ', '', mb_strtolower($s)) === str_replace(' ', '', $data['source']));
                    if (! $match) {
                        return __('The TV has no input or app called :source.', ['source' => $data['source']]);
                    }
                    $data['source'] = $match;
                }

                return $client->post('/api/services/media_player/'.$service, ['entity_id' => $entity] + $data)->successful() ? '' : __('The TV refused that.');
            }
            $want = $lex->withoutTail('home_light', $name);
            $light = $want.' '.($lex->words('home_light')[0] ?? '');
            $hit = collect($client->get('/api/states')->json() ?? [])
                ->filter(fn ($s) => in_array(explode('.', (string) ($s['entity_id'] ?? ''))[0], ['light', 'switch', 'fan', 'scene'], true))
                ->first(function ($s) use ($name, $want, $light) {
                    $n = mb_strtolower((string) ($s['attributes']['friendly_name'] ?? ''));

                    return $n === $name || $n === $want || $n === $light;
                });
            if (! $hit) {
                return __('I do not know a device called :name.', ['name' => $name]);
            }
            $domain = explode('.', $hit['entity_id'])[0];

            return $client->post("/api/services/{$domain}/turn_{$on}", ['entity_id' => $hit['entity_id']])->successful() ? __('Done.') : __('Home Assistant refused that.');
        } catch (\Throwable) {
            return __('Home Assistant did not answer.');
        }
    }

    /** Search, filter and pick inside a list page. An empty page path means the page in front. */
    private function lists(string $uid, string $t): ?string
    {
        $lex = $this->lex();
        $send = function (string $path, string $what) use ($uid): string {
            $this->screen($uid, 'list', $path.'|'.$what);

            return '';
        };
        foreach (['inbox' => '/workspace/inbox', 'contacts' => '/workspace/contacts', 'notes' => '/workspace/notes', 'texts' => '/workspace/texts'] as $place => $path) {
            if (($query = $lex->name('lists_search_'.$place, $t)) !== null) {
                return $send($path, 'search:'.$query);
            }
        }
        if (($query = $lex->name('lists_find_contact', $t)) !== null) {
            return $send('/workspace/contacts', 'search:'.$query);
        }
        if (($query = $lex->name('lists_search_here', $t)) !== null) {
            return $send('', 'search:'.$query);
        }
        foreach (['unread', 'flagged', 'all'] as $filter) {
            if ($lex->is('lists_mail_'.$filter, $t)) {
                return $send('/workspace/inbox', 'filter:'.$filter);
            }
        }
        // W-0568: the next older page of the list, and the files of the mail that is open.
        if ($lex->is('lists_mail_older', $t)) {
            return $send('/workspace/inbox', 'older');
        }
        if ($lex->is('lists_mail_files', $t)) {
            return $send('/workspace/inbox', 'files');
        }
        foreach (['backlog', 'idea', 'scratch', 'decision', 'guide', 'all'] as $section) {
            if ($lex->is('lists_notes_'.$section, $t)) {
                return $send('/workspace/notes', 'section:'.$section);
            }
        }
        foreach (['open', 'done'] as $filter) {
            if ($lex->is('lists_tasks_'.$filter, $t)) {
                return $send('/workspace/tasks', 'filter:'.$filter);
            }
        }
        if (($nth = $lex->name('lists_open_nth', $t)) !== null && ($n = $lex->number('lists_ordinals', $nth)) !== null) {
            return $send('', 'open:'.$n);
        }
        if (($nth = $lex->name('lists_open_number', $t)) !== null && ! str_contains($nth, ' ') && ($n = $this->number($nth)) !== null) {
            return $send('', 'open:'.$n);
        }
        foreach (['next' => 1, 'previous' => -1] as $way => $step) {
            if ($lex->is('lists_mail_'.$way, $t)) {
                return $send('/workspace/inbox', 'step:'.$step);
            }
        }

        return null;
    }

    private function calendar(string $uid, string $t): ?string
    {
        $act = null;
        foreach (['next', 'prev', 'view'] as $way) {
            foreach (['week', 'month', 'day'] as $unit) {
                if ($act === null && $this->lex()->is('calendar_'.$way.'_'.$unit, $t)) {
                    $act = [$way, $unit];
                }
            }
        }
        if ($act === null && $this->lex()->is('calendar_today', $t)) {
            $act = ['today', 'day'];
        }
        if ($act) {
            $this->screen($uid, 'calendar', $act[0].':'.$act[1]);

            return '';
        }
        if ($this->lex()->is('calendar_next', $t)) {
            if (($no = $this->refused($uid, 'calendar')) !== null) {
                return $no;
            }
            $e = DB::table('personal_events')->where(fn ($w) => $w->where('user_id', $uid)->orWhereIn('calendar_id', $this->sharedCalendars($uid)))->whereNull('deleted_at')
                // Lane locked-assistant (W-0608): a spoken answer in a room never names a locked event or an event of a locked calendar.
                ->tap(fn ($q) => app(\App\Services\Assistant\Locked\LockedAnswers::class)->filter($q, $uid, 'event'))->tap(fn ($q) => app(\App\Services\Assistant\Locked\LockedAnswers::class)->filter($q, $uid, 'calendar', 'calendar_id'))
                ->where('status', '!=', 'cancelled')
                ->where('starts_at', '>=', now())->orderBy('starts_at')->first(['title', 'starts_at', 'location']);

            if (! $e) {
                return __('Nothing else is on your calendar.');
            }
            $facts = ['title' => $e->title, 'when' => $this->when((string) $e->starts_at), 'place' => $e->location];

            return $e->location ? __('Next is :title, :when, at :place.', $facts) : __('Next is :title, :when.', $facts);
        }
        if ($this->lex()->is('calendar_tomorrow', $t)) {
            // Tomorrow runs from midnight to midnight in the person's own time zone. The rows are stored in UTC.
            $from = now($this->tz)->addDay()->startOfDay();
            $to = $from->copy()->addDay();
            if (($no = $this->refused($uid, 'calendar')) !== null) {
                return $no;
            }
            $rows = DB::table('personal_events')->where(fn ($w) => $w->where('user_id', $uid)->orWhereIn('calendar_id', $this->sharedCalendars($uid)))->whereNull('deleted_at')
                // Lane locked-assistant (W-0608): a spoken answer in a room never names a locked event or an event of a locked calendar.
                ->tap(fn ($q) => app(\App\Services\Assistant\Locked\LockedAnswers::class)->filter($q, $uid, 'event'))->tap(fn ($q) => app(\App\Services\Assistant\Locked\LockedAnswers::class)->filter($q, $uid, 'calendar', 'calendar_id'))
                ->where('status', '!=', 'cancelled')
                ->where('starts_at', '>=', $from->copy()->utc())->where('starts_at', '<', $to->copy()->utc())->orderBy('starts_at')->limit(8)->get(['title', 'starts_at']);
            if ($rows->isEmpty()) {
                return __('Nothing is on your calendar tomorrow.');
            }
            $said = $rows->map(fn ($e) => __(':title at :time', ['title' => $e->title, 'time' => SpokenTime::time(\Illuminate\Support\Carbon::parse((string) $e->starts_at)->setTimezone($this->tz))]))->pipe(ReaderLanguage::list(...));

            return trans_choice('{1} Tomorrow you have :count thing: :said.|[2,*] Tomorrow you have :count things: :said.', $rows->count(), ['count' => $rows->count(), 'said' => $said]);
        }

        return null;
    }

    private function when(string $utc): string
    {
        $d = \Illuminate\Support\Carbon::parse($utc)->setTimezone($this->tz);

        $time = SpokenTime::time($d);

        return match (true) {
            $d->isSameDay(now($this->tz)) => __('today at :time', ['time' => $time]),
            $d->isSameDay(now($this->tz)->addDay()) => __('tomorrow at :time', ['time' => $time]),
            default => __('on :day at :time', ['day' => SpokenTime::day($d), 'time' => $time]),
        };
    }

    /** "What time is it", "what day is it": in the time zone and the language of the person. */
    private function clock(string $t): ?string
    {
        $now = now($this->tz);

        return match (true) {
            $this->lex()->is('clock_time', $t) => \App\Support\CountryZones::unset($this->tz)
                ? __('It is :time in UTC. Choose your time zone in Settings, under Profile, and I say the time where you are.', ['time' => SpokenTime::time($now)])
                : __('It is :time.', ['time' => SpokenTime::time($now)]),
            $this->lex()->is('clock_day', $t) => __('Today is :day.', ['day' => SpokenTime::day($now)]),
            default => null,
        };
    }

    private function player(string $uid, string $t): ?string
    {
        // "Play some music": the songs of the person's own library, in a new order each time.
        if ($this->lex()->is('player_mix', $t) && ($said = app(\App\Services\Media\SoundTools::class)->mix($uid)) !== null) {
            return $said;
        }
        $act = match (true) {
            $this->lex()->is('player_pause', $t) => 'pause',
            $this->lex()->is('player_resume', $t) => 'resume',
            $this->lex()->is('player_close', $t) => 'close',
            $this->lex()->is('player_next', $t) => 'next',
            $this->lex()->is('player_prev', $t) => 'prev',
            $this->lex()->is('player_restart', $t) => 'goto:0',
            $this->lex()->is('player_small', $t) => 'small',
            // W-0554: "full screen" fills the display with a video. A sound file goes to the large size.
            $this->lex()->is('player_full', $t) => 'full',
            $this->lex()->is('player_big', $t) => 'big',
            $this->lex()->is('player_subson', $t) => 'subson',
            $this->lex()->is('player_subsoff', $t) => 'subsoff',
            $this->lex()->isWithNumber('player_forward', $t) => 'forward',
            $this->lex()->isWithNumber('player_rewind', $t) => 'rewind',
            default => null,
        };
        if ($act === null && ($at = $this->lex()->name('player_goto', $t)) !== null && ($n = $this->number($at)) !== null) {
            $act = 'goto:'.($n * 60);
        }
        foreach (['playlist', 'noplaylist'] as $list) {
            if ($act === null && $this->lex()->is('player_'.$list, $t)) {
                $act = $list;
            }
        }
        if ($act === null) {
            return null;
        }
        $this->screen($uid, 'media', $act);

        return '';
    }

    /** Other tools a person connected open over Statecraft, and close again. */
    private function apps(string $uid, string $t): ?string
    {
        if ($this->lex()->is('apps_close', $t)) {
            $this->open = 'close';

            return '';
        }
        $id = $this->lex()->is('apps_open_zabbix', $t) ? 'zabbix' : ($this->lex()->is('apps_open_home_assistant', $t) ? 'home_assistant' : null);
        if ($id === null) {
            return null;
        }
        $url = (string) ($this->integrations->load($uid, $id)['config']['base_url'] ?? '');
        if ($url === '') {
            return $id === 'zabbix' ? __('Zabbix is not connected.') : __('Home Assistant is not connected.');
        }
        $this->open = $url;

        return '';
    }

    /** Where the words panel sits and how solid it is. */
    private function panel(string $uid, string $t): ?string
    {
        $pos = null;
        foreach (['left', 'right', 'top', 'bottom'] as $side) {
            if ($this->lex()->is('panel_'.$side, $t)) {
                $pos = $side;
            }
        }
        if ($pos !== null) {
            $this->screen($uid, 'panel', 'pos:'.$pos);
        } elseif (($much = $this->lex()->name('panel_opacity', $t)) !== null && ($n = $this->number($much)) !== null) {
            $this->screen($uid, 'panel', 'opacity:'.max(30, $n));
        } else {
            return null;
        }

        return '';
    }

    private function devices(string $uid, string $t): ?string
    {
        $action = null;
        $value = null;
        $step = 0;
        $lex = $this->lex();
        foreach (['up' => 1, 'down' => -1] as $way => $sign) {
            if ($step === 0 && $lex->is('sound_'.$way, $t)) {
                $step = 10 * $sign;
            } elseif ($step === 0 && ($by = $lex->name('sound_'.$way.'_by', $t)) !== null) {
                $step = ($this->number($by) ?? 10) * $sign;
            }
        }
        if ($step !== 0) {
            // The volume goes up or down by the step.
        } elseif ($lex->is('sound_louder', $t)) {
            $step = 10;
        } elseif ($lex->is('sound_quieter', $t)) {
            $step = -10;
        } elseif (($much = $lex->name('sound_set', $t)) !== null && ($n = $this->number($much)) !== null) {
            [$action, $value] = ['volume', $n];
        } elseif ($lex->is('sound_mute', $t) || $lex->is('sound_unmute', $t)) {
            [$action, $value] = ['speaker_mute', $lex->is('sound_mute', $t)];
        } elseif ($lex->is('sound_mic_mute', $t)) {
            [$action, $value] = ['mic_mute', true];
        } elseif ($lex->is('sound_camera_on', $t) || $lex->is('sound_camera_off', $t)) {
            [$action, $value] = ['camera', $lex->is('sound_camera_on', $t)];
        }
        if ($action === null && $step === 0) {
            return null;
        }
        // The sound of the box the person speaks to. A turn of another box takes the change back with the answer.
        $box = app(\App\Services\Node\BoxVolume::class);
        $change = match (true) {
            $step !== 0 => ($step > 0 ? 'up:' : 'down:').abs($step),
            $action === 'volume' => 'set:'.$value,
            $action === 'speaker_mute' => $value ? 'mute' : 'unmute',
            default => null,
        };
        if ($change !== null && (self::$away !== null || (! $this->room->allowed($uid) && $box->ready($uid)))) {
            if (self::$away !== null) {
                $this->screen($uid, \App\Services\Node\BoxVolume::ACT, $change);
            } elseif (($no = $box->change($uid, $change)) !== null) {
                return $no;
            }

            return $action === 'volume' ? __('Volume :value.', ['value' => $value]) : ($change === 'unmute' ? __('Sound on.') : '');
        }
        if (! $this->room->allowed($uid)) {
            return __('I cannot control the room devices for this account.');
        }
        if ($step !== 0) {
            $now = $this->room->state();
            [$action, $value] = ['volume', max(0, min(100, (int) ($now['speaker']['volume'] ?? 50) + $step))];
        }
        if ($this->room->act($action, $value) === null) {
            return __('The room devices did not answer.');
        }

        return match ($action) {
            'volume' => __('Volume :value.', ['value' => $value]),
            'mic_mute' => __('Microphone off. Press the Mic button on the screen to turn me back on.'),
            'camera' => $value ? __('Camera on.') : __('Camera off.'),
            default => $value ? '' : __('Sound on.'),
        };
    }

    private function number(string $s): ?int
    {
        $s = trim($s);
        $n = ctype_digit($s) ? (int) $s : $this->lex()->number('command_numbers', $s);

        return $n === null ? null : max(0, min(100, $n));
    }

    private function call(string $uid, string $t): ?string
    {
        $action = match (true) {
            $this->lex()->is('call_hangup', $t) => 'hangup',
            $this->lex()->is('call_hold', $t) => 'hold',
            $this->lex()->is('call_resume', $t) => 'resume',
            $this->lex()->is('call_mute', $t) => 'mute',
            $this->lex()->is('call_answer', $t) => 'answer',
            default => null,
        };
        if ($action === null) {
            return null;
        }
        $client = $this->integrations->client($uid, 'phone');
        if (! $client) {
            return __('The phone is not connected.');
        }
        try {
            return $client->post('/'.$action)->successful() ? '' : __('The phone service refused that.');
        } catch (\Throwable) {
            return __('The phone service did not answer.');
        }
    }

    private function style(string $uid, string $t): ?string
    {
        $set = match (true) {
            $this->lex()->is('style_short', $t) => ['short' => true],
            $this->lex()->is('style_long', $t) => ['short' => false],
            $this->lex()->is('style_aloud', $t) => ['read_aloud' => true],
            $this->lex()->is('style_silent', $t) => ['read_aloud' => false],
            default => null,
        };
        if ($set === null) {
            return null;
        }
        $v = $set + ($this->choices->get($uid, 'voice') ?? []) + ['short' => false, 'read_aloud' => true];
        $this->choices->put($uid, 'voice', $v);

        return __('Done.');
    }

    /**
     * Mail read aloud, one unread message at a time, newest first. The place in the list is kept in the cache.
     * A reply is dictated, read back, and on "send it" filed in the mail approval list. Nothing here sends mail.
     */
    private function mail(string $uid, string $t, string $raw): ?string
    {
        $key = 'jarvis:reply:'.$uid;
        $draft = Cache::get($key);
        if ($draft) {
            if ($this->lex()->is('mail_reply_cancel', $t)) {
                Cache::forget($key);

                return __('Reply dropped. Nothing was sent.');
            }
            // The reply was asked for with no words yet. Whatever is said next is the reply.
            if ($draft['body'] === null) {
                return $this->refused($uid, 'inbox') ?? $this->heardReply($uid, $draft, $raw);
            }
            if (preg_match('/^\W*'.$this->lex()->rawPart('mail_reply_change_lead').\App\Services\Assistant\Voice\CommandWords::TYPED_END.'(.+)$/isu', trim($raw), $m)) {
                return $this->refused($uid, 'inbox') ?? $this->heardReply($uid, $draft, $m[1]);
            }
            if ($this->lex()->is('mail_reply_read', $t)) {
                return $this->refused($uid, 'inbox') ?? $this->heardReply($uid, $draft, (string) $draft['body']);
            }
            // The read-back ends with a question, so a plain yes or no is an answer to it.
            if ($this->lex()->is('mail_reply_send', $t)) {
                return $this->refused($uid, 'inbox') ?? $this->fileReply($uid, $draft);
            }
            if ($this->lex()->is('mail_reply_no', $t)) {
                Cache::forget($key);

                return __('Reply dropped. Nothing was sent.');
            }
        }
        // W-0568: copies the connected mailboxes now. The copy runs apart, so the answer comes at once.
        if ($this->lex()->is('mail_get', $t)) {
            if (($no = $this->refused($uid, 'inbox')) !== null) {
                return $no;
            }
            // The Microsoft and Google accounts of the person are copied the same way (App\Jobs\CopyAccount).
            $n = app(\App\Services\Mailboxes\Mailboxes::class)->copyAll($uid) + \App\Jobs\CopyAccount::all($uid);

            return $n === 0 ? __('You have no connected mailbox. Connect one on the mail page.') : __('I am getting your new mail. Say read my mail in a moment.');
        }
        if ($this->lex()->is('mail_read', $t)) {
            if (($no = $this->refused($uid, 'inbox')) !== null) {
                return $no;
            }
            $n = DB::table('mail_messages')->where('user_id', $uid)->whereNull('deleted_at')->where('is_read', false)
                // Lane locked-assistant (W-0608): a locked message is not counted in a spoken answer.
                ->tap(fn ($q) => app(\App\Services\Assistant\Locked\LockedAnswers::class)->filter($q, $uid, 'mail'))->count();
            $m = $this->unreadMail($uid, null);
            if (! $m) {
                Cache::forget('jarvis:mail:'.$uid);

                return __('You have no unread mail.');
            }
            $this->mailAt($uid, $m);

            return trans_choice('{1} You have :count unread message.|[2,*] You have :count unread messages.', $n, ['count' => $n]).' '.$this->mailWords($m);
        }
        if ($this->lex()->is('mail_next', $t)) {
            if (($no = $this->refused($uid, 'inbox')) !== null) {
                return $no;
            }
            $m = $this->unreadMail($uid, Cache::get('jarvis:mail:'.$uid));
            if (! $m) {
                return __('That was the last unread message.');
            }
            $this->mailAt($uid, $m);

            return $this->mailWords($m);
        }
        $again = $this->lex()->is('mail_again', $t);
        $mark = match (true) {
            $this->lex()->is('mail_mark_read', $t) => ['is_read' => true],
            $this->lex()->is('mail_mark_unread', $t) => ['is_read' => false],
            $this->lex()->is('mail_flag', $t) => ['is_flagged' => true],
            $this->lex()->is('mail_unflag', $t) => ['is_flagged' => false],
            default => null,
        };
        // The reply is read from the words as they were said, so its own marks are kept. The lists: mail_reply ("reply"),
        // mail_reply_to ("to it"), mail_reply_saying ("saying", "with") and the polite start (command_lead).
        $part = fn (string $list): string => $this->lex()->rawPart($list);
        $end = \App\Services\Assistant\Voice\CommandWords::AFTER;
        $gap = \App\Services\Assistant\Voice\CommandWords::TYPED_END;
        $marks = '[\s,.:،。、，：]*';
        // A language whose command does not begin with the verb gives whole sentences in mail_reply_whole: "{text}と返信して".
        $whole = $this->lex()->whole('mail_reply_whole', $raw);
        $reply = $whole !== null ? trim($whole['text'] ?? '')
            : (preg_match('/^'.$this->lex()->part('mail_reply').$end.'/u', $t)
            && preg_match('/^\W*(?:'.$this->lex()->rawPart('command_lead').$gap.')?'.$part('mail_reply').$end.'(?:'.\App\Services\Assistant\Voice\CommandWords::TYPED_SPACE.$part('mail_reply_to').')?'.$marks.'(?:'.$part('mail_reply_saying').$end.$marks.')?(.*)$/isu', trim($raw), $r) ? trim($r[1]) : null);
        // "Rispondi al telefono" takes a call. The word alone ("rispondi") is the reply to the message that was read.
        if ($reply !== null && $this->lex()->is('call_answer', $t) && ! $this->lex()->is('mail_reply', $t)) {
            $reply = null;
        }
        if (! $again && $mark === null && $reply === null) {
            return null;
        }
        // Reading again, a mark and a reply all act on the message that was just read to the person.
        // They need the same read right as the reading did.
        if (($no = $this->refused($uid, 'inbox')) !== null) {
            return $no;
        }
        $at = Cache::get('jarvis:mail:'.$uid);
        // The message is looked up again with its owner, so a place in the list never reaches another person's mail.
        $m = $at ? DB::table('mail_messages')->where('id', $at['id'])->where('user_id', $uid)->whereNull('deleted_at')->first() : null;
        // "Contesta" answers the phone and a letter in Spanish. With no letter read to the person, the words of the phone go on to the call.
        if (! $m && $reply === '' && $this->lex()->is('call_answer', $t)) {
            return null;
        }
        if (! $m) {
            return __('Say read my mail first.');
        }
        if ($again) {
            return $this->mailWords($m);
        }
        if ($mark !== null) {
            $set = $mark;
            DB::table('mail_messages')->where('id', $m->id)->where('user_id', $uid)->update($set + ['updated_at' => now()]);

            return isset($set['is_read']) ? ($set['is_read'] ? __('Marked as read.') : __('Marked as unread.')) : ($set['is_flagged'] ? __('Flagged.') : __('Flag removed.'));
        }
        if (! filter_var((string) $m->from_email, FILTER_VALIDATE_EMAIL)) {
            return __('I have no address for that sender.');
        }
        $draft = ['mail' => (string) $m->id, 'body' => null];
        if ($reply === '') {
            Cache::put($key, $draft, 600);

            return __('What should the reply say?');
        }

        return $this->heardReply($uid, $draft, $reply);
    }

    /** Keeps the dictated words with the message they answer, and reads them back. */
    private function heardReply(string $uid, array $draft, string $words): string
    {
        $words = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $words)), 0, 5000);
        if ($words === '') {
            return __('I did not hear the reply. Say it again, or say cancel.');
        }
        Cache::put('jarvis:reply:'.$uid, ['mail' => $draft['mail'], 'body' => $words], 600);
        $m = DB::table('mail_messages')->where('id', $draft['mail'])->where('user_id', $uid)->first(['from_name', 'from_email']);

        return __('Your reply to :value says: :words:value_2 Should I put it in your approval list? Say send it, or say cancel.', ['value' => ($m ? ($m->from_name ?: $m->from_email) : __('the sender')), 'words' => $words, 'value_2' => (preg_match('/[.!?]$/', $words) ? '' : '.')]);
    }

    /** Files the dictated reply as a draft waiting for the owner's yes on the screen. It is not sent here. */
    private function fileReply(string $uid, array $draft): string
    {
        Cache::forget('jarvis:reply:'.$uid);
        $m = DB::table('mail_messages')->where('id', $draft['mail'])->where('user_id', $uid)->whereNull('deleted_at')->first();
        if (! $m || ! filter_var((string) $m->from_email, FILTER_VALIDATE_EMAIL)) {
            return __('That message is gone. Nothing was sent.');
        }
        // W-0568: a Microsoft or Google account is read only. The reply then goes out from a mailbox that sends.
        $account = app(\App\Services\Mailboxes\Mailboxes::class)->senderFor($uid, (string) $m->account);
        if ($account === null) {
            return __('This account only reads mail, so the reply was not filed. Connect a mailbox that sends on the mail page.');
        }
        $subject = trim((string) $m->subject);
        $subject = $subject === '' ? __('Re: your message') : (preg_match('/^re:/i', $subject) ? $subject : 'Re: '.$subject);
        DB::table('mail_drafts')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $uid, 'account' => $account, 'to_addresses' => json_encode([(string) $m->from_email]),
            'subject' => mb_substr($subject, 0, 400), 'body' => (string) $draft['body'], 'in_reply_to' => $m->external_id,
            'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return __('Your reply to :value is in your approval list. It is sent only after you approve it on the screen.', ['value' => $m->from_name ?: $m->from_email]);
    }

    /** The newest unread message of this person, or the next one after the place given. */
    private function unreadMail(string $uid, ?array $after): ?object
    {
        return DB::table('mail_messages')->where('user_id', $uid)->whereNull('deleted_at')->where('is_read', false)
            // Lane locked-assistant (W-0608): a locked message is not read out in a room.
            ->tap(fn ($q) => app(\App\Services\Assistant\Locked\LockedAnswers::class)->filter($q, $uid, 'mail'))
            ->when($after, fn ($q) => $q->where(fn ($w) => $w->where('received_at', '<', $after['at'])
                ->orWhere(fn ($x) => $x->where('received_at', $after['at'])->where('id', '<', $after['id']))))
            ->orderByDesc('received_at')->orderByDesc('id')->first();
    }

    /** Remembers which message was read last, for half an hour. */
    private function mailAt(string $uid, object $m): void
    {
        Cache::put('jarvis:mail:'.$uid, ['id' => (string) $m->id, 'at' => (string) $m->received_at], 1800);
    }

    /** The sender, the subject and the start of the text, as words to say. */
    private function mailWords(object $m): string
    {
        $body = trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string) ($m->body ?: $m->preview ?: '')), ENT_QUOTES | ENT_HTML5)));

        $who = $m->from_name ?: $m->from_email ?: __('an unknown sender');
        // W-0606: with more than one account the answer names the one the mail came to.
        $account = $this->accountWords((string) $m->user_id, (string) $m->account);
        $subject = trim((string) $m->subject);

        return trim(($account === null ? __('From :who.', ['who' => $who]) : __('From :who, in :account.', ['who' => $who, 'account' => $account])).' '
            .($subject !== '' ? $subject.(preg_match('/[.!?]$/', $subject) ? ' ' : '. ') : __('No subject.').' ').Str::limit($body, 300, ''));
    }

    /** The name of the account a mail came to, when the person has mail in more than one. Null otherwise. */
    private function accountWords(string $uid, string $account): ?string
    {
        if ($account === '' || DB::table('mail_messages')->where('user_id', $uid)->whereNull('deleted_at')->distinct()->limit(2)->pluck('account')->count() < 2) {
            return null;
        }

        $named = app(\App\Services\Integrations\ProviderAccounts::class)->names($uid)[$account] ?? null;

        return app(\App\Services\Mailboxes\Mailboxes::class)->byAccount($uid, $account)->name ?? ($named['name'] ?? $named['service_name'] ?? null);
    }

    /** "What is Ann's number" and "what is Ann's email", from the person's own contacts. */
    private function people(string $uid, string $t): ?string
    {
        // The lists people_phone and people_mail hold the question with the place of the name.
        $who = $this->lex()->name('people_phone', $t);
        $mail = $who === null;
        $who ??= $this->lex()->name('people_mail', $t);
        if ($who === null || mb_strlen($who) < 2 || mb_strlen($who) > 60 || $this->lex()->starts('people_not', $who)) {
            // "What is the best phone" is a question for the assistant, not a contact.
            return null;
        }
        // The apostrophe is gone by now, so "anns" is tried as said and then as "ann".
        $names = array_unique([$who, preg_replace('/ ?s$/', '', $who)]);
        if (($no = $this->refused($uid, 'contacts')) !== null) {
            return $no;
        }
        $found = collect();
        foreach ($names as $name) {
            if (strlen($name) < 2) {
                continue;
            }
            $found = DB::table('crm_contacts')->where('user_id', $uid)->whereNull('deleted_at')
                ->whereRaw('lower(name) like ?', ['%'.addcslashes($name, '%_\\').'%'])
                // Lane locked-assistant (W-0608): a locked contact is not found by a spoken command.
                ->tap(fn ($q) => app(\App\Services\Assistant\Locked\LockedAnswers::class)->filter($q, $uid, 'contact'))->orderBy('name')->limit(5)->get(['name', 'phone', 'email']);
            if ($found->isNotEmpty()) {
                break;
            }
        }
        if ($found->isEmpty()) {
            return __('I have no contact called :names.', ['names' => end($names)]);
        }
        $exact = $found->filter(fn ($c) => mb_strtolower((string) $c->name) === $name)->values();
        if ($found->count() > 1 && $exact->count() !== 1) {
            return __('I found more than one: :list. Say the full name.', ['list' => $found->pluck('name')->pipe(ReaderLanguage::list(...))]);
        }
        $c = $exact->count() === 1 ? $exact[0] : $found[0];
        if ($mail) {
            return $c->email ? __(':name\'s email is :email.', ['name' => $c->name, 'email' => $c->email]) : __(':name has no email address saved.', ['name' => $c->name]);
        }
        if (! $c->phone) {
            return __(':name has no phone number saved.', ['name' => $c->name]);
        }
        $digits = implode(' ', str_split((string) preg_replace('/[^0-9]/', '', (string) $c->phone)));

        return str_starts_with(trim((string) $c->phone), '+') ? __(':name\'s number is plus :digits.', ['name' => $c->name, 'digits' => $digits]) : __(':name\'s number is :digits.', ['name' => $c->name, 'digits' => $digits]);
    }

    private function readOut(string $uid, string $t): ?string
    {
        if ($this->lex()->is('mail_newest', $t)) {
            if (($no = $this->refused($uid, 'inbox')) !== null) {
                return $no;
            }
            $m = DB::table('mail_messages')->where('user_id', $uid)->whereNull('deleted_at')
                // Lane locked-assistant (W-0608): a locked message is not read out in a room.
                ->tap(fn ($q) => app(\App\Services\Assistant\Locked\LockedAnswers::class)->filter($q, $uid, 'mail'))->orderByDesc('received_at')->first();
            if (! $m) {
                return __('You have no mail.');
            }
            // The message just read is the one that "reply", "flag it" and "mark it read" act on.
            $this->mailAt($uid, $m);
            $body = trim((string) preg_replace('/\s+/', ' ', strip_tags((string) ($m->body ?: $m->preview ?: ''))));

            return __('From :sender. :subject.', ['sender' => $m->from_name ?: __('an unknown sender'), 'subject' => $m->subject ?: __('No subject')]).' '.Str::limit($body, 600, '');
        }

        return null;
    }
}
