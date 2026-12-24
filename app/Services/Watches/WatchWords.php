<?php

namespace App\Services\Watches;

use App\Services\Timers\TimerWords;
use Illuminate\Support\Carbon;

/**
 * Lane watches (W-0737): reads the words of a new watch. No model is used.
 *
 * "tell me if WAN latency tops 80 ms", "let me know when the front door opens",
 * "tell me when the garage door stays open for 10 minutes", "tell me when the eggs timer ends",
 * "tell me 10 minutes before my dentist appointment starts", "alert me every time the CPU load goes
 * above 90 percent", "tell me quietly when the washer is done", "tell me if the temperature drops
 * below 5 degrees until 8 am".
 *
 * The words come lower case with no punctuation, as VoiceCommands gives them. The result names a
 * subject and a condition. Which source the subject means is found later by WatchSources.
 */
class WatchWords
{
    /** The words that start a watch. */
    public const LEAD = '(?:tell me|let me know|alert me|notify me|warn me|ping me|signal me)';

    /** The one question for words that cannot be turned into a source and a condition. */
    public const QUESTION = 'What should I watch, and when should I tell you? For example: tell me if WAN latency goes above 80 ms, or tell me when the front door opens.';

    /** Spoken units and the unit they stand for. */
    private const UNITS = [
        'ms' => 'ms', 'millisecond' => 'ms', 'milliseconds' => 'ms', 'msec' => 'ms',
        's' => 's', 'sec' => 's', 'secs' => 's', 'second' => 's', 'seconds' => 's',
        'min' => 'min', 'mins' => 'min', 'minute' => 'min', 'minutes' => 'min',
        'percent' => '%', 'per' => '%', 'pct' => '%',
        'kbps' => 'kbps', 'mbps' => 'mbps', 'gbps' => 'gbps', 'kilobits' => 'kbps', 'megabits' => 'mbps', 'gigabits' => 'gbps',
        'degrees' => 'degrees', 'degree' => 'degrees',
    ];

    /** The state words a person says and the states of a device or sensor that mean them. */
    private const STATES = [
        'open' => ['open', 'on', 'opening'], 'closed' => ['closed', 'off', 'closing'], 'on' => ['on'], 'off' => ['off'],
        'locked' => ['locked'], 'unlocked' => ['unlocked'], 'home' => ['home', 'on'], 'away' => ['not_home', 'away', 'off'],
        'arrived' => ['on', 'open', 'detected', 'delivered', 'arrived', 'present', 'home'],
        'done' => ['off', 'idle', 'done', 'complete', 'completed', 'finished', 'standby'],
        'motion' => ['on', 'detected'], 'wet' => ['on', 'wet'], 'dry' => ['off', 'dry'],
        'playing' => ['playing'], 'paused' => ['paused'], 'idle' => ['idle'],
    ];

    /** What a person says about a device and the state word it means. */
    private const VERBS = [
        'opens' => 'open', 'is open' => 'open', 'gets opened' => 'open', 'is opened' => 'open', 'is left open' => 'open', 'stays open' => 'open',
        'closes' => 'closed', 'is closed' => 'closed', 'shuts' => 'closed', 'gets closed' => 'closed', 'is shut' => 'closed', 'stays closed' => 'closed',
        'turns on' => 'on', 'is on' => 'on', 'comes on' => 'on', 'switches on' => 'on', 'stays on' => 'on', 'is left on' => 'on',
        'turns off' => 'off', 'is off' => 'off', 'switches off' => 'off', 'stays off' => 'off',
        'locks' => 'locked', 'is locked' => 'locked', 'gets locked' => 'locked',
        'unlocks' => 'unlocked', 'is unlocked' => 'unlocked', 'gets unlocked' => 'unlocked', 'stays unlocked' => 'unlocked',
        'comes' => 'arrived', 'arrives' => 'arrived', 'is here' => 'arrived', 'is delivered' => 'arrived', 'gets delivered' => 'arrived', 'shows up' => 'arrived',
        'is done' => 'done', 'finishes' => 'done', 'is finished' => 'done', 'stops' => 'done',
        'detects motion' => 'motion', 'sees motion' => 'motion', 'has motion' => 'motion',
        'comes home' => 'home', 'gets home' => 'home', 'arrives home' => 'home', 'leaves' => 'away', 'goes out' => 'away',
        'gets wet' => 'wet', 'is wet' => 'wet', 'detects water' => 'wet', 'is dry' => 'dry',
    ];

    /** Subjects that mean "the next event on my calendar". */
    public const NEXT_EVENT = ['next event', 'next meeting', 'next appointment', 'next call', 'meeting', 'event', 'appointment', 'call'];

    /**
     * The watch the words ask for, a question, or null when the words are not about a new watch.
     * A result with "ask" holds the one plain question to say.
     *
     * @return array<string, mixed>|null
     */
    public static function parse(string $t, string $tz = 'UTC'): ?array
    {
        $t = trim($t);
        $priority = 2;
        if (preg_match('/^(?:urgently|quickly|right away) (.+)$/', $t, $m)) {
            [$priority, $t] = [1, $m[1]];
        }
        if (preg_match('/^'.self::LEAD.'$|^'.self::LEAD.' (?:when|if|once|as soon as|whenever)$/', $t)) {
            return ['ask' => __(self::QUESTION)];
        }
        // "tell me 10 minutes before my dentist appointment starts"
        if (preg_match('/^'.self::LEAD.' (.+?) before (?:my |the )?(.+?)(?: starts| begins)?$/', $t, $m) && ($lead = TimerWords::duration($m[1])) !== null) {
            $tail = self::modifiers($m[2], $tz);

            return ['subject' => self::clean($tail['rest']), 'kind' => 'calendar', 'condition' => 'starts', 'lead_seconds' => $lead]
                + self::common($tail, $priority);
        }
        if (! preg_match('/^'.self::LEAD.'(?: (urgently|right away|at once|quietly))? (?:when|if|once|as soon as|whenever|each time|every time) (.+)$/', $t, $m)) {
            return null;
        }
        if ($m[1] !== '') {
            $priority = $m[1] === 'quietly' ? 3 : 1;
        }
        $every = (bool) preg_match('/^'.self::LEAD.'(?: \w+)? (?:whenever|each time|every time) /', $t);
        $tail = self::modifiers($m[2], $tz);
        if ($every) {
            $tail['every'] = true;
        }
        $rest = $tail['rest'];
        $spec = self::timer($rest) ?? self::calendar($rest) ?? self::threshold($rest) ?? self::device($rest);
        if ($spec === null || ($spec['subject'] === '' && $spec['kind'] !== 'timer')) {
            return ['ask' => __(self::QUESTION)];
        }

        return $spec + self::common($tail, $priority);
    }

    /**
     * The words at the end that say how often, how long, until when and how loud. What is left is the condition.
     *
     * @return array{rest: string, every: bool, hold: int, ends_at: ?Carbon, priority: ?int}
     */
    private static function modifiers(string $rest, string $tz): array
    {
        $out = ['every' => false, 'hold' => 0, 'ends_at' => null, 'priority' => null];
        // The end words are taken off one at a time, from the end, in any order.
        for ($pass = 0; $pass < 5; $pass++) {
            if (preg_match('/^(.+) (?:every time|each time|every single time|whenever it happens|every time it happens|each time it happens)$/', $rest, $m)) {
                [$rest, $out['every']] = [$m[1], true];
            } elseif (preg_match('/^(.+) (?:urgently|right away|at once|its urgent|it is urgent)$/', $rest, $m)) {
                [$rest, $out['priority']] = [$m[1], 1];
            } elseif (preg_match('/^(.+) (?:quietly|in my digest|in the digest|no rush|when you can)$/', $rest, $m)) {
                [$rest, $out['priority']] = [$m[1], 3];
            } elseif (preg_match('/^(.+) for the next (.+)$/', $rest, $m) && ($s = TimerWords::duration($m[2])) !== null) {
                [$rest, $out['ends_at']] = [$m[1], now()->addSeconds($s)];
            } elseif (preg_match('/^(.+) (?:today|for today)$/', $rest, $m)) {
                [$rest, $out['ends_at']] = [$m[1], now($tz)->endOfDay()->utc()];
            } elseif (preg_match('/^(.+) (?:until|till|before) (.+)$/', $rest, $m) && ($at = TimerWords::clock($m[2], $tz)) !== null) {
                [$rest, $out['ends_at']] = [$m[1], $at->copy()->utc()];
            } elseif (preg_match('/^(.+) for (?:more than |over |longer than |at least )?(.+)$/', $rest, $m) && ($s = TimerWords::duration($m[2])) !== null) {
                [$rest, $out['hold']] = [$m[1], $s];
            } else {
                break;
            }
        }
        $out['rest'] = trim($rest);

        return $out;
    }

    /** @return array<string, mixed> */
    private static function common(array $tail, int $priority): array
    {
        return ['every_time' => (bool) $tail['every'], 'hold_seconds' => (int) $tail['hold'], 'ends_at' => $tail['ends_at'], 'priority' => $tail['priority'] ?? $priority];
    }

    /** "the eggs timer ends", "my timer is done", "the alarm goes off". */
    private static function timer(string $rest): ?array
    {
        if (! preg_match('/^(?:the |my )?(.*?) ?(?:timer|alarm) (?:ends|is done|finishes|is finished|rings|goes off|runs out|is up)$/', $rest, $m)) {
            return null;
        }

        return ['subject' => self::clean($m[1]), 'kind' => 'timer', 'condition' => 'ends'];
    }

    /** "my dentist appointment starts", "the next meeting begins". */
    private static function calendar(string $rest): ?array
    {
        if (! preg_match('/^(?:my |the )?(.+?) (?:starts|begins|is about to start)$/', $rest, $m)) {
            return null;
        }

        return ['subject' => self::clean($m[1]), 'kind' => 'calendar', 'condition' => 'starts', 'lead_seconds' => 0];
    }

    /** "WAN latency tops 80 ms", "the temperature drops below 5 degrees", "CPU load goes above 90 percent". */
    private static function threshold(string $rest): ?array
    {
        $above = 'above|over|higher than|more than|greater than|past|beyond|tops|exceeds|passes|crosses';
        $below = 'below|under|lower than|less than|beneath';
        $verb = '(?:(?:goes|gets|rises|climbs|is|reads|hits|jumps|drops|falls|dips|stays|remains|moves|runs|spikes|is still) )?';
        if (! preg_match('/^(?:the |my |our )?(.+?) '.$verb.'('.$above.'|'.$below.') (.+)$/', $rest, $m)) {
            return null;
        }
        $number = self::number($m[3]);
        if ($number === null) {
            return null;
        }

        return ['subject' => self::clean($m[1]), 'kind' => 'measure', 'condition' => preg_match('/^(?:'.$below.')$/', $m[2]) ? 'below' : 'above',
            'threshold' => $number['value'], 'unit' => $number['unit']];
    }

    /** "the front door opens", "the package comes", "the washer is done", "the lamp is on", "the hall sensor changes". */
    private static function device(string $rest): ?array
    {
        $verbs = implode('|', array_map(fn ($v) => preg_quote($v, '/'), array_keys(self::VERBS)));
        if (preg_match('/^(?:the |my |our )?(.+?) ('.$verbs.')$/', $rest, $m)) {
            $word = self::VERBS[$m[2]];

            return ['subject' => self::clean($m[1]), 'kind' => 'device', 'condition' => 'becomes', 'state_word' => $word, 'states' => self::STATES[$word]];
        }
        if (preg_match('/^(?:the |my |our )?(.+?) (?:changes|changes state|moves)$/', $rest, $m)) {
            return ['subject' => self::clean($m[1]), 'kind' => 'device', 'condition' => 'changes', 'state_word' => null, 'states' => null];
        }
        if (preg_match('/^(?:the |my |our )?(.+?) (?:is|becomes|changes to|turns|goes|stays|is left|gets) ([a-z0-9_]+)$/', $rest, $m)) {
            $word = $m[2];

            // "generic" marks words read only by this last pattern. A follow-up answer is not read this way.
            return ['subject' => self::clean($m[1]), 'kind' => 'device', 'condition' => 'becomes', 'state_word' => $word, 'states' => self::STATES[$word] ?? [$word], 'generic' => true];
        }

        return null;
    }

    /**
     * A spoken number and its unit: "80 ms", "ninety percent", "2 point 5 seconds".
     *
     * @return array{value: float, unit: ?string}|null
     */
    public static function number(string $words): ?array
    {
        $w = array_values(array_filter(explode(' ', trim($words)), fn ($x) => $x !== ''));
        // "minus 5 degrees": the voice loop drops a "-" sign, so the sign is a word.
        $sign = 1.0;
        if (in_array($w[0] ?? '', ['minus', 'negative'], true)) {
            [$sign, $w] = [-1.0, array_slice($w, 1)];
        }
        $digits = preg_match('/^\d{1,5}$/', $w[0] ?? '') === 1;
        $got = TimerWords::number($w, 0);
        if ($got === null) {
            return null;
        }
        [$value, $i] = $got;
        if (in_array($w[$i] ?? '', ['point', 'dot'], true) && preg_match('/^\d{1,6}$/', $w[$i + 1] ?? '')) {
            $value = (float) ($value.'.'.$w[$i + 1]);
            $i += 2;
        } elseif ($digits && (float) $value === 0.0 && preg_match('/^\d{1,6}$/', $w[$i] ?? '')) {
            // "0.125" arrives as "0 125". After a zero the digits can only be decimals.
            $value = (float) ('0.'.$w[$i]);
            $i++;
        } elseif ($digits && preg_match('/^\d{3}$/', $w[$i] ?? '')) {
            // The words come with punctuation removed: "1,500" arrives as "1 500". Groups of three digits are thousands.
            while (preg_match('/^\d{3}$/', $w[$i] ?? '')) {
                $value = $value * 1000 + (int) $w[$i];
                $i++;
            }
        } elseif ($digits && preg_match('/^\d{1,2}$/', $w[$i] ?? '')) {
            // "0.5" and "2.25" arrive as "0 5" and "2 25". One or two digits after a number are its decimals.
            $value = (float) ($value.'.'.$w[$i]);
            $i++;
        }
        $value *= $sign;
        $unit = null;
        $word = $w[$i] ?? '';
        if (isset(self::UNITS[$word])) {
            $unit = self::UNITS[$word];
        }

        return ['value' => (float) $value, 'unit' => $unit];
    }

    /** The unit in words, as a watch says it. */
    public static function sayUnit(?string $unit): string
    {
        return match ($unit) {
            null, '' => '',
            's' => __('seconds'), 'min' => __('minutes'), '%' => __('percent'), 'mbps' => 'Mbps', 'kbps' => 'kbps', 'gbps' => 'Gbps',
            'degrees' => __('degrees'),
            default => $unit,
        };
    }

    /** A number as a watch says it: no trailing zeros. */
    public static function sayNumber(float $value): string
    {
        $s = number_format($value, abs($value) >= 100 ? 0 : 2, '.', '');

        return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
    }

    /** A value with its unit, for example "80 ms" or "90 percent". */
    public static function sayValue(float $value, ?string $unit): string
    {
        return trim(self::sayNumber($value).' '.self::sayUnit($unit));
    }

    /** The factor that turns a unit into its base unit, by family. Null for a unit with no family. */
    public static function factor(?string $unit): ?array
    {
        $u = strtolower(trim((string) $unit));

        return match ($u) {
            'ms' => ['time', 0.001], 's', 'sec' => ['time', 1.0], 'min' => ['time', 60.0], 'h' => ['time', 3600.0],
            'bps' => ['rate', 1.0], 'kbps' => ['rate', 1e3], 'mbps' => ['rate', 1e6], 'gbps' => ['rate', 1e9],
            default => null,
        };
    }

    /** The scale that turns a reading in the source's unit into the person's unit. One when they do not convert. */
    public static function scale(?string $sourceUnit, ?string $personUnit): float
    {
        $from = self::factor($sourceUnit);
        $to = self::factor($personUnit);
        if ($from === null || $to === null || $from[0] !== $to[0]) {
            return 1.0;
        }

        return $from[1] / $to[1];
    }

    /** The subject without a leading "the" or "my". */
    private static function clean(string $s): string
    {
        return trim((string) preg_replace('/^(?:the|my|our|a|an) /', '', trim($s)));
    }
}
