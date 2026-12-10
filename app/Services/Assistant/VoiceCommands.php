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
        'home' => '/workspace', 'phone' => '/workspace/phone', 'calendar' => '/workspace/calendar',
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

        return $this->questions($uid, $t, $text) ?? $this->navigate($uid, $t) ?? $this->lists($uid, $t) ?? $this->calendar($uid, $t) ?? $this->player($uid, $t) ?? $this->devices($uid, $t)
            ?? $this->call($uid, $t) ?? $this->style($uid, $t) ?? $this->readOut($uid, $t);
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
            $e = DB::table('personal_events')->where('user_id', $uid)->whereNull('deleted_at')->where('status', '!=', 'cancelled')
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
            (bool) preg_match('/^(skip forward|fast forward|forward thirty seconds)$/', $t) => 'forward',
            (bool) preg_match('/^(skip back|rewind|go back thirty seconds)$/', $t) => 'rewind',
            default => null,
        };
        if ($act === null) {
            return null;
        }
        $this->screen($uid, 'media', $act);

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
        $this->choices->put($uid, 'voice', ['short' => (bool) $v['short'], 'read_aloud' => (bool) $v['read_aloud']]);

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
