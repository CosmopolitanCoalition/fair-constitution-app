<?php

namespace App\Services\Household;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * A shared household display: who may take it over, the per-person display PIN, the change of
 * person, guest mode, and what a guest reads.
 *
 * The display belongs to one household: the household of the person it was first signed in for.
 * Only active members of that household appear on the picker. People are read by id, never by a
 * scan of the users table.
 */
class SharedDisplay
{
    public function __construct(private readonly Households $households) {}

    /** The household this display belongs to. Fixed on first use and kept through every change of person. */
    public function household(Request $request): string
    {
        $id = (string) $request->session()->get('display.household', '');
        if ($id === '' || ! DB::table('households')->where('id', $id)->whereNull('deleted_at')->exists()) {
            $id = (string) $this->households->home((string) $request->user()->id)->id;
            $request->session()->put('display.household', $id);
        }

        return $id;
    }

    /**
     * The active members of the household, for the picker. No email address is shown.
     *
     * @return list<array{user_id: string, name: string, role: string, has_pin: bool, has_passkey: bool}>
     */
    public function people(string $householdId): array
    {
        $members = DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')->whereNull('h.deleted_at')
            ->where('m.household_id', $householdId)->where('m.status', 'active')->orderBy('m.created_at')->orderBy('m.id')->limit(50)->get(['m.user_id', 'm.role']);
        $ids = $members->pluck('user_id')->map(fn ($v) => (string) $v)->all();
        if ($ids === []) {
            return [];
        }
        $users = DB::table('users')->whereIn('id', $ids)->whereNull('deleted_at')->get(['id', 'name', 'display_name', 'status'])->keyBy('id');
        $pins = DB::table('display_pins')->whereIn('user_id', $ids)->pluck('user_id')->map(fn ($v) => (string) $v)->all();
        // The passkey table is absent on a box that has not migrated yet. The picker still works with PINs.
        $keys = rescue(fn () => DB::table('user_passkeys')->whereIn('user_id', $ids)->distinct()->pluck('user_id')->map(fn ($v) => (string) $v)->all(), [], false);
        $out = [];
        foreach ($members as $m) {
            $u = $users[$m->user_id] ?? null;
            if (! $u || in_array((string) $u->status, ['closed', 'deceased'], true)) {
                continue;
            }
            $out[] = ['user_id' => (string) $m->user_id, 'name' => (string) ($u->display_name ?: $u->name), 'role' => (string) $m->role,
                'has_pin' => in_array((string) $m->user_id, $pins, true), 'has_passkey' => in_array((string) $m->user_id, $keys, true)];
        }

        return $out;
    }

    /** True when the person may take over a display of this household. */
    public function isMember(string $householdId, string $userId): bool
    {
        foreach ($this->people($householdId) as $p) {
            if ($p['user_id'] === $userId) {
                return true;
            }
        }

        return false;
    }

    public function hasPin(string $userId): bool
    {
        return DB::table('display_pins')->where('user_id', $userId)->exists();
    }

    /** Why a PIN is refused, as a sentence, or null when it is acceptable: 4 to 8 digits, not one digit repeated, not a plain run. */
    public function pinProblem(string $pin): ?string
    {
        if (! preg_match('/^\d{4,8}$/', $pin)) {
            return __('A display PIN is 4 to 8 digits.');
        }
        if (count(array_unique(str_split($pin))) === 1 || str_contains('0123456789', $pin) || str_contains('9876543210', $pin)) {
            return __('That PIN is too easy to guess. Pick another.');
        }

        return null;
    }

    /** Store the hash of the person's display PIN. The PIN itself is not kept. */
    public function setPin(string $userId, string $pin): void
    {
        $hash = Hash::make($pin);
        DB::table('display_pins')->where('user_id', $userId)->exists()
            ? DB::table('display_pins')->where('user_id', $userId)->update(['pin_hash' => $hash, 'updated_at' => now()])
            : DB::table('display_pins')->insert(['user_id' => $userId, 'pin_hash' => $hash, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function clearPin(string $userId): void
    {
        DB::table('display_pins')->where('user_id', $userId)->delete();
    }

    public function checkPin(string $userId, string $pin): bool
    {
        $hash = DB::table('display_pins')->where('user_id', $userId)->value('pin_hash');

        return is_string($hash) && $hash !== '' && Hash::check($pin, $hash);
    }

    /**
     * The display becomes this person's. The old session is emptied and gets a new id, so nothing of
     * the person before stays. The kiosk flag, the display's household and the name of its device are kept.
     */
    public function become(Request $request, User $user, string $householdId, string $openedBy): void
    {
        // The name of the device is read first: it stays with the display through the change of person.
        $device = (string) $request->session()->get('display.device', '');
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $request->session()->put('kiosk', true);
        $request->session()->put('display', ['household' => $householdId, 'opened_by' => $openedBy] + ($device !== '' ? ['device' => $device] : []));
    }

    /** Guest mode is a flag on the display session. It gets a new session id. */
    public function enterGuest(Request $request): void
    {
        $request->session()->forget(['jarvis_shell', 'passkey.assert', 'passkey.register']);
        \App\Support\LockedArea::close($request);
        $request->session()->put('display.mode', 'guest');
        $request->session()->regenerate();
    }

    /** The guest leaves. The display locks: it shows the picker and nothing else until a member unlocks it. */
    public function leaveGuest(Request $request): void
    {
        $this->lock($request);
    }

    /** Lock the display: it shows the picker and nothing else until a member unlocks it. It gets a new session id. */
    public function lock(Request $request): void
    {
        $request->session()->forget(['jarvis_shell', 'passkey.assert', 'passkey.register']);
        \App\Support\LockedArea::close($request);
        $request->session()->put('display.mode', 'locked');
        $request->session()->regenerate();
    }

    /** True when one member of the household can unlock the display, with a display PIN or a passkey. */
    public function canUnlock(string $householdId): bool
    {
        foreach ($this->people($householdId) as $p) {
            if ($p['has_pin'] || $p['has_passkey']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Minutes a shared display waits with no use before it goes back to the picker. Zero means never.
     * The operator's value is read first. With none, the config default applies.
     */
    public function idleMinutes(): int
    {
        $max = (int) config('display.idle_max_minutes', 720);
        // The settings table is absent on a box that has not migrated yet. The config default still applies.
        $stored = rescue(fn () => DB::table('display_settings')->where('key', 'idle_minutes')->value('value'), null, false);
        $minutes = is_numeric($stored) ? (int) $stored : (int) config('display.idle_minutes', 15);

        return max(0, min($max, $minutes));
    }

    /** The operator sets the idle wait for every shared display of this node. */
    public function setIdleMinutes(int $minutes, string $byUserId): void
    {
        $row = ['value' => (string) $minutes, 'updated_by' => $byUserId, 'updated_at' => now()];
        DB::table('display_settings')->where('key', 'idle_minutes')->exists()
            ? DB::table('display_settings')->where('key', 'idle_minutes')->update($row)
            : DB::table('display_settings')->insert($row + ['key' => 'idle_minutes', 'created_at' => now()]);
    }

    /**
     * What the household shares, for a guest to read: coming events on shared calendars, open tasks
     * on shared lists and shared notes. A member's own events, tasks and notes are never in it.
     *
     * @return array{household: string, events: list<object>, tasks: list<object>, notes: list<object>}
     */
    public function shared(string $householdId): array
    {
        // The audience class (W-0504) says what a guest sees: what the household owns, and what a member opened to the household with guests included.
        $audience = app(\App\Services\Sharing\Audience::class);
        $calendars = $audience->guestItems($householdId, 'calendar');
        $lists = $audience->guestItems($householdId, 'task_list');
        $single = $audience->guestItems($householdId, 'event');
        $notes = $audience->guestItems($householdId, 'note');

        return [
            'household' => (string) DB::table('households')->where('id', $householdId)->value('name'),
            'events' => $calendars === [] && $single === [] ? [] : DB::table('personal_events')->where(fn ($w) => $w->whereIn('calendar_id', $calendars)->orWhereIn('id', $single))->whereNull('deleted_at')->where('status', '!=', 'cancelled')
                ->where('ends_at', '>=', now())->orderBy('starts_at')->limit(30)->get(['id', 'title', 'starts_at', 'ends_at', 'location'])->all(),
            'tasks' => $lists === [] ? [] : DB::table('personal_tasks')->whereIn('project_id', $lists)->whereNull('deleted_at')->where('status', 'open')
                ->orderByRaw('due_at is null')->orderBy('due_at')->limit(50)->get(['id', 'title', 'due_at'])->all(),
            'notes' => $notes === [] ? [] : DB::table('personal_notes')->whereIn('id', $notes)->whereNull('deleted_at')->where('status', 'active')
                // Lane locked-area (W-0607): a locked note never shows to a guest on a shared display.
                ->tap(fn ($q) => \App\Support\LockedArea::exclude($q, null, '', 'note', 'personal_notes.id', 'personal_notes.user_id'))
                ->orderByDesc('pinned')->orderByDesc('updated_at')->limit(30)->get(['id', 'title', 'body'])->all(),
        ];
    }
}
