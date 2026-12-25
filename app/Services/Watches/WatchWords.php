<?php

namespace App\Services\Watches;

use App\Services\Assistant\Voice\CommandWords;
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
    /** The one question for words that cannot be turned into a source and a condition. */
    public const QUESTION = 'What should I watch, and when should I tell you? For example: tell me if WAN latency goes above 80 ms, or tell me when the front door opens.';

    /** The state words (watch_state_words) and the states of a device or sensor that mean them. */
    private const STATES = [
        'open' => ['open', 'on', 'opening'], 'closed' => ['closed', 'off', 'closing'], 'on' => ['on'], 'off' => ['off'],
        'locked' => ['locked'], 'unlocked' => ['unlocked'], 'home' => ['home', 'on'], 'away' => ['not_home', 'away', 'off'],
        'arrived' => ['on', 'open', 'detected', 'delivered', 'arrived', 'present', 'home'],
        'done' => ['off', 'idle', 'done', 'complete', 'completed', 'finished', 'standby'],
        'motion' => ['on', 'detected'], 'wet' => ['on', 'wet'], 'dry' => ['off', 'dry'],
        'playing' => ['playing'], 'paused' => ['paused'], 'idle' => ['idle'],
    ];

    /** The list of the subjects that mean "the next event on my calendar". */
    public const NEXT_EVENT = 'watch_next_event';

    /** The words that start a watch, in the place {lead} of a list. */
    private const LEAD = ['lead' => 'watch_lead'];

    /** One word of any language, as it stands in a place of a list. */
    private const WORD = '[\p{L}\p{M}\p{N}_]+';

    /**
     * The watch the words ask for, a question, or null when the words are not about a new watch.
     * A result with "ask" holds the one plain question to say.
     *
     * @return array<string, mixed>|null
     */
    public static function parse(string $t, string $tz = 'UTC'): ?array
    {
        $lex = CommandWords::current();
        $said = trim($t);
        $t = $lex->withoutLead('watch_hurry', $said);
        $priority = $t === $said ? 2 : 1;
        if ($lex->match('watch_empty', $t, self::LEAD) !== null) {
            return ['ask' => __(self::QUESTION)];
        }
        // "tell me 10 minutes before my dentist appointment starts"
        if (($m = $lex->match('watch_before', $t, self::LEAD)) !== null && ($lead = TimerWords::duration($m['length'])) !== null) {
            $tail = self::modifiers($m['name'], $tz);

            return ['subject' => self::clean($tail['rest']), 'kind' => 'calendar', 'condition' => 'starts', 'lead_seconds' => $lead]
                + self::common($tail, $priority);
        }
        if (($m = $lex->match('watch_when', $t, self::LEAD + ['loud' => 'watch_loud'])) === null) {
            return null;
        }
        $priority = $lex->number('watch_loud', $m['loud'] ?? '') ?? $priority;
        $tail = self::modifiers($m['rest'], $tz);
        if (self::everyTime($t)) {
            $tail['every'] = true;
        }
        $rest = $tail['rest'];
        $spec = self::timer($rest) ?? self::calendar($rest) ?? self::threshold($rest) ?? self::device($rest);
        if ($spec === null || ($spec['subject'] === '' && $spec['kind'] !== 'timer')) {
            return ['ask' => __(self::QUESTION)];
        }

        return $spec + self::common($tail, $priority);
    }

    /** True when the words ask for a signal each time ("alert me every time the door opens"). */
    public static function everyTime(string $t): bool
    {
        return CommandWords::current()->match('watch_every_ask', $t, self::LEAD + ['word' => [null, self::WORD]]) !== null;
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
        $end = function (string $kind) use (&$rest): ?array {
            return CommandWords::current()->match('watch_tail_'.$kind, $rest, greedy: true);
        };
        for ($pass = 0; $pass < 5; $pass++) {
            if (($m = $end('every')) !== null) {
                [$rest, $out['every']] = [$m['name'], true];
            } elseif (($m = $end('urgent')) !== null) {
                [$rest, $out['priority']] = [$m['name'], 1];
            } elseif (($m = $end('quiet')) !== null) {
                [$rest, $out['priority']] = [$m['name'], 3];
            } elseif (($m = $end('next')) !== null && ($s = TimerWords::duration($m['length'])) !== null) {
                [$rest, $out['ends_at']] = [$m['name'], now()->addSeconds($s)];
            } elseif (($m = $end('today')) !== null) {
                [$rest, $out['ends_at']] = [$m['name'], now($tz)->endOfDay()->utc()];
            } elseif (($m = $end('until')) !== null && ($at = TimerWords::clock($m['time'], $tz)) !== null) {
                [$rest, $out['ends_at']] = [$m['name'], $at->copy()->utc()];
            } elseif (($m = $end('hold')) !== null && ($s = TimerWords::duration($m['length'])) !== null) {
                [$rest, $out['hold']] = [$m['name'], $s];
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
        if (($m = CommandWords::current()->match('watch_timer', $rest)) === null) {
            return null;
        }

        return ['subject' => self::clean($m['name'] ?? ''), 'kind' => 'timer', 'condition' => 'ends'];
    }

    /** "my dentist appointment starts", "the next meeting begins". */
    private static function calendar(string $rest): ?array
    {
        if (($m = CommandWords::current()->match('watch_calendar', $rest)) === null) {
            return null;
        }

        return ['subject' => self::clean($m['name']), 'kind' => 'calendar', 'condition' => 'starts', 'lead_seconds' => 0];
    }

    /** "WAN latency tops 80 ms", "the temperature drops below 5 degrees", "CPU load goes above 90 percent". */
    private static function threshold(string $rest): ?array
    {
        $lex = CommandWords::current();
        $m = $lex->match('watch_threshold', $rest, ['way' => 'watch_ways']);
        $number = $m === null ? null : self::number($m['amount']);
        if ($number === null) {
            return null;
        }

        return ['subject' => self::clean($m['name']), 'kind' => 'measure', 'condition' => (string) $lex->value('watch_ways', $m['way']),
            'threshold' => $number['value'], 'unit' => $number['unit']];
    }

    /** "the front door opens", "the package comes", "the washer is done", "the lamp is on", "the hall sensor changes". */
    private static function device(string $rest): ?array
    {
        $lex = CommandWords::current();
        if (($m = $lex->match('watch_device', $rest, ['verb' => 'watch_verbs'])) !== null) {
            $word = (string) $lex->value('watch_verbs', $m['verb']);

            return ['subject' => self::clean($m['name']), 'kind' => 'device', 'condition' => 'becomes', 'state_word' => $word, 'states' => self::STATES[$word] ?? [$word]];
        }
        if (($m = $lex->match('watch_changes', $rest)) !== null) {
            return ['subject' => self::clean($m['name']), 'kind' => 'device', 'condition' => 'changes', 'state_word' => null, 'states' => null];
        }
        if (($m = $lex->match('watch_state', $rest, ['state' => [null, self::WORD]])) !== null) {
            $word = $lex->value('watch_state_words', $m['state']) ?? $m['state'];

            // "generic" marks words read only by this last pattern. A follow-up answer is not read this way.
            return ['subject' => self::clean($m['name']), 'kind' => 'device', 'condition' => 'becomes', 'state_word' => $word, 'states' => self::STATES[$word] ?? [$word], 'generic' => true];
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
        $words = trim((string) preg_replace('/ +/', ' ', $words));
        // "minus 5 degrees": the voice loop drops a "-" sign, so the sign is a word.
        $lex = CommandWords::current();
        $plain = $lex->withoutLead('number_minus', $words);
        $sign = $plain === $words ? 1.0 : -1.0;
        // The unit may stand before the number: "百分之九十" is ninety percent.
        $before = $lex->after('watch_unit_before', $plain);
        $plain = $before['rest'] ?? $plain;
        $digits = preg_match('/^\d{1,5}(?!\d)/', $plain) === 1;
        $got = TimerWords::start($plain);
        if ($got === null) {
            return null;
        }
        [$value, $rest] = $got;
        $rest = trim($rest);
        // "2 point 5", "二点五": the word may touch the number after it.
        $point = $lex->withoutLead('number_point', $rest);
        if ($point !== $rest) {
            $rest = $lex->words('number_point')[0].' '.\App\Services\Flows\Spoken\SpokenAnswers::digitsApart($point);
            if (preg_match('/^\d/', $point) !== 1 && ($after = TimerWords::start($point)) !== null) {
                $rest = $lex->words('number_point')[0].' '.(int) $after[0].' '.trim($after[1]);
            }
        }
        $w = $rest === '' ? [] : preg_split('/ +|(?<=\d)(?=[^\d ])/u', $rest, -1, PREG_SPLIT_NO_EMPTY);
        $i = 0;
        if ($lex->is('number_point', $w[$i] ?? '') && preg_match('/^\d{1,6}$/', $w[$i + 1] ?? '')) {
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

        return ['value' => (float) $value, 'unit' => $lex->value('watch_units', $w[$i] ?? '') ?? ($before === null ? null : '%')];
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
        return \App\Support\ReaderLanguage::number($value, abs($value) >= 100 ? 0 : 2, false, true);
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
        return CommandWords::current()->withoutLead('watch_article', trim($s));
    }
}
