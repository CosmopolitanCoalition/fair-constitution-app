<?php

namespace App\Services\Assistant;

use App\Services\Integrations\Integrations;
use App\Services\Node\NodeChoices;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Spoken commands that need no model: move around the screen, the calendar, the player, the room
 * devices, the call and the answer style. A command that is not known here returns null and goes on
 * to the assistant. Every command acts as the key's owner on their own rows.
 */
class VoiceCommands
{
    private const PAGES = [
        'home' => '/workspace', 'phone' => '/workspace/phone', 'receptionist' => '/workspace/receptionist', 'calendar' => '/workspace/calendar',
        'texts' => '/workspace/texts', 'messages' => '/workspace/texts', 'contacts' => '/workspace/contacts',
        'mail' => '/workspace/inbox', 'email' => '/workspace/inbox', 'inbox' => '/workspace/inbox',
        'jarvis' => '/workspace/jarvis', 'chats' => '/workspace/jarvis', 'voice' => '/workspace/voice',
        'workflows' => '/workspace/pipelines', 'pipelines' => '/workspace/pipelines',
        'media' => '/workspace/media', 'videos' => '/workspace/media', 'music' => '/workspace/media',
        'notes' => '/workspace/notes', 'tasks' => '/workspace/tasks', 'system' => '/node/health', 'health' => '/node/health',
        'devices' => '/workspace/devices', 'questions' => '/workspace/questions',
        'settings' => '/connections/services', 'services' => '/connections/services',
    ];

    private const NUMBERS = ['zero' => 0, 'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8,
        'nine' => 9, 'ten' => 10, 'fifteen' => 15, 'twenty' => 20, 'twenty five' => 25, 'thirty' => 30, 'forty' => 40, 'fifty' => 50,
        'sixty' => 60, 'seventy' => 70, 'seventy five' => 75, 'eighty' => 80, 'ninety' => 90, 'hundred' => 100, 'one hundred' => 100];

    private string $tz = 'UTC';

    /** A web address the display should open over Statecraft, or "close". The room loop does it. */
    public ?string $open = null;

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

    private function screen(string $uid, string $act, string $arg = ''): void
    {
        Cache::put('jarvis:act:'.$uid, ['n' => (string) Str::uuid(), 'act' => $act, 'arg' => $arg, 'at' => time()], 60);
    }

    /** What to say back, or null when this is not a command. An empty string means: done, say nothing. */
    public function handle(string $uid, string $text, ?string $tz = null): ?string
    {
        $this->tz = $tz && in_array($tz, \DateTimeZone::listIdentifiers(), true) ? $tz : (string) config('app.timezone');
        $t = trim((string) preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9 ]+/', ' ', strtolower(str_replace("'", '', $text)))));
        $t = trim((string) preg_replace('/^(please|can you|could you|would you) /', '', preg_replace('/ (please|for me)$/', '', $t)));
        if ($t === '') {
            return null;
        }

        return $this->confirm($uid, $t) ?? $this->questions($uid, $t, $text) ?? $this->screenWords($uid, $t) ?? $this->navigate($uid, $t) ?? $this->lists($uid, $t) ?? $this->calendar($uid, $t) ?? $this->player($uid, $t) ?? $this->devices($uid, $t)
            ?? $this->apps($uid, $t) ?? $this->panel($uid, $t) ?? $this->things($uid, $t) ?? $this->home($uid, $t) ?? $this->dialByName($uid, $t) ?? $this->brain($uid, $t) ?? $this->call($uid, $t) ?? $this->style($uid, $t) ?? $this->readOut($uid, $t);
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

            return 'You can say things like: show my calendar, next week, volume up, pause, take a note, or what is next. The list is on the screen.';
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
                return 'I have no questions for you.';
            }
            Cache::put('jarvis:ask:'.$uid, 1, 600);
            $options = json_decode($q->options ?? 'null', true) ?: [];
            $list = collect($options)->values()->map(fn ($o, $i) => 'Option '.($i + 1).', '.$o.'.')->implode(' ');

            return trim($q->question.' '.$list);
        }
        if (preg_match('/^(save (it |that )?for later|decide later|ask me later|skip (that |this )?question)/', $t)) {
            $q = $open();
            if (! $q) {
                return null;
            }
            DB::table('assistant_questions')->where('id', $q->id)->update(['status' => 'deferred', 'updated_at' => now()]);

            return 'Saved for later.';
        }
        if (preg_match('/^(need more detail|i need more detail|elaborate later|more detail later)$/', $t)) {
            $q = $open();
            if (! $q) {
                return null;
            }
            DB::table('assistant_questions')->where('id', $q->id)->update(['status' => 'later_detail', 'updated_at' => now()]);

            return 'Saved until there is more detail.';
        }
        if (preg_match('/^(ask me the saved questions|bring back (the )?saved questions|ask me the questions i saved( for later)?)$/', $t)) {
            $n = DB::table('assistant_questions')->where('user_id', $uid)->whereIn('status', ['deferred', 'later_detail'])->update(['status' => 'open', 'updated_at' => now()]);
            if (! $n) {
                return 'There are no saved questions.';
            }
            Cache::put('jarvis:ask:'.$uid, 1, 600);

            return $n.' saved '.Str::plural('question', $n).' brought back. '.(string) $this->questions($uid, 'ask me my questions', '');
        }
        if (preg_match('/^\W*(?:my answer is|the answer is|answer with)\W+(.{2,})$/i', trim($raw), $m)) {
            $q = $open();
            if (! $q) {
                return null;
            }
            app(Approvals::class)->answer($uid, $q, trim($m[1]));

            return 'Answer saved.';
        }

        return null;
    }

    private function screenWords(string $uid, string $t): ?string
    {
        if (! preg_match('/^(what is on (my|the) screen|whats on (my|the) screen|what am i looking at|read (this|the screen|it|this page)( to me| aloud)?)$/', $t)) {
            return null;
        }
        $ui = Cache::get('jarvis:ui:'.$uid);
        if (! $ui || trim((string) ($ui['text'] ?? '')) === '') {
            return 'I cannot see a screen right now.';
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
            return 'No local model is connected. Connect it under Connected services.';
        }
        $this->choices->put($uid, 'voice', ['brain' => $local ? 'local' : 'main'] + ($this->choices->get($uid, 'voice') ?? []));

        return $local ? 'Using the local model.' : 'Using the main model.';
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
            $found = DB::table('crm_contacts')->where('user_id', $uid)->whereNull('deleted_at')->whereNotNull('phone')->where('contact_class', '!=', 'blocked')
                ->whereRaw('lower(name) like ?', ['%'.addcslashes($who, '%_\\').'%'])->orderBy('name')->limit(4)->get(['name', 'phone']);
            if ($found->isEmpty()) {
                return 'I do not have a number for '.$who.'.';
            }
            if ($found->count() > 1) {
                return 'I found more than one: '.$found->pluck('name')->implode(', ').'. Say the full name.';
            }
            [$name, $number] = [$found[0]->name, $found[0]->phone];
        }
        if (! $this->integrations->load($uid, 'phone')) {
            return 'The phone is not connected.';
        }
        Cache::put('jarvis:confirm:'.$uid, ['number' => $number, 'name' => $name], 45);

        return 'Call '.$name.'? Say yes or no.';
    }

    private function confirm(string $uid, string $t): ?string
    {
        $c = Cache::get('jarvis:confirm:'.$uid);
        if (! $c || ! preg_match('/^(yes|yes please|yeah|do it|call|go ahead|no|no thanks|dont)$/', $t)) {
            return null;
        }
        Cache::forget('jarvis:confirm:'.$uid);
        if (str_starts_with($t, 'no') || $t === 'dont') {
            return 'Not calling.';
        }
        $domain = preg_replace('/[^A-Za-z0-9.\-]/', '', (string) ($this->integrations->load($uid, 'phone')['config']['sip_domain'] ?? ''));
        $client = $this->integrations->client($uid, 'phone');
        if (! $client || $domain === '') {
            return 'The phone is not fully set up.';
        }
        try {
            $ok = $client->post('/dial', ['uri' => 'sip:'.ltrim((string) preg_replace('/[^0-9+]/', '', $c['number']), '+').'@'.$domain])->successful();
        } catch (\Throwable) {
            return 'The phone service did not answer.';
        }

        return $ok ? 'Calling '.$c['name'].'.' : 'The phone service refused the call.';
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
            return 'Home Assistant is not connected.';
        }
        try {
            if ($tv !== null) {
                $entity = (string) ($this->integrations->load($uid, 'home_assistant')['config']['tv_entity'] ?? '');
                if ($entity === '') {
                    return 'Set the TV entity under Connected services.';
                }
                [$service, $data] = $tv;
                if ($service === 'select_source') {
                    $sources = $client->get('/api/states/'.$entity)->json('attributes.source_list') ?? [];
                    $match = collect($sources)->first(fn ($s) => str_replace(' ', '', strtolower($s)) === str_replace(' ', '', $data['source']));
                    if (! $match) {
                        return 'The TV has no input or app called '.$data['source'].'.';
                    }
                    $data['source'] = $match;
                }

                return $client->post('/api/services/media_player/'.$service, ['entity_id' => $entity] + $data)->successful() ? '' : 'The TV refused that.';
            }
            $want = preg_replace('/ lights?$/', '', $name);
            $hit = collect($client->get('/api/states')->json() ?? [])
                ->filter(fn ($s) => in_array(explode('.', (string) ($s['entity_id'] ?? ''))[0], ['light', 'switch', 'fan', 'scene'], true))
                ->first(function ($s) use ($name, $want) {
                    $n = strtolower((string) ($s['attributes']['friendly_name'] ?? ''));

                    return $n === $name || $n === $want || $n === $want.' light';
                });
            if (! $hit) {
                return 'I do not know a device called '.$name.'.';
            }
            $domain = explode('.', $hit['entity_id'])[0];

            return $client->post("/api/services/{$domain}/turn_{$on}", ['entity_id' => $hit['entity_id']])->successful() ? 'Done.' : 'Home Assistant refused that.';
        } catch (\Throwable) {
            return 'Home Assistant did not answer.';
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
            $e = DB::table('personal_events')->where(fn ($w) => $w->where('user_id', $uid)->orWhereIn('calendar_id', app(\App\Services\Household\Households::class)->shared($uid, 'personal_calendars')))->whereNull('deleted_at')->where('status', '!=', 'cancelled')
                ->where('starts_at', '>=', now())->orderBy('starts_at')->first(['title', 'starts_at', 'location']);

            return $e ? 'Next is '.$e->title.', '.$this->when((string) $e->starts_at).($e->location ? ', at '.$e->location : '').'.' : 'Nothing else is on your calendar.';
        }

        return null;
    }

    private function when(string $utc): string
    {
        $d = \Illuminate\Support\Carbon::parse($utc)->setTimezone($this->tz);

        return ($d->isSameDay(now($this->tz)) ? 'today' : ($d->isSameDay(now($this->tz)->addDay()) ? 'tomorrow' : 'on '.$d->format('l F j'))).' at '.$d->format('g:i A');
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
            (bool) preg_match('/^(full screen|make it big|big player|maximize( the)?( video| player)?)$/', $t) => 'big',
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
            return ucfirst($m[1]).' is not connected.';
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
            return 'I cannot control the room devices for this account.';
        }
        if ($step !== 0) {
            $now = $this->room->state();
            [$action, $value] = ['volume', max(0, min(100, (int) ($now['speaker']['volume'] ?? 50) + $step))];
        }
        if ($this->room->act($action, $value) === null) {
            return 'The room devices did not answer.';
        }

        return match ($action) {
            'volume' => 'Volume '.$value.'.',
            'mic_mute' => 'Microphone off. Press the Mic button on the screen to turn me back on.',
            'camera' => $value ? 'Camera on.' : 'Camera off.',
            default => $value ? '' : 'Sound on.',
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
            return 'The phone is not connected.';
        }
        try {
            return $client->post('/'.$action)->successful() ? '' : 'The phone service refused that.';
        } catch (\Throwable) {
            return 'The phone service did not answer.';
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

        return 'Done.';
    }

    private function readOut(string $uid, string $t): ?string
    {
        if (preg_match('/^read( me)?( my| the)? (newest|latest|last)( unread)? (mail|email|message)$/', $t)) {
            $m = DB::table('mail_messages')->where('user_id', $uid)->whereNull('deleted_at')->orderByDesc('received_at')->first();
            if (! $m) {
                return 'You have no mail.';
            }
            $body = trim((string) preg_replace('/\s+/', ' ', strip_tags((string) ($m->body ?: $m->preview ?: ''))));

            return 'From '.($m->from_name ?: 'an unknown sender').'. '.($m->subject ?: 'No subject').'. '.Str::limit($body, 600, '');
        }

        return null;
    }
}
