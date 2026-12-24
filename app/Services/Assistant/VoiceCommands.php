<?php

namespace App\Services\Assistant;

use App\Services\Integrations\Integrations;
use App\Services\Node\NodeChoices;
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
    private const PAGES = [
        'home' => '/workspace', 'phone' => '/workspace/phone', 'receptionist' => '/workspace/receptionist', 'calendar' => '/workspace/calendar',
        'texts' => '/workspace/texts', 'messages' => '/workspace/texts', 'contacts' => '/workspace/contacts',
        'mail' => '/workspace/inbox', 'email' => '/workspace/inbox', 'inbox' => '/workspace/inbox',
        'jarvis' => '/workspace/jarvis', 'chats' => '/workspace/jarvis', 'voice' => '/workspace/voice',
        'workflows' => '/workspace/pipelines', 'pipelines' => '/workspace/pipelines',
        'media' => '/workspace/media', 'videos' => '/workspace/media', 'music' => '/workspace/music',
        'notes' => '/workspace/notes', 'tasks' => '/workspace/tasks', 'system' => '/node/health', 'health' => '/node/health',
        'devices' => '/workspace/devices', 'questions' => '/workspace/questions', 'routines' => '/workspace/routines',
        'settings' => '/connections/services', 'services' => '/connections/services',
        // Lane timers (W-0623).
        'timers' => '/workspace/timers', 'alarms' => '/workspace/timers',
    ];

    private const NUMBERS = ['zero' => 0, 'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8,
        'nine' => 9, 'ten' => 10, 'fifteen' => 15, 'twenty' => 20, 'twenty five' => 25, 'thirty' => 30, 'forty' => 40, 'fifty' => 50,
        'sixty' => 60, 'seventy' => 70, 'seventy five' => 75, 'eighty' => 80, 'ninety' => 90, 'hundred' => 100, 'one hundred' => 100];

    private string $tz = 'UTC';

    /** A web address the display should open over Statecraft, or "close". The room loop does it. */
    public ?string $open = null;

    /** Lane voice-join: the name of the command that answered the last words, or null when none did and the words go on to the assistant. */
    public ?string $by = null;

    public function __construct(
        private readonly RoomDevices $room,
        private readonly NodeChoices $choices,
        private readonly Integrations $integrations,
    ) {}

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

    /** Asks the person's display to do one thing. The display follows it within a few seconds. */
    public static function sendToScreen(string $uid, string $act, string $arg = ''): void
    {
        Cache::put('jarvis:act:'.$uid, ['n' => (string) Str::uuid(), 'act' => $act, 'arg' => $arg, 'at' => time()], 60);
    }

    /** What to say back, or null when this is not a command. An empty string means: done, say nothing. */
    public function handle(string $uid, string $text, ?string $tz = null, ?array $only = null): ?string
    {
        $this->tz = $tz && in_array($tz, \DateTimeZone::listIdentifiers(), true) ? $tz : (string) config('app.timezone');
        $t = trim((string) preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9 ]+/', ' ', strtolower(str_replace("'", '', $text)))));
        $t = trim((string) preg_replace('/^(please|can you|could you|would you) /', '', preg_replace('/ (please|for me)$/', '', $t)));
        $this->by = null;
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
            'questions' => fn () => $this->questions($uid, $t, $raw),
            // Lane workout-mode (W-0629): "done", "next" and "pause" act on the speaker's live workout first. With none they go on.
            'workout' => fn () => \App\Services\Workouts\SpokenWorkout::act($t) !== null ? app(\App\Services\Workouts\SpokenWorkout::class)->handle($uid, $t) : null,
            // Lane watches (W-0737): "tell me when ...", "list my watches" and "cancel that watch". Other words go on.
            'watches' => fn () => app(\App\Services\Watches\SpokenWatches::class)->handle($uid, $t, $this->tz),
            // Lane timers (W-0623): timer and alarm commands come next, so "stop" silences a ringing timer before it reaches the player.
            'timers' => fn () => app(\App\Services\Timers\SpokenTimers::class)->handle($uid, $t, $this->tz),
            // Spoken tasks, routines by name, and text messages. Each lives in its own class.
            'tasks' => fn () => app(SpokenTasks::class)->handle($uid, $t, $this->tz),
            'routines' => fn () => app(SpokenRoutines::class)->handle($uid, $t, $this->tz),
            'texts' => fn () => app(SpokenTexts::class)->handle($uid, $t),
            'screen_words' => fn () => $this->screenWords($uid, $t),
            // Lane guide-core: "connect my Facebook page", "set up Twilio": the guide of that service opens on the screen.
            'connect' => fn () => $this->connect($uid, $raw),
            'navigate' => fn () => $this->navigate($uid, $t),
            // Lane V1 (W-0973): the controls of the page in front by their names ("press save", "go to the members tab",
            // "set name to Ann"). Only a name the page reported acts; other words go on.
            'page' => fn () => app(Voice\PageVoice::class)->handle($uid, $raw),
            // Work row W-0914: with a live civic room in front, "raise my hand", "lower my hand", "join the hearing", "leave the room"
            // and "mute me" act in that room (Voice\RoomVoice). With no room in front the words go on ("mute me" to a phone call).
            // Work row W-0545: then the person's own room: "start my personal room", and with a private room in front "go live",
            // "turn on my camera", "invite a guest" and "end the call" (Voice\PersonalRoomVoice). A live civic room is asked first.
            'room' => fn () => app(Voice\RoomVoice::class)->spoken($uid, $raw) ?? app(Voice\PersonalRoomVoice::class)->spoken($uid, $raw),
            // Work row W-0544: "send my streams through Birch box", "send my streams straight from this box".
            'repeater' => fn () => app(\App\Services\Broadcast\SpokenRepeater::class)->handle($uid, $t),
            'lists' => fn () => $this->lists($uid, $t),
            'calendar' => fn () => $this->calendar($uid, $t),
            'player' => fn () => $this->player($uid, $t),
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
        $service = \App\Services\Integrations\ConnectGuides::asked($raw);
        if ($service === null) {
            return null;
        }
        $this->screen($uid, 'nav', \App\Services\Integrations\ConnectGuides::href($service));

        return \App\Services\Integrations\ConnectGuides::openLine($service);
    }

    private function navigate(string $uid, string $t): ?string
    {
        if (preg_match('/^(go )?(back)$/', $t)) {
            $this->screen($uid, 'back');

            return '';
        }
        if (preg_match('/^(?:show|open|go to|switch to|bring up|take me to)(?: me)?(?: my| the)? ([a-z]+)(?: page| tab| screen)?$/', $t, $m) && isset(self::PAGES[$m[1]])) {
            $this->screen($uid, 'nav', self::PAGES[$m[1]]);

            return '';
        }
        // Lane voice-join: the launcher pages by their spoken names ("open machines and network", "open the display box").
        if (preg_match('/^(?:show|open|go to|switch to|bring up|take me to)(?: me)? (.+?)(?: page| tab| screen)?$/', $t, $m)
            && ($href = app(\App\Services\Display\Launcher::class)->spoken($m[1])) !== null) {
            $this->screen($uid, 'nav', $href);

            return '';
        }
        if (preg_match('/^(go home|home screen)$/', $t)) {
            $this->open = 'close';
            $this->screen($uid, 'nav', '/workspace');

            return '';
        }
        if (preg_match('/^(?:scroll|page) (up|down)$/', $t, $m)) {
            $this->screen($uid, 'scroll', $m[1]);

            return '';
        }
        if (preg_match('/^(hide|close|dismiss)( that| this| the panel| the card)?$/', $t)) {
            $this->screen($uid, 'hide');

            return '';
        }
        if (preg_match('/^(what can i say|what can you do|voice commands|show the commands)$/', $t)) {
            $this->screen($uid, 'nav', '/workspace/voice');

            return __('You can say things like: show my calendar, next week, volume up, pause, take a note, or what is next. The list is on the screen.');
        }

        return null;
    }

    /** Asking for the waiting questions out loud, answering in your own words, or putting one off. */
    private function questions(string $uid, string $t, string $raw): ?string
    {
        $open = fn () => DB::table('assistant_questions')->where('user_id', $uid)->where('status', 'open')->orderByDesc('created_at')->first();
        if (preg_match('/^(new chat|start a new chat|new conversation)$/', $t)) {
            $this->screen($uid, 'chat', 'new');

            return '';
        }
        if (preg_match('/^(ask me my questions|ask me the questions|what do you need from me|any questions for me)$/', $t)) {
            $q = $open();
            if (! $q) {
                return __('I have no questions for you.');
            }
            Cache::put('jarvis:ask:'.$uid, 1, 600);
            $options = json_decode($q->options ?? 'null', true) ?: [];
            $list = collect($options)->values()->map(fn ($o, $i) => __('Option :number, :option.', ['number' => $i + 1, 'option' => $o]))->implode(' ');

            return trim($q->question.' '.$list);
        }
        if (preg_match('/^(save (it |that )?for later|decide later|ask me later|skip (that |this )?question)/', $t)) {
            $q = $open();
            if (! $q) {
                return null;
            }
            DB::table('assistant_questions')->where('id', $q->id)->update(['status' => 'deferred', 'updated_at' => now()]);

            return __('Saved for later.');
        }
        if (preg_match('/^(need more detail|i need more detail|elaborate later|more detail later)$/', $t)) {
            $q = $open();
            if (! $q) {
                return null;
            }
            DB::table('assistant_questions')->where('id', $q->id)->update(['status' => 'later_detail', 'updated_at' => now()]);

            return __('Saved until there is more detail.');
        }
        if (preg_match('/^(ask me the saved questions|bring back (the )?saved questions|ask me the questions i saved( for later)?)$/', $t)) {
            $n = DB::table('assistant_questions')->where('user_id', $uid)->whereIn('status', ['deferred', 'later_detail'])->update(['status' => 'open', 'updated_at' => now()]);
            if (! $n) {
                return __('There are no saved questions.');
            }
            Cache::put('jarvis:ask:'.$uid, 1, 600);

            return trans_choice('{1} :count saved question brought back.|[2,*] :count saved questions brought back.', $n, ['count' => $n]).' '.(string) $this->questions($uid, 'ask me my questions', '');
        }
        if (preg_match('/^\W*(?:my answer is|the answer is|answer with)\W+(.{2,})$/i', trim($raw), $m)) {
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
        if (! preg_match('/^(what is on (my|the) screen|whats on (my|the) screen|what am i looking at|read (this|the screen|it|this page)( to me| aloud)?)$/', $t)) {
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

        return trim(($title !== '' ? $title.'. ' : '').Str::limit((string) $ui['text'], str_starts_with($t, 'read') ? 900 : 300, ''));
    }

    private function brain(string $uid, string $t): ?string
    {
        if (! preg_match('/^(?:use|switch to) (?:the )?(local model|local|ollama|claude|main model|cloud model)$/', $t, $m)) {
            return null;
        }
        $local = in_array($m[1], ['local model', 'local', 'ollama'], true);
        if ($local && ! $this->integrations->load($uid, 'local_model')) {
            return __('No local model is connected. Connect it under Connected services.');
        }
        $this->choices->put($uid, 'voice', ['brain' => $local ? 'local' : 'main'] + ($this->choices->get($uid, 'voice') ?? []));

        return $local ? __('Using the local model.') : __('Using the main model.');
    }

    /** "Call Ann" reads the name back and waits for a spoken yes before anything is dialled. */
    private function dialByName(string $uid, string $t): ?string
    {
        if (! preg_match('/^(?:call|dial|phone) (?!me$)(.{2,60})$/', $t, $m)) {
            return null;
        }
        $who = trim($m[1]);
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
                return __('I found more than one: :list. Say the full name.', ['list' => $found->pluck('name')->implode(', ')]);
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
        if (! $c || ! preg_match('/^(yes|yes please|yeah|do it|call|go ahead|no|no thanks|dont)$/', $t)) {
            return null;
        }
        Cache::forget('jarvis:confirm:'.$uid);
        if (str_starts_with($t, 'no') || $t === 'dont') {
            return empty($c['act']) ? __('Not calling.') : __('Your calls stay as they are.');
        }
        $line = app(\App\Services\Outside\PhoneLine::class);
        if (! empty($c['act'])) {
            return $line->apply($uid, (string) $c['act'], (string) $c['name'], (string) $c['number']);
        }
        if (! $this->integrations->load($uid, 'phone') && $line->ready($uid)) {
            return $line->refusal($uid) ?? $line->call($uid, (string) $c['name'], (string) $c['number'])[1];
        }
        $domain = preg_replace('/[^A-Za-z0-9.\-]/', '', (string) ($this->integrations->load($uid, 'phone')['config']['sip_domain'] ?? ''));
        $client = $this->integrations->client($uid, 'phone');
        if (! $client || $domain === '') {
            return __('The phone is not fully set up.');
        }
        try {
            $ok = $client->post('/dial', ['uri' => 'sip:'.ltrim((string) preg_replace('/[^0-9+]/', '', $c['number']), '+').'@'.$domain])->successful();
        } catch (\Throwable) {
            return __('The phone service did not answer.');
        }

        return $ok ? __('Calling :name.', ['name' => $c['name']]) : __('The phone service refused the call.');
    }

    /** The television and the lights, through the person's own Home Assistant. Locks are never touched by voice. */
    /** A device the person connected directly, by the name they gave it. Null when no device has that name, so other commands can take the words. */
    private function things(string $uid, string $t): ?string
    {
        $n = null;
        if (preg_match('/^(pause|play|resume|stop|mute|unmute) (?:the |my )?(.+)$/', $t, $m)) {
            [$role, $name] = [$m[1] === 'resume' ? 'play' : $m[1], $m[2]];
        } elseif (preg_match('/^(next|skip|previous)(?: song| track)? on (?:the |my )?(.+)$/', $t, $m)) {
            [$role, $name] = [$m[1] === 'previous' ? 'previous' : 'next', $m[2]];
        } elseif (preg_match('/^(?:set )?(?:the |my )?(.+?) volume (?:to )?([a-z0-9 ]+?)(?: percent)?$/', $t, $m) && ! in_array($m[2], ['up', 'down'], true) && ($n = $this->number($m[2])) !== null) {
            [$role, $name] = ['set_volume', $m[1]];
        } elseif (preg_match('/^(?:the |my )?(.+?) volume (up|down)$/', $t, $m) || preg_match('/^turn (?:the |my )?(.+?) (up|down)$/', $t, $m)) {
            [$role, $name] = ['volume_'.$m[2], $m[1]];
        } elseif (preg_match('/^(?:turn |switch )?(?:the )?volume (up|down) on (?:the |my )?(.+)$/', $t, $m)) {
            [$role, $name] = ['volume_'.$m[1], $m[2]];
        } elseif (preg_match('/^(?:turn|switch) (on|off) (?:the |my )?(.+)$/', $t, $m)) {
            [$role, $name] = ['power_'.$m[1], $m[2]];
        } elseif (preg_match('/^(?:turn|switch) (?:the |my )?(.+) (on|off)$/', $t, $m)) {
            [$role, $name] = ['power_'.$m[2], $m[1]];
        } else {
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

    private function home(string $uid, string $t): ?string
    {
        $tv = null;
        $name = null;
        if (preg_match('/^(?:turn (on|off) (?:the )?(?:tv|television)|turn (?:the )?(?:tv|television) (on|off))$/', $t, $m)) {
            $tv = [($m[1] ?: ($m[2] ?? '')) === 'on' ? 'turn_on' : 'turn_off', []];
        } elseif (preg_match('/^(?:(?:tv|television) volume (up|down)|turn (?:the )?(?:tv|television) (up|down))$/', $t, $m)) {
            $tv = [($m[1] ?: ($m[2] ?? '')) === 'up' ? 'volume_up' : 'volume_down', []];
        } elseif (preg_match('/^(pause|play|resume) (?:the )?(?:tv|television)$/', $t, $m)) {
            $tv = [$m[1] === 'pause' ? 'media_pause' : 'media_play', []];
        } elseif (preg_match('/^(mute|unmute) (?:the )?(?:tv|television)$/', $t, $m)) {
            $tv = ['volume_mute', ['is_volume_muted' => $m[1] === 'mute']];
        } elseif (preg_match('/^(?:switch|set) (?:the )?(?:tv|television) to (.+)$/', $t, $m) || preg_match('/^(?:open|launch|put on) (.+) on (?:the )?(?:tv|television)$/', $t, $m)) {
            $tv = ['select_source', ['source' => $m[1]]];
        } elseif (preg_match('/^(?:turn|switch) (on|off) (?:the |my )?(.+)$/', $t, $m)) {
            [$on, $name] = [$m[1], $m[2]];
        } elseif (preg_match('/^(?:turn|switch) (?:the |my )?(.+) (on|off)$/', $t, $m)) {
            [$on, $name] = [$m[2], $m[1]];
        }
        if ($tv === null && $name === null) {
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
                    $match = collect($sources)->first(fn ($s) => str_replace(' ', '', strtolower($s)) === str_replace(' ', '', $data['source']));
                    if (! $match) {
                        return __('The TV has no input or app called :source.', ['source' => $data['source']]);
                    }
                    $data['source'] = $match;
                }

                return $client->post('/api/services/media_player/'.$service, ['entity_id' => $entity] + $data)->successful() ? '' : __('The TV refused that.');
            }
            $want = preg_replace('/ lights?$/', '', $name);
            $hit = collect($client->get('/api/states')->json() ?? [])
                ->filter(fn ($s) => in_array(explode('.', (string) ($s['entity_id'] ?? ''))[0], ['light', 'switch', 'fan', 'scene'], true))
                ->first(function ($s) use ($name, $want) {
                    $n = strtolower((string) ($s['attributes']['friendly_name'] ?? ''));

                    return $n === $name || $n === $want || $n === $want.' light';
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
        $page = ['mail' => '/workspace/inbox', 'email' => '/workspace/inbox', 'inbox' => '/workspace/inbox', 'contacts' => '/workspace/contacts',
            'notes' => '/workspace/notes', 'texts' => '/workspace/texts', 'messages' => '/workspace/texts'];
        $ordinal = ['first' => 1, 'second' => 2, 'third' => 3, 'fourth' => 4, 'fifth' => 5, 'sixth' => 6, 'seventh' => 7, 'eighth' => 8, 'ninth' => 9, 'tenth' => 10, 'last' => 0];
        $send = function (string $path, string $what) use ($uid): string {
            $this->screen($uid, 'list', $path.'|'.$what);

            return '';
        };
        if (preg_match('/^search (?:my )?(mail|email|inbox|contacts|notes|texts|messages) for (.+)$/', $t, $m)) {
            return $send($page[$m[1]], 'search:'.$m[2]);
        }
        if (preg_match('/^(?:find|look up) (?:a |the )?contact (.+)$/', $t, $m)) {
            return $send('/workspace/contacts', 'search:'.$m[1]);
        }
        if (preg_match('/^search for (.+)$/', $t, $m)) {
            return $send('', 'search:'.$m[1]);
        }
        if (preg_match('/^(?:show )?(?:me )?(?:my )?(unread|flagged|all) (?:mail|email|messages)$/', $t, $m)) {
            return $send('/workspace/inbox', 'filter:'.$m[1]);
        }
        if (preg_match('/^(?:show|open) (?:me )?(?:my |the )?(backlog|ideas|scratch pad|scratch|decisions|guide|all notes)$/', $t, $m)) {
            $section = ['backlog' => 'backlog', 'ideas' => 'idea', 'scratch pad' => 'scratch', 'scratch' => 'scratch', 'decisions' => 'decision', 'guide' => 'guide', 'all notes' => 'all'][$m[1]];

            return $send('/workspace/notes', 'section:'.$section);
        }
        if (preg_match('/^show (?:my )?(done|open|finished) tasks$/', $t, $m)) {
            return $send('/workspace/tasks', 'filter:'.($m[1] === 'open' ? 'open' : 'done'));
        }
        if (preg_match('/^(?:open|read|show) (?:the )?(first|second|third|fourth|fifth|sixth|seventh|eighth|ninth|tenth)(?: one| message| email| contact| thread)?$/', $t, $m)) {
            return $send('', 'open:'.$ordinal[$m[1]]);
        }
        if (preg_match('/^(?:open|read|show) number ([a-z0-9]+)$/', $t, $m) && ($n = $this->number($m[1])) !== null) {
            return $send('', 'open:'.$n);
        }
        if (preg_match('/^(next|previous) (?:message|email|mail)$/', $t, $m)) {
            return $send('/workspace/inbox', 'step:'.($m[1] === 'next' ? 1 : -1));
        }

        return null;
    }

    private function calendar(string $uid, string $t): ?string
    {
        $act = null;
        if (preg_match('/^(next|previous|last) (week|month|day)$/', $t, $m)) {
            $act = [$m[1] === 'next' ? 'next' : 'prev', $m[2]];
        } elseif (preg_match('/^(?:show )?(?:the )?(day|week|month) view$/', $t, $m)) {
            $act = ['view', $m[1]];
        } elseif (preg_match('/^(show today|go to today)$/', $t)) {
            $act = ['today', 'day'];
        }
        if ($act) {
            $this->screen($uid, 'calendar', $act[0].':'.$act[1]);

            return '';
        }
        if (preg_match('/^(what is next|whats next|what s next|next meeting|next appointment|when is my next (meeting|appointment))$/', $t)) {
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
        if (preg_match('/^(what is|whats|what s) (on|happening) (my calendar |the calendar )?tomorrow$|^what do i have (on )?tomorrow$/', $t)) {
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
            $said = $rows->map(fn ($e) => __(':title at :time', ['title' => $e->title, 'time' => SpokenTime::time(\Illuminate\Support\Carbon::parse((string) $e->starts_at)->setTimezone($this->tz))]))->implode(', ');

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

    private function player(string $uid, string $t): ?string
    {
        $act = match (true) {
            (bool) preg_match('/^pause( the)?( video| music| song| movie)?$/', $t) => 'pause',
            (bool) preg_match('/^(resume|play|continue)( the)?( video| music| song| movie)?$/', $t) => 'resume',
            (bool) preg_match('/^(stop|close) (the )?(video|music|song|movie|player)$/', $t) => 'close',
            (bool) preg_match('/^(next|skip)( video| song| track| episode| one)?$/', $t) => 'next',
            (bool) preg_match('/^(previous|last)( video| song| track| episode| one)$/', $t) => 'prev',
            (bool) preg_match('/^(make it small|small player|minimize( the)?( video| player)?|picture in picture)$/', $t) => 'small',
            // W-0554: "full screen" fills the display with a video. A sound file goes to the large size.
            (bool) preg_match('/^((go |make it |play it )?full ?screen|fill the screen|maximize( the)?( video| player)?)$/', $t) => 'full',
            (bool) preg_match('/^(make it big|big player|(leave|exit|close|stop) full ?screen)$/', $t) => 'big',
            (bool) preg_match('/^(subtitles?( on)?|show (the )?subtitles|turn on (the )?subtitles)$/', $t) => 'subson',
            (bool) preg_match('/^(subtitles? off|hide (the )?subtitles|turn off (the )?subtitles|no subtitles)$/', $t) => 'subsoff',
            (bool) preg_match('/^(skip forward|fast forward|forward thirty seconds)$/', $t) => 'forward',
            (bool) preg_match('/^(skip back|rewind|go back thirty seconds)$/', $t) => 'rewind',
            default => null,
        };
        if ($act === null && preg_match('/^(?:go to|jump to|skip to) ([a-z0-9 ]+?) minutes?(?: in)?$/', $t, $m) && ($n = $this->number($m[1])) !== null) {
            $act = 'goto:'.($n * 60);
        }
        if ($act === null && preg_match('/^(show|hide)( me)?( the)? (playlist|up next)$/', $t, $m)) {
            $act = $m[1] === 'show' ? 'playlist' : 'noplaylist';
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
        if (preg_match('/^(close|exit|leave) (home assistant|zabbix|the app)$/', $t)) {
            $this->open = 'close';

            return '';
        }
        if (! preg_match('/^(?:open|show|go to|launch) (home assistant|zabbix)$/', $t, $m)) {
            return null;
        }
        $id = $m[1] === 'zabbix' ? 'zabbix' : 'home_assistant';
        $url = (string) ($this->integrations->load($uid, $id)['config']['base_url'] ?? '');
        if ($url === '') {
            return __(':value is not connected.', ['value' => ucfirst($m[1])]);
        }
        $this->open = $url;

        return '';
    }

    /** Where the words panel sits and how solid it is. */
    private function panel(string $uid, string $t): ?string
    {
        if (preg_match('/^(?:move )?(?:the )?panel (?:to )?(?:the )?(left|right|top|bottom)$/', $t, $m)) {
            $this->screen($uid, 'panel', 'pos:'.$m[1]);
        } elseif (preg_match('/^(?:set )?(?:the )?panel opacity (?:to )?([a-z0-9 ]+?)(?: percent)?$/', $t, $m) && ($n = $this->number($m[1])) !== null) {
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
        if (preg_match('/^(?:turn )?(?:the )?volume (up|down)(?: by ([a-z0-9 ]+?))?$/', $t, $m) || preg_match('/^turn (?:it |the volume )?(up|down)$/', $t, $m)) {
            $step = (isset($m[2]) ? ($this->number($m[2]) ?? 10) : 10) * ($m[1] === 'up' ? 1 : -1);
        } elseif (preg_match('/^(louder|quieter)$/', $t, $m)) {
            $step = $m[1] === 'louder' ? 10 : -10;
        } elseif (preg_match('/^(?:set )?(?:the )?volume (?:to )?([a-z0-9 ]+?)(?: percent)?$/', $t, $m) && ($n = $this->number($m[1])) !== null) {
            [$action, $value] = ['volume', $n];
        } elseif (preg_match('/^(mute|unmute)( the)?( speaker| sound| volume)?$/', $t, $m)) {
            [$action, $value] = ['speaker_mute', $m[1] === 'mute'];
        } elseif (preg_match('/^(mute (the )?(mic|microphone)|stop listening)$/', $t)) {
            [$action, $value] = ['mic_mute', true];
        } elseif (preg_match('/^(?:turn )?(?:the )?camera (on|off)$|^turn (on|off) (?:the )?camera$/', $t, $m)) {
            [$action, $value] = ['camera', ($m[1] ?: ($m[2] ?? '')) === 'on'];
        }
        if ($action === null && $step === 0) {
            return null;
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
        $n = ctype_digit($s) ? (int) $s : (self::NUMBERS[$s] ?? null);

        return $n === null ? null : max(0, min(100, $n));
    }

    private function call(string $uid, string $t): ?string
    {
        $action = match (true) {
            (bool) preg_match('/^(hang up|end (the )?call)$/', $t) => 'hangup',
            (bool) preg_match('/^(hold( the call)?|put (them|it) on hold)$/', $t) => 'hold',
            (bool) preg_match('/^(resume( the)? call|take (them )?off hold)$/', $t) => 'resume',
            (bool) preg_match('/^(mute me|mute my microphone on the call)$/', $t) => 'mute',
            (bool) preg_match('/^answer( the (call|phone))?$/', $t) => 'answer',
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
            (bool) preg_match('/^(short answers|keep it short|be brief|shorter answers)$/', $t) => ['short' => true],
            (bool) preg_match('/^(long answers|full answers|longer answers)$/', $t) => ['short' => false],
            (bool) preg_match('/^(read( your)? answers aloud|speak your answers|talk to me)$/', $t) => ['read_aloud' => true],
            (bool) preg_match('/^(stop reading( your)? answers( aloud)?|do not read( your)? answers( aloud)?|dont read( your)? answers( aloud)?|text only)$/', $t) => ['read_aloud' => false],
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
            if (preg_match('/^(cancel|cancel it|cancel that|cancel the reply|never mind|nevermind|discard it|drop it|forget it)$/', $t)) {
                Cache::forget($key);

                return __('Reply dropped. Nothing was sent.');
            }
            // The reply was asked for with no words yet. Whatever is said next is the reply.
            if ($draft['body'] === null) {
                return $this->refused($uid, 'inbox') ?? $this->heardReply($uid, $draft, $raw);
            }
            if (preg_match('/^\W*(?:change it to|make it say|instead say)\W+(.+)$/isu', trim($raw), $m)) {
                return $this->refused($uid, 'inbox') ?? $this->heardReply($uid, $draft, $m[1]);
            }
            if (preg_match('/^(read it back|read that back|read the reply|read the reply back|read back the reply|read my reply)$/', $t)) {
                return $this->refused($uid, 'inbox') ?? $this->heardReply($uid, $draft, (string) $draft['body']);
            }
            // The read-back ends with a question, so a plain yes or no is an answer to it.
            if (preg_match('/^(send|send it|send that|send the reply|yes|yes please|yeah|yes send it|ok send it|okay send it)$/', $t)) {
                return $this->refused($uid, 'inbox') ?? $this->fileReply($uid, $draft);
            }
            if (preg_match('/^(no|no thanks|dont|dont send it|do not send it)$/', $t)) {
                Cache::forget($key);

                return __('Reply dropped. Nothing was sent.');
            }
        }
        // W-0568: copies the connected mailboxes now. The copy runs apart, so the answer comes at once.
        if (preg_match('/^(get|fetch|copy|check for)( me)?( my| the| any)?( new)? (mail|email|emails)( now)?$/', $t)) {
            if (($no = $this->refused($uid, 'inbox')) !== null) {
                return $no;
            }
            // The Microsoft and Google accounts of the person are copied the same way (App\Jobs\CopyAccount).
            $n = app(\App\Services\Mailboxes\Mailboxes::class)->copyAll($uid) + \App\Jobs\CopyAccount::all($uid);

            return $n === 0 ? __('You have no connected mailbox. Connect one on the mail page.') : __('I am getting your new mail. Say read my mail in a moment.');
        }
        if (preg_match('/^(read|check)( me)?( my| the)?( unread| new)? (mail|email|emails|inbox)$/', $t)) {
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
        if (preg_match('/^read( me)?( the)? next( one| mail| email| message)?$/', $t)) {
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
        $again = (bool) preg_match('/^(read (it|that)( one)? again|repeat (it|that)|say (it|that) again)$/', $t);
        $mark = preg_match('/^(?:mark (?:(?:it|that|this)(?: one)? )?(?:as )?(read|unread)|(flag|unflag) (?:it|that|this)(?: one)?)$/', $t, $k) ? $k : null;
        $reply = preg_match('/^reply\b/', $t) && preg_match('/^\W*(?:(?:please|can you|could you|would you)\W+)?reply\b(?:\s+to\s+(?:it|that|this|him|her|them))?[\s,.:]*(?:(?:saying|with)\b[\s,.:]*)?(.*)$/isu', trim($raw), $r) ? trim($r[1]) : null;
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
        if (! $m) {
            return __('Say read my mail first.');
        }
        if ($again) {
            return $this->mailWords($m);
        }
        if ($mark !== null) {
            $set = ($mark[1] ?? '') !== '' ? ['is_read' => $mark[1] === 'read'] : ['is_flagged' => $mark[2] === 'flag'];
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
        if (! preg_match('/^(?:what is|whats|what s) (.{2,60}?) (phone number|cell number|mobile number|number|phone|email address|email|mail address)$/', $t, $m)
            || preg_match('/^(my|your|our|the|a|an|that|this|his|her|their|its)( |$)/', $m[1])) {
            // "What is the best phone" is a question for the assistant, not a contact.
            return null;
        }
        $mail = str_contains($m[2], 'mail');
        // The apostrophe is gone by now, so "anns" is tried as said and then as "ann".
        $names = array_unique([$m[1], preg_replace('/ ?s$/', '', $m[1])]);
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
        $exact = $found->filter(fn ($c) => strtolower((string) $c->name) === $name)->values();
        if ($found->count() > 1 && $exact->count() !== 1) {
            return __('I found more than one: :list. Say the full name.', ['list' => $found->pluck('name')->implode(', ')]);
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
        if (preg_match('/^read( me)?( my| the)? (newest|latest|last)( unread)? (mail|email|message)$/', $t)) {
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
