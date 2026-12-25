<?php

namespace App\Services\Outside;

use App\Services\Rooms\PhoneRooms;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The owner's rules for an incoming call on one number (W-0622).
 *
 * A rule says what happens: ring my devices, forward to a second number, send to a PBX address,
 * or go to voicemail. A rule may hold days and hours, read in the owner's own time zone. The first
 * switched-on rule that matches the moment of the call is used. With no matching rule the call
 * rings the owner's devices, and goes to voicemail when no device is set.
 *
 * Work row W-0532: the rule "assistant" names ONE caller number, the owner's own telephone. Only a
 * call from that number takes the rule; every other caller goes on to the next rule. The assistant
 * then asks for the owner's display PIN before it hears a word (TwilioVoice).
 *
 * Work row W-0677: the rule "menu" answers with a short spoken menu (TwilioVoice): key 1 rings the
 * owner's devices, key 2 or no key goes to voicemail. With no device to ring it is voicemail.
 *
 * The rule "attendant" sends the caller to the phone assistant of the number (PhoneAttendant). While
 * the phone assistant of the number is switched off the rule is passed over, and the next rule is used.
 *
 * The rule "room" (W-1118) asks the caller for the code of a guest link and brings them into that call
 * (PhoneRooms). It is passed over on a box that cannot bring a telephone call into a room.
 */
class TelephoneRoutes
{
    public const ACTIONS = ['devices', 'forward', 'pbx', 'voicemail', 'assistant', 'menu', PhoneAttendant::ACTION, PhoneRooms::ACTION];

    /** The most rules one number holds. */
    public const MAX = 10;

    public const RING_DEFAULT = 20;

    /**
     * The rules of one channel, in order, for a page.
     *
     * @return list<array<string, mixed>>
     */
    public function list(object $channel): array
    {
        if (! Schema::hasTable('telephone_routes')) {
            return [];
        }

        return DB::table('telephone_routes')->where('channel_id', $channel->id)->orderBy('position')->limit(self::MAX)->get()
            ->map(fn ($r) => [
                'id' => (string) $r->id, 'action' => (string) $r->action, 'target' => $r->target,
                'days' => $r->days === null || $r->days === '' ? [] : array_map('intval', str_split((string) $r->days)),
                'starts' => self::clock($r->starts_min), 'ends' => self::clock($r->ends_min),
                'ring_seconds' => (int) $r->ring_seconds, 'voicemail_after' => (bool) $r->voicemail_after, 'enabled' => (bool) $r->enabled,
            ])->values()->all();
    }

    /**
     * Replaces the rules of one channel. Only the channel's owner calls this. Returns the saved
     * rules, or a plain sentence when one rule is wrong. Nothing is saved when one rule is wrong.
     *
     * @param  list<array<string, mixed>>  $rules
     * @return list<array<string, mixed>>|string
     */
    public function save(string $uid, object $channel, array $rules): array|string
    {
        if ((string) $channel->user_id !== $uid) {
            return __('That number is not yours.');
        }
        if (count($rules) > self::MAX) {
            return __('A number holds at most ten rules.');
        }
        $own = TwilioChannel::config($channel)['from_number'];
        $rows = [];
        foreach (array_values($rules) as $i => $rule) {
            $rule = is_array($rule) ? $rule : [];
            $action = (string) ($rule['action'] ?? '');
            if (! in_array($action, self::ACTIONS, true)) {
                return __('Choose what a rule does.');
            }
            $target = null;
            if ($action === 'forward') {
                $target = TwilioChannel::e164((string) ($rule['target'] ?? ''));
                if ($target === null) {
                    return __('Enter the number to forward to in full, with a plus and the country code.');
                }
                if ($target === $own) {
                    return __('A number cannot forward to itself.');
                }
            } elseif ($action === 'assistant') {
                $target = TwilioChannel::e164((string) ($rule['target'] ?? ''));
                if ($target === null) {
                    return __('Enter your own telephone number in full, with a plus and the country code. Only a call from it reaches the assistant.');
                }
                if ($target === $own) {
                    return __('Enter the number of your own telephone, not the number people call.');
                }
            } elseif ($action === 'pbx') {
                $target = TwilioChannel::sip((string) ($rule['target'] ?? ''));
                if ($target === null) {
                    return __('Enter the phone system address. It starts with sip: and holds a user and a host, for example sip:front@pbx.example.org.');
                }
            }
            $days = [];
            foreach (is_array($rule['days'] ?? null) ? $rule['days'] : [] as $d) {
                if (is_numeric($d) && (int) $d >= 0 && (int) $d <= 6) {
                    $days[(int) $d] = true;
                }
            }
            ksort($days);
            $starts = self::minutes((string) ($rule['starts'] ?? ''));
            $ends = self::minutes((string) ($rule['ends'] ?? ''));
            if (($starts === null) !== ($ends === null)) {
                return __('Give a rule both a start and an end time, or neither.');
            }
            if ($starts !== null && $starts === $ends) {
                return __('The start and the end time of a rule must differ.');
            }
            $ring = is_numeric($rule['ring_seconds'] ?? null) ? (int) $rule['ring_seconds'] : self::RING_DEFAULT;
            $rows[] = [
                'id' => (string) Str::uuid(), 'channel_id' => $channel->id, 'user_id' => $uid, 'position' => $i,
                'action' => $action, 'target' => $target,
                'days' => $days === [] || count($days) === 7 ? null : implode('', array_keys($days)),
                'starts_min' => $starts, 'ends_min' => $ends,
                'ring_seconds' => max(5, min(60, $ring)),
                'voicemail_after' => array_key_exists('voicemail_after', $rule) ? (bool) $rule['voicemail_after'] : true,
                'enabled' => array_key_exists('enabled', $rule) ? (bool) $rule['enabled'] : true,
                'created_at' => now(), 'updated_at' => now(),
            ];
        }
        DB::transaction(function () use ($channel, $rows) {
            DB::table('telephone_routes')->where('channel_id', $channel->id)->delete();
            if ($rows !== []) {
                DB::table('telephone_routes')->insert($rows);
            }
        });

        return $this->list($channel);
    }

    /**
     * Puts the rule "the phone assistant answers" before the other rules of a number. The rule for the
     * owner's own call stays before it: that rule names one caller, and it asks for the PIN. A number that
     * holds ten rules already gets a plain sentence, and no rule of the owner is dropped.
     *
     * @return list<array<string, mixed>>|string
     */
    public function addAttendant(string $uid, object $channel): array|string
    {
        $rules = collect($this->list($channel))->reject(fn ($r) => $r['action'] === PhoneAttendant::ACTION);
        [$own, $rest] = $rules->partition(fn ($r) => $r['action'] === 'assistant');

        return $this->save($uid, $channel, [...$own->values()->all(), ['action' => PhoneAttendant::ACTION], ...$rest->values()->all()]);
    }

    /**
     * What to do with a call that arrives now.
     *
     * @return array{action: string, targets: list<string>, ring_seconds: int, voicemail_after: bool, rule_id: ?string}
     */
    public function choose(object $channel, ?\DateTimeInterface $at = null, ?string $caller = null): array
    {
        $cfg = TwilioChannel::config($channel);
        $zone = (string) (DB::table('users')->where('id', $channel->user_id)->value('timezone') ?: 'UTC');
        $moment = Carbon::instance($at ?? now());
        try {
            $local = $moment->copy()->setTimezone($zone);
        } catch (\Throwable) {
            $local = $moment->copy()->setTimezone('UTC');
        }
        $day = (int) $local->dayOfWeek;
        $minute = (int) $local->hour * 60 + (int) $local->minute;

        $rules = Schema::hasTable('telephone_routes')
            ? DB::table('telephone_routes')->where('channel_id', $channel->id)->where('enabled', true)->orderBy('position')->limit(self::MAX)->get()
            : collect();
        foreach ($rules as $rule) {
            // The assistant answers only the one caller its rule names. Every other caller goes on to the next rule.
            if ((string) $rule->action === 'assistant' && ($caller === null || $caller === '' || ! hash_equals((string) $rule->target, $caller))) {
                continue;
            }
            // The phone assistant answers only while it is switched on for this number.
            if ((string) $rule->action === PhoneAttendant::ACTION && ! app(PhoneAttendant::class)->ready($channel)) {
                continue;
            }
            if ((string) $rule->action === PhoneRooms::ACTION && ! PhoneRooms::ready()) {
                continue;
            }
            if (self::matches($rule, $day, $minute)) {
                return self::plan((string) $rule->action, $rule->target, $cfg['ring'], (int) $rule->ring_seconds, (bool) $rule->voicemail_after, (string) $rule->id);
            }
        }

        return self::plan('devices', null, $cfg['ring'], self::RING_DEFAULT, true, null);
    }

    /** True when a rule covers this day (0 is Sunday) and this minute of the day. A window past midnight wraps. */
    public static function matches(object $rule, int $day, int $minute): bool
    {
        $days = (string) ($rule->days ?? '');
        if ($days !== '' && ! str_contains($days, (string) $day)) {
            return false;
        }
        if ($rule->starts_min === null || $rule->ends_min === null) {
            return true;
        }
        $s = (int) $rule->starts_min;
        $e = (int) $rule->ends_min;

        return $s < $e ? ($minute >= $s && $minute < $e) : ($minute >= $s || $minute < $e);
    }

    /** "HH:MM" to minutes after midnight, or null. */
    public static function minutes(string $clock): ?int
    {
        if (! preg_match('/^([01]?[0-9]|2[0-3]):([0-5][0-9])$/', trim($clock), $m)) {
            return null;
        }

        return (int) $m[1] * 60 + (int) $m[2];
    }

    private static function clock(mixed $minutes): ?string
    {
        return $minutes === null ? null : sprintf('%02d:%02d', intdiv((int) $minutes, 60), (int) $minutes % 60);
    }

    /** @return array{action: string, targets: list<string>, ring_seconds: int, voicemail_after: bool, rule_id: ?string} */
    private static function plan(string $action, ?string $target, array $ring, int $seconds, bool $voicemailAfter, ?string $ruleId): array
    {
        $targets = match ($action) {
            'devices', 'menu' => array_values($ring),
            'forward', 'pbx', 'assistant' => $target ? [(string) $target] : [],
            default => [],
        };
        if ($targets === [] && ! in_array($action, [PhoneAttendant::ACTION, PhoneRooms::ACTION], true)) {
            $action = 'voicemail';
        }

        return ['action' => $action, 'targets' => $targets, 'ring_seconds' => max(5, min(60, $seconds)), 'voicemail_after' => $voicemailAfter, 'rule_id' => $ruleId];
    }
}
