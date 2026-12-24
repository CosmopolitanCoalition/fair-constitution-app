<?php

namespace App\Services\Timers;

use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\SpokenTasks;
use App\Support\SpokenTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane timers (W-0623): spoken and typed timer commands that need no model.
 *
 * "set a ten minute timer", "set a timer for 5 minutes called eggs", "set an alarm for 7 am",
 * "how long is left", "pause the timer", "resume the timer", "add two minutes to the timer",
 * "snooze", "cancel the eggs timer", "cancel all timers", "what timers do I have", and "stop"
 * while a timer rings. Every command acts on the speaker's own timers only. The person's own
 * switch for the timers tool is checked first.
 *
 * The voice loop reaches this through VoiceCommands. The assistant's phrase router and a model
 * reach it through the tool tmr_timers, which passes the person's words.
 */
class SpokenTimers
{
    /** The tool id in the tool catalog. */
    public const TOOL = 'tmr_timers';

    /** Words at the end that let the shared display of the household show the timer. */
    private const ROOM = '/ (?:for the room|for everyone|for the house|on the tv|on the screen)$/';

    public function __construct(private readonly Timers $timers, private readonly AssistantAccess $access) {}

    /**
     * What to say back, or null when the words are not a timer command. $t is lower case with no
     * punctuation. $tz is the speaker's time zone, for alarms.
     */
    public function handle(string $uid, string $t, string $tz = 'UTC'): ?string
    {
        if (! Timers::ready()) {
            return null;
        }
        $t = trim((string) preg_replace('/^(?:hey |ok |okay )?(?:please |can you |could you |would you )?/', '', $t));
        $room = (bool) preg_match(self::ROOM, $t);
        $t = trim((string) preg_replace(self::ROOM, '', $t));

        // "stop" and its kin silence a ringing timer. With nothing ringing they go on to other commands, such as the player.
        if (preg_match('/^(?:stop|stop it|stop ringing|ok|okay|dismiss|dismiss it|silence|quiet|enough|thanks|thank you|turn it off|got it|i heard you)$/', $t)) {
            $ringing = array_values(array_filter($this->timers->active($uid), fn ($r) => $r->status === 'ringing'));
            if ($ringing === []) {
                return null;
            }

            return $this->refused($uid) ?? $this->dismissAll($uid, $ringing);
        }
        if (($start = $this->startWords($t)) !== null) {
            return $this->refused($uid) ?? $this->start($uid, $start['seconds'], $start['name'], $room);
        }
        if (preg_match('/^(?:set|make|create|start)(?: me)?(?: an| a| another)? alarm (?:for|at) (.+?)(?: (?:called|named) (.+))?$/', $t, $m)
            || preg_match('/^(?:wake me|wake me up|get me up) (?:at|by) (.+)$/', $t, $m)
            || preg_match('/^alarm (?:for|at) (.+)$/', $t, $m)) {
            $at = TimerWords::clock($m[1], $tz);
            if ($at === null) {
                return __('Say the time for the alarm, for example: set an alarm for 7 am.');
            }

            return $this->refused($uid) ?? $this->alarm($uid, $at, (string) ($m[2] ?? ''), $room, $tz);
        }
        if (preg_match('/^(?:how (?:much time|long) (?:is |do i have )?(?:left|remaining)|how much longer|how long left|time left)(?: (?:on|for) (?:the |my )?(.+))?$/', $t, $m)
            || preg_match('/^(?:whats|what is) left on (?:the |my )?(.+)$/', $t, $m)
            || preg_match('/^check (?:the |my )?(.*?)(?:timer|alarm)s?$/', $t, $m)) {
            return $this->refused($uid) ?? $this->left($uid, self::target((string) ($m[1] ?? '')));
        }
        if (preg_match('/^(?:what|which) (?:timers|alarms)(?: do i have| are (?:running|set|on))?$/', $t)
            || preg_match('/^(?:list|read|read me|tell me|what are) (?:my |the )?(?:timers|alarms)$/', $t)
            || preg_match('/^(?:do i have|are there) any (?:timers|alarms)(?: (?:running|set|on))?$/', $t)) {
            return $this->refused($uid) ?? $this->left($uid, '');
        }
        if (preg_match('/^(?:pause|hold|freeze) (?:the |my )?(.*?)timer$/', $t, $m)) {
            return $this->refused($uid) ?? $this->act($uid, 'pause', self::target($m[1]));
        }
        if (preg_match('/^(?:resume|continue|unpause|restart|start) (?:the |my )(.*?)timer(?: again)?$/', $t, $m)
            || preg_match('/^(?:resume|continue|unpause) (?:the |my )?(.*?)timer(?: again)?$/', $t, $m)) {
            return $this->refused($uid) ?? $this->act($uid, 'resume', self::target($m[1]));
        }
        if (preg_match('/^(?:add|put) (.+?) (?:to|on) (?:the |my )?(.*?)(?:timer|alarm)$/', $t, $m) && TimerWords::duration($m[1]) !== null) {
            return $this->refused($uid) ?? $this->act($uid, 'add', self::target($m[2]), (int) TimerWords::duration($m[1]));
        }
        if (preg_match('/^(?:add|another) (.+?)(?: more)?$/', $t, $m) && TimerWords::duration($m[1]) !== null && $this->timers->active($uid) !== []) {
            return $this->refused($uid) ?? $this->act($uid, 'add', '', (int) TimerWords::duration($m[1]));
        }
        if (preg_match('/^snooze(?: it)?(?: for (.+))?$/', $t, $m)) {
            $seconds = isset($m[1]) ? TimerWords::duration($m[1]) : 300;
            if ($seconds === null) {
                return __('Say how long to snooze, for example: snooze for five minutes.');
            }

            return $this->refused($uid) ?? $this->act($uid, 'add', '', $seconds, true);
        }
        if (preg_match('/^(?:cancel|stop|delete|remove|clear|turn off|end) (?:all|all the|all my|every) (?:timers|alarms|timers and alarms)$/', $t)) {
            return $this->refused($uid) ?? $this->cancelAll($uid);
        }
        if (preg_match('/^(?:cancel|stop|delete|remove|clear|turn off|end) (?:the |my )?(.*?)(?:timer|alarm)s?$/', $t, $m)) {
            // "turn off the smoke alarm" names a device when the person has no timer or alarm. The device commands take it.
            if (str_starts_with($t, 'turn off ') && $this->timers->active($uid) === []) {
                return null;
            }
            return $this->refused($uid) ?? $this->act($uid, 'cancel', self::target($m[1]));
        }

        return null;
    }

    /**
     * The length and the name of a new timer, or null when the words do not start one.
     *
     * @return array{seconds: int, name: string}|null
     */
    private function startWords(string $t): ?array
    {
        $verb = '(?:set|start|make|create|put on|begin)(?: me)?(?: a| an| another)?';
        $tries = [
            // "set a timer for ten minutes called eggs", "set a timer for 5 minutes for the pasta"
            ['/^'.$verb.' timer (?:for|of) (.+?)(?: (?:called|named|for) (.+))?$/', 1, 2],
            // "set a pasta timer for ten minutes"
            ['/^'.$verb.' (.+?) timer (?:for|of) (.+)$/', 2, 1],
            // "set a ten minute timer", "set a ten minute timer for the eggs"
            ['/^'.$verb.' (.+?) timer(?: (?:called|named|for) (.+))?$/', 1, 2],
            // "ten minute timer", "timer for ten minutes"
            ['/^(?:a )?(.+?) timer$/', 1, 0],
            ['/^timer (?:for )?(.+)$/', 1, 0],
        ];
        foreach ($tries as [$re, $durAt, $nameAt]) {
            if (! preg_match($re, $t, $m)) {
                continue;
            }
            $seconds = TimerWords::duration((string) $m[$durAt]);
            if ($seconds !== null) {
                $name = $nameAt > 0 ? (string) ($m[$nameAt] ?? '') : '';

                return ['seconds' => $seconds, 'name' => trim((string) preg_replace('/^(?:the|my) /', '', $name))];
            }
        }

        return null;
    }

    private function start(string $uid, int $seconds, string $name, bool $room): string
    {
        $r = $this->timers->start($uid, $seconds, ucfirst($name), $room);
        if (is_string($r)) {
            return $r;
        }
        // Lane wi-voice-state-card: the screen shows a card of the new timer, with Open and Undo.
        app(\App\Services\Assistant\TurnResult::class)->made('timer', (string) ($r['id'] ?? ''), ($name !== '' ? ucfirst($name).', ' : '').TimerWords::say($seconds), __('Timers'));

        $length = TimerWords::say($seconds);

        return ($name !== '' ? __('Timer :name set for :length.', ['name' => $name, 'length' => $length]) : __('Timer set for :length.', ['length' => $length])).($room ? ' '.__('It shows on the shared screen.') : '');
    }

    private function alarm(string $uid, \Illuminate\Support\Carbon $at, string $name, bool $room, string $tz): string
    {
        $r = $this->timers->alarm($uid, $at, ucfirst(trim($name)), $room);
        if (is_string($r)) {
            return $r;
        }
        $local = $at->copy()->setTimezone($tz);
        $time = SpokenTime::time($local);
        $today = $local->isSameDay(now($tz));
        // Lane wi-voice-state-card: the screen shows a card of the new alarm, with Open and Undo.
        app(\App\Services\Assistant\TurnResult::class)->made('alarm', (string) ($r['id'] ?? ''), (trim($name) !== '' ? ucfirst(trim($name)).', ' : '').($today ? __(':time today', ['time' => $time]) : __(':time tomorrow', ['time' => $time])), __('Alarms'));

        return $today ? __('Alarm set for :time today.', ['time' => $time]) : __('Alarm set for :time tomorrow.', ['time' => $time]);
    }

    /** The time left on one named timer, or on every active timer of the person. */
    private function left(string $uid, string $target): string
    {
        $pick = $this->pick($uid, $target, null);
        if (is_string($pick)) {
            return $pick;
        }
        $parts = [];
        foreach ($pick as $r) {
            $parts[] = $this->line($r);
        }
        if (count($pick) === 1) {
            return $parts[0];
        }

        return __('You have :count timers.', ['count' => count($pick)]).' '.implode(' ', $parts);
    }

    /** One timer as a sentence: what it is and how long is left. */
    private function line(object $r): string
    {
        $what = self::spokenName($r);
        $left = $this->timers->secondsLeft($r);

        return match ((string) $r->status) {
            'ringing' => __(':what is ringing now.', ['what' => Str::ucfirst($what)]),
            'paused' => __(':what is paused with :left left.', ['what' => Str::ucfirst($what), 'left' => TimerWords::say($left)]),
            default => $r->kind === 'alarm'
                ? __(':what rings in :left.', ['what' => Str::ucfirst($what), 'left' => TimerWords::say($left)])
                : __(':left left on :what.', ['left' => TimerWords::say($left), 'what' => $what]),
        };
    }

    /** Pause, resume, add time or cancel one timer the words name. */
    private function act(string $uid, string $act, string $target, int $seconds = 0, bool $snooze = false): string
    {
        $status = match ($act) {
            'pause' => 'running',
            'resume' => 'paused',
            default => null,
        };
        // A snooze, a plain "add" and a plain "cancel" act on the ringing timer first.
        $pick = $this->pick($uid, $target, $status, $snooze || ($target === '' && in_array($act, ['add', 'cancel'], true)));
        if (is_string($pick)) {
            return $pick;
        }
        if (count($pick) > 1) {
            return __('You have :count timers: :value. Say which one.', ['count' => count($pick), 'value' => implode(', ', array_map(fn ($r) => self::spokenName($r), $pick))]);
        }
        $r = $pick[0];
        $done = match ($act) {
            'pause' => $this->timers->pause($uid, (string) $r->id),
            'resume' => $this->timers->resume($uid, (string) $r->id),
            'add' => $this->timers->add($uid, (string) $r->id, $seconds),
            default => $this->timers->cancel($uid, (string) $r->id),
        };
        if (is_string($done)) {
            return $done;
        }
        $what = self::spokenName($r);

        return match ($act) {
            'pause' => __('Paused :what with :remaining_seconds left.', ['what' => $what, 'remaining_seconds' => TimerWords::say((int) $done['remaining_seconds'])]),
            'resume' => __('Resumed :what. :remaining_seconds left.', ['what' => $what, 'remaining_seconds' => TimerWords::say((int) $done['remaining_seconds'])]),
            'add' => ($snooze ? __('Snoozed for :seconds.', ['seconds' => TimerWords::say($seconds)]) : __('Added :length.', ['length' => TimerWords::say($seconds)]))
                .' '.__(':left left on :what.', ['left' => TimerWords::say((int) $done['remaining_seconds']), 'what' => $what]),
            default => __('Cancelled :what.', ['what' => $what]),
        };
    }

    /** @param  list<object>  $ringing */
    private function dismissAll(string $uid, array $ringing): string
    {
        foreach ($ringing as $r) {
            $this->timers->dismiss($uid, (string) $r->id);
        }

        return count($ringing) === 1 ? __('Stopped :what.', ['what' => self::spokenName($ringing[0])]) : __('Stopped :count timers.', ['count' => count($ringing)]);
    }

    private function cancelAll(string $uid): string
    {
        $all = $this->timers->active($uid);
        foreach ($all as $r) {
            $this->timers->cancel($uid, (string) $r->id);
        }

        return $all === [] ? __('You have no timers.') : trans_choice('{1} Cancelled :count timer.|[2,*] Cancelled :count timers.', count($all), ['count' => count($all)]);
    }

    /**
     * The active timers the words name, or a sentence when there are none. An empty target means
     * every active timer, and the ringing ones alone when $ringingFirst is set and one rings.
     *
     * @return list<object>|string
     */
    private function pick(string $uid, string $target, ?string $status, bool $ringingFirst = false): array|string
    {
        $all = $this->timers->active($uid);
        if ($status !== null) {
            $all = array_values(array_filter($all, fn ($r) => $r->status === $status));
        }
        if ($all === []) {
            return match ($status) {
                'running' => __('No timer is running.'),
                'paused' => __('No timer is paused.'),
                default => __('You have no timers.'),
            };
        }
        if ($target === '') {
            $ringing = array_values(array_filter($all, fn ($r) => $r->status === 'ringing'));

            return $ringingFirst && $ringing !== [] ? $ringing : $all;
        }
        $seconds = TimerWords::duration($target) ?? TimerWords::duration($target.'s');
        $hits = array_values(array_filter($all, fn ($r) => ($r->name !== '' && str_contains(SpokenTasks::words((string) $r->name), $target))
            || ($seconds !== null && (int) $r->duration_seconds === $seconds)));

        return $hits !== [] ? $hits : __('I found no timer called :target.', ['target' => $target]);
    }

    /** The words that name a timer, with "the", "my", "timer" and "alarm" taken off. */
    private static function target(string $words): string
    {
        $w = trim((string) preg_replace('/(?:^| )(?:timer|alarm)s?$/', '', trim($words)));

        return trim((string) preg_replace('/^(?:the|my) /', '', $w));
    }

    /** "the eggs timer", "your 10 minute timer", "your alarm". */
    public static function spokenName(object $r): string
    {
        $name = trim((string) $r->name);
        if ($name !== '') {
            return $r->kind === 'alarm' ? __('the :name alarm', ['name' => $name]) : __('the :name timer', ['name' => $name]);
        }

        return $r->kind === 'alarm' ? __('your alarm') : __('your :length timer', ['length' => TimerWords::label((int) $r->duration_seconds)]);
    }

    /**
     * The assistant tool: the person's words go through the same commands. A model may also pass an
     * action and a length, which are turned into the same words.
     *
     * @param  array<string, mixed>  $args
     * @return array{text: string, data: array<string, mixed>}
     */
    public function tool(string $uid, array $args): array
    {
        $words = SpokenTasks::words((string) ($args['text'] ?? ''));
        $tz = (string) (DB::table('users')->where('id', $uid)->value('timezone') ?: 'UTC');
        if (! in_array($tz, \DateTimeZone::listIdentifiers(), true)) {
            $tz = 'UTC';
        }
        $said = $words === '' ? null : $this->handle($uid, $words, $tz);
        $said ??= __('I did not catch that. Try: set a ten minute timer, how long is left, pause the timer, add two minutes to the timer, or cancel the timer.');

        return ['text' => $said, 'data' => ['timers' => array_map(fn ($r) => $this->timers->view($r), $this->timers->active($uid))]];
    }

    private function refused(string $uid): ?string
    {
        // The one permission check decides and records a refusal.
        return $this->access->call($uid, self::TOOL, 'voice')['allowed'] ? null : __('The assistant may not use your timers. You can change that under This box.');
    }
}
