<?php

namespace App\Services\Assistant\Modes;

use App\Services\Display\ScreenGuard;
use App\Support\DisplaySession;
use App\Support\ReaderLanguage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0733 - the mode of one display.
 *
 * A mode belongs to a display, not to a person: the room screen in the kitchen can be in Media
 * mode while the one in the study is in Developer mode. The display remembers its mode. After the
 * idle time, a setting, it goes back to its default mode. The default is Home unless a person
 * chose another one for that display.
 *
 * A display is named the way the display shell names it: "key:" and the id of its device key.
 * A person's own device is "own:" and the person's id, so two people's own devices never share a mode.
 *
 * A change that a person asks for (voice, key, touch) is made at once. A change nobody asked for
 * goes through ScreenGuard and is refused unless it comes from a top-priority alert.
 */
class DisplayModes
{
    /** The mode every display starts in. */
    public const START = 'home';

    /** The ways a person asks for a change. */
    public const ASKED = ['person', 'voice', 'key', 'touch'];

    /** Seconds typed dictation waits for its screen. */
    private const TYPED_SECONDS = 120;

    /** The most dictated pieces that wait for one screen. */
    private const TYPED_MAX = 20;

    public function __construct(private readonly ModeBook $book) {}

    /** The display behind a signed-in request, or null for a guest or a locked display. */
    public static function displayKeyFor(Request $request): ?string
    {
        if (DisplaySession::mode($request) !== null || $request->user() === null) {
            return null;
        }
        $key = DisplaySession::key($request);
        $uid = (string) $request->user()->getAuthIdentifier();

        return match ($key) {
            'own' => 'own:'.$uid,
            'kiosk' => 'kiosk:'.$uid,
            default => $key,
        };
    }

    /** The name the display shell uses for the same display, for its tab groups and places. */
    public static function shellKey(string $displayKey): string
    {
        return str_starts_with($displayKey, 'own:') ? 'own' : (str_starts_with($displayKey, 'kiosk:') ? 'kiosk' : $displayKey);
    }

    /**
     * The display a voice key speaks through. A device paired for both screen and voice is its own
     * display. A microphone paired alone speaks through the screen of its room, when the room has one.
     */
    public static function forVoiceKey(string $userId, string $apiKeyId): string
    {
        if ($apiKeyId === '') {
            return 'own:'.$userId;
        }
        $screenKey = rescue(function () use ($userId, $apiKeyId) {
            if (! Schema::hasTable('device_pairings') || ! Schema::hasTable('home_room_devices')) {
                return null;
            }
            $device = DB::table('device_pairings')->where('api_key_id', $apiKeyId)->where('user_id', $userId)->where('status', 'paired')->first(['id', 'allowed']);
            if (! $device || $device->allowed !== 'voice') {
                return null;
            }
            $roomId = DB::table('home_room_devices')->where('device_id', $device->id)->where('kind', 'microphone')->value('room_id');
            $screen = $roomId ? DB::table('home_room_devices')->where('room_id', $roomId)->where('kind', 'screen')->orderBy('created_at')->value('device_id') : null;

            return $screen ? DB::table('device_pairings')->where('id', $screen)->where('status', 'paired')->value('api_key_id') : null;
        }, null, false);

        return 'key:'.($screenKey ?: $apiKeyId);
    }

    /**
     * The mode the display is in now, after the idle return. Each answer carries the change id, so a
     * screen applies each change once.
     *
     * @return array<string, mixed>
     */
    public function current(string $displayKey, string $userId): array
    {
        $row = $this->row($displayKey);
        $default = $this->defaultOf($row, $userId, $displayKey);
        if ($row === null) {
            $mode = $this->book->find($userId, $default['key']) ?? $default;

            return $mode + ['change_id' => null, 'changed_by' => null, 'default' => $default['key']];
        }
        $mode = $this->book->find($userId, (string) $row->mode_key);
        $idle = $this->idleMinutes();
        $usedAt = $row->used_at !== null ? \Illuminate\Support\Carbon::parse((string) $row->used_at) : null;
        $stale = $idle > 0 && $usedAt !== null && $usedAt->lessThan(now()->subMinutes($idle));
        if ($mode === null || ($stale && $mode['key'] !== $default['key'])) {
            // The idle time passed, or the mode was removed: the display goes back to its default.
            // The idle time is a setting the person's household lives with, so this counts as asked.
            $this->write($displayKey, $userId, $default, 'idle', touch: false);
            $row = $this->row($displayKey);
            $mode = $default;
        }

        return $mode + ['change_id' => (string) $row->change_id, 'changed_by' => (string) $row->changed_by, 'default' => $default['key']];
    }

    /**
     * A change a person asked for: by voice, by a key or by touch. Returns a plain sentence when the
     * mode is not known, else null.
     */
    public function change(string $displayKey, string $userId, string $modeKey, string $by = 'person'): ?string
    {
        if (! in_array($by, self::ASKED, true)) {
            return __('Only a person can change the mode this way.');
        }
        $mode = $this->book->find($userId, $modeKey);
        if ($mode === null) {
            return self::unknown($modeKey, $this->book->forPerson($userId));
        }
        if (! $this->ready()) {
            return __('Modes cannot be kept on this box yet.');
        }
        $this->write($displayKey, $userId, $mode, $by);
        ModeBook::applyLayout($userId, self::shellKey($displayKey), $mode);

        return null;
    }

    /**
     * A change nobody asked for, for example from an alert. Made only for a top-priority alert.
     * Returns true when the display changed.
     */
    public function unasked(string $displayKey, string $userId, string $modeKey, int|string|null $priority): bool
    {
        if (! ScreenGuard::mayTakeScreen($priority) || ! $this->ready()) {
            return false;
        }
        $mode = $this->book->find($userId, $modeKey);
        if ($mode === null) {
            return false;
        }
        $this->write($displayKey, $userId, $mode, 'alert');

        return true;
    }

    /** Ends a dictation: the display goes back to the mode it was in before, or to its default. */
    public function endDictation(string $displayKey, string $userId): array
    {
        $row = $this->row($displayKey);
        $back = $row !== null && $row->before_mode ? $this->book->find($userId, (string) $row->before_mode) : null;
        $back = ($back === null || $back['dictation']) ? $this->defaultOf($row, $userId, $displayKey) : $back;
        $this->write($displayKey, $userId, $back, 'voice');

        return $back;
    }

    /** The display was used: the idle time starts again. */
    public function touch(string $displayKey): void
    {
        if ($this->ready()) {
            DB::table('display_modes')->where('display_key', $displayKey)->update(['used_at' => now()]);
        }
    }

    /** Sets the mode the display goes back to after the idle time. Returns a sentence when refused. */
    public function setDefault(string $displayKey, string $userId, string $modeKey): ?string
    {
        $mode = $this->book->find($userId, $modeKey);
        if ($mode === null) {
            return self::unknown($modeKey, $this->book->forPerson($userId));
        }
        if ($mode['dictation']) {
            return __('Dictation cannot be the default mode.');
        }
        if (! $this->ready()) {
            return __('Modes cannot be kept on this box yet.');
        }
        if ($this->row($displayKey) === null) {
            $this->write($displayKey, $userId, $mode, 'person');
        }
        DB::table('display_modes')->where('display_key', $displayKey)->update(['default_mode' => $mode['key'], 'updated_at' => now()]);

        return null;
    }

    /** Minutes a display stays in a mode with no use before it goes back to its default. Zero means never. */
    public function idleMinutes(): int
    {
        $stored = rescue(fn () => DB::table('display_settings')->where('key', 'mode_idle_minutes')->value('value'), null, false);
        $minutes = is_numeric($stored) ? (int) $stored : (int) config('display.mode_idle_minutes', 0);

        return max(0, min((int) config('display.idle_max_minutes', 720), $minutes));
    }

    /** The operator sets the idle time of modes for every display of this node. */
    public function setIdleMinutes(int $minutes, string $byUserId): void
    {
        $row = ['value' => (string) max(0, $minutes), 'updated_by' => $byUserId, 'updated_at' => now()];
        DB::table('display_settings')->where('key', 'mode_idle_minutes')->exists()
            ? DB::table('display_settings')->where('key', 'mode_idle_minutes')->update($row)
            : DB::table('display_settings')->insert($row + ['key' => 'mode_idle_minutes', 'created_at' => now()]);
    }

    /** Dictated words for the focused field of one display. The screen takes them once. */
    public function type(string $displayKey, string $text): void
    {
        $text = mb_substr(trim($text), 0, 4000);
        if ($text === '') {
            return;
        }
        $key = 'amd:type:'.$displayKey;
        $list = Cache::get($key, []);
        $list[] = ['n' => (string) Str::uuid(), 'text' => $text];
        Cache::put($key, array_slice($list, -self::TYPED_MAX), self::TYPED_SECONDS);
    }

    /** @return list<array{n: string, text: string}> the dictated words that wait for this display, taken once */
    public function takeTyped(string $displayKey): array
    {
        $list = Cache::pull('amd:type:'.$displayKey, []);

        return is_array($list) ? array_values($list) : [];
    }

    /**
     * What the screen of this request needs: its mode, the layout to show, the modes to pick from
     * and the dictated words to type. Null for a guest, a locked display, or a person's own device:
     * a mode belongs to a room screen.
     *
     * @return array<string, mixed>|null
     */
    public function forScreen(Request $request): ?array
    {
        $displayKey = self::displayKeyFor($request);
        if ($displayKey === null || ! DisplaySession::isKiosk($request)) {
            return null;
        }
        $uid = (string) $request->user()->getAuthIdentifier();
        $mode = $this->current($displayKey, $uid);

        return [
            'key' => $mode['key'], 'name' => $mode['name'], 'layout' => $mode['layout'], 'dictation' => $mode['dictation'],
            'change_id' => $mode['change_id'], 'changed_by' => $mode['changed_by'], 'default' => $mode['default'],
            'modes' => array_map(fn ($m) => ['key' => $m['key'], 'name' => $m['name']], $this->book->forPerson($uid)),
            'typed' => $this->takeTyped($displayKey),
        ];
    }

    /** The plain sentence for a mode nobody has. It names the modes there are. */
    public static function unknown(string $said, array $modes): string
    {
        $names = array_map(fn ($m) => strtolower((string) $m['name']), $modes);

        return __('There is no mode called :said. You can say :names mode.', ['said' => trim($said), 'names' => ReaderLanguage::list(array_slice($names, 0, 8))]);
    }

    /**
     * The person's mode-first toolkits are kept for the tool list (ModeTools) while the mode can last.
     *
     * @param  array<string, mixed>  $mode
     */
    private function write(string $displayKey, string $userId, array $mode, string $by, bool $touch = true): void
    {
        $row = $this->row($displayKey);
        $set = [
            'mode_key' => $mode['key'], 'change_id' => (string) Str::uuid(), 'changed_by' => $by, 'set_by' => $userId, 'updated_at' => now(),
            // Entering a dictation keeps the mode before it, so ending the dictation goes back there.
            'before_mode' => $mode['dictation'] ? ($row !== null && $row->mode_key !== $mode['key'] ? $row->mode_key : ($row->before_mode ?? null)) : null,
        ];
        if ($touch || $row === null) {
            $set['used_at'] = now();
        }
        $row === null
            ? DB::table('display_modes')->insert($set + ['display_key' => $displayKey, 'created_at' => now()])
            : DB::table('display_modes')->where('display_key', $displayKey)->update($set);
        ModeTools::remember($userId, $mode['toolkits'], $this->idleMinutes());
    }

    /** @return array<string, mixed> the default mode of the display */
    private function defaultOf(?object $row, string $userId, ?string $displayKey = null): array
    {
        // Lane voice-join: a screen with no default of its own follows the default mode of its room (RoomModes).
        $key = $row !== null && $row->default_mode ? (string) $row->default_mode
            : (($displayKey !== null ? rescue(fn () => app(RoomModes::class)->defaultFor($displayKey), null, false) : null) ?? self::START);

        return $this->book->find($userId, $key) ?? $this->book->find($userId, self::START) ?? ModeBook::defaults()[0];
    }

    private function row(string $displayKey): ?object
    {
        return $this->ready() ? DB::table('display_modes')->where('display_key', $displayKey)->first() : null;
    }

    private function ready(): bool
    {
        return (bool) rescue(fn () => Schema::hasTable('display_modes'), false, false);
    }
}
