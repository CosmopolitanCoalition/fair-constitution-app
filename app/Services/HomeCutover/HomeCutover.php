<?php

namespace App\Services\HomeCutover;

use App\Services\Household\Households;
use App\Services\Integrations\Integrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0667: the home cut-over list. The old system stays until the list is complete.
 *
 * The list of a household names each device of the home, the old system that runs it today, the
 * day the device was seen working on this box and the day it was moved. The rule of the row:
 * a device is moved only after it was seen working. The server refuses a move day with no seen day,
 * a move day before the seen day, and a day in the future.
 *
 * The seen day comes from one of three things, and the list says which:
 *   answer   the device answered a check from this box (the test call of its connection);
 *   command  a command this box sent to the device worked (DeviceActions);
 *   owner    the head or an adult of the household saw it work and marked it.
 *
 * Every member of the household reads the list. The head and the adults change it. A person reads
 * and changes the lists of their own households only.
 */
class HomeCutover
{
    public const MAX_DEVICES = 200;

    public const SEEN_HOW = ['answer', 'command', 'owner'];

    private const READY_KEY = 'home.cutover.ready';

    public function __construct(private readonly Households $households, private readonly Integrations $integrations) {}

    /** True when this box has the table. Only a true answer is kept. */
    public static function ready(): bool
    {
        $app = app();
        if ($app->bound(self::READY_KEY)) {
            return true;
        }
        $ok = Schema::hasTable('home_cutover_devices');
        if ($ok) {
            $app->instance(self::READY_KEY, true);
        }

        return $ok;
    }

    /** The head and the adults change the list. */
    public function mayEdit(string $userId, string $householdId): bool
    {
        $m = Str::isUuid($householdId) ? $this->households->membership($userId, $householdId) : null;

        return $m !== null && in_array((string) $m->role, ['head', 'adult'], true);
    }

    /**
     * The page: the households of the person, each with its list.
     *
     * @return array<string, mixed>
     */
    public function view(string $userId): array
    {
        if (! self::ready()) {
            return ['ready' => false, 'households' => [], 'connections' => [], 'today' => $this->today($userId)];
        }
        $this->households->home($userId);
        $ids = $this->households->ids($userId);
        $homes = DB::table('households')->whereIn('id', $ids)->orderBy('created_at')->get(['id', 'name']);
        $rows = DB::table('home_cutover_devices')->whereIn('household_id', $ids)->orderBy('name')->limit(self::MAX_DEVICES * max(1, count($ids)))->get();
        $out = [];
        foreach ($homes as $h) {
            $list = $rows->where('household_id', $h->id)->values()->map(fn ($r) => $this->row($r, $userId))->all();
            $out[] = [
                'id' => (string) $h->id, 'name' => (string) $h->name, 'may_edit' => $this->mayEdit($userId, (string) $h->id), 'devices' => $list,
                'counts' => ['all' => count($list), 'seen' => count(array_filter($list, fn ($d) => $d['seen_on'] !== null)), 'moved' => count(array_filter($list, fn ($d) => $d['moved_on'] !== null))],
                // The old system stays until every device of the list is moved.
                'complete' => $list !== [] && count(array_filter($list, fn ($d) => $d['moved_on'] === null)) === 0,
            ];
        }

        return ['ready' => true, 'households' => $out, 'connections' => $this->connections($userId), 'today' => $this->today($userId)];
    }

    /** Adds a device to the list. Returns a sentence when it cannot be done, else null. */
    public function add(string $userId, string $householdId, string $name, ?string $oldSystem, ?string $connection): ?string
    {
        if (! self::ready()) {
            return __('This box is not ready for the cut-over list yet.');
        }
        if (! $this->mayEdit($userId, $householdId)) {
            return __('Only the head or an adult of the household changes the cut-over list.');
        }
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if ($name === '' || mb_strlen($name) > 80) {
            return __('Write a name for the device, up to 80 characters.');
        }
        if (DB::table('home_cutover_devices')->where('household_id', $householdId)->count() >= self::MAX_DEVICES) {
            return trans_choice('{1} The list holds up to :max_devices device.|[2,*] The list holds up to :max_devices devices.', self::MAX_DEVICES, ['max_devices' => self::MAX_DEVICES]);
        }
        if (DB::table('home_cutover_devices')->where('household_id', $householdId)->whereRaw('lower(name) = ?', [mb_strtolower($name)])->exists()) {
            return __('The list has a device with that name already.');
        }
        $connection = trim((string) $connection);
        if ($connection !== '' && ! in_array($connection, array_column($this->connections($userId), 'key'), true)) {
            return __('Choose one of your own connected devices, or none.');
        }
        $old = trim((string) preg_replace('/\s+/u', ' ', (string) $oldSystem));
        DB::table('home_cutover_devices')->insert([
            'id' => (string) Str::uuid(), 'household_id' => strtolower($householdId), 'name' => $name, 'old_system' => $old !== '' ? mb_substr($old, 0, 80) : null,
            'connection_owner_id' => $connection !== '' ? $userId : null, 'connection' => $connection !== '' ? $connection : null,
            'created_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return null;
    }

    /** The head or an adult saw the device work on this box and marks the day. */
    public function markSeen(string $userId, string $deviceId, ?string $day): ?string
    {
        $d = $this->editable($userId, $deviceId, $refused);
        if ($d === null) {
            return $refused;
        }
        $day = $this->day($userId, $day);
        if ($day === null) {
            return __('Write a day that is today or before today.');
        }
        if ($d->moved_on !== null && $day > substr((string) $d->moved_on, 0, 10)) {
            return __('The device was moved on :moved_on. The day it was seen working cannot be after that day.', ['moved_on' => substr((string) $d->moved_on, 0, 10)]);
        }
        DB::table('home_cutover_devices')->where('id', $d->id)->update(['seen_on' => $day, 'seen_how' => 'owner', 'updated_at' => now()]);

        return null;
    }

    /** Takes the seen day away. Refused while the device has a move day. */
    public function clearSeen(string $userId, string $deviceId): ?string
    {
        $d = $this->editable($userId, $deviceId, $refused);
        if ($d === null) {
            return $refused;
        }
        if ($d->moved_on !== null) {
            return __('This device is marked as moved. Take the move day away first.');
        }
        DB::table('home_cutover_devices')->where('id', $d->id)->update(['seen_on' => null, 'seen_how' => null, 'updated_at' => now()]);

        return null;
    }

    /**
     * Asks the device for an answer now, through the person's own connection of it. A real answer
     * sets the seen day. Returns [refusal or null, the sentence the check gave].
     *
     * @return array{0: ?string, 1: ?string}
     */
    public function check(string $userId, string $deviceId): array
    {
        $d = $this->editable($userId, $deviceId, $refused);
        if ($d === null) {
            return [$refused, null];
        }
        if ($d->connection === null || $d->connection_owner_id === null) {
            return [__('This device has no connection on this box. Connect it first, or mark it yourself after you saw it work.'), null];
        }
        if ((string) $d->connection_owner_id !== $userId) {
            return [__('Another member of the household connected this device. That person runs the check.'), null];
        }
        try {
            $answer = $this->integrations->ping($userId, (string) $d->connection);
        } catch (\Throwable) {
            $answer = ['ok' => false, 'message' => __('The device did not answer.')];
        }
        if (! ($answer['ok'] ?? false)) {
            return [__('The device did not answer the check: :message', ['message' => (string) ($answer['message'] ?? __('no answer.'))]), null];
        }
        $this->seenNow($d, 'answer', $userId);

        return [null, (string) ($answer['message'] ?? '')];
    }

    /**
     * A command this box sent to a connected device of this person worked (DeviceActions). Every
     * row of the person's households that names that connection, and has no seen day yet, gets today.
     */
    public static function commandWorked(string $userId, string $connection): void
    {
        if (! self::ready() || $connection === '') {
            return;
        }
        $rows = DB::table('home_cutover_devices')->where('connection_owner_id', $userId)->where('connection', $connection)->whereNull('seen_on')->limit(20)->get();
        if ($rows->isEmpty()) {
            return;
        }
        $self = app(self::class);
        foreach ($rows as $d) {
            $self->seenNow($d, 'command', $userId);
        }
    }

    /** The device was moved from the old system. Refused with no seen day, and with a day before the seen day. */
    public function markMoved(string $userId, string $deviceId, ?string $day): ?string
    {
        $d = $this->editable($userId, $deviceId, $refused);
        if ($d === null) {
            return $refused;
        }
        if ($d->seen_on === null) {
            return __('This device was not seen working on this box yet. A device is moved only after it was seen working.');
        }
        $day = $this->day($userId, $day);
        if ($day === null) {
            return __('Write a day that is today or before today.');
        }
        $seen = substr((string) $d->seen_on, 0, 10);
        if ($day < $seen) {
            return __('The device was seen working on :seen. The move day cannot be before that day.', ['seen' => $seen]);
        }
        DB::table('home_cutover_devices')->where('id', $d->id)->update(['moved_on' => $day, 'updated_at' => now()]);

        return null;
    }

    /** Takes the move day away: the device is on the old system again. */
    public function clearMoved(string $userId, string $deviceId): ?string
    {
        $d = $this->editable($userId, $deviceId, $refused);
        if ($d === null) {
            return $refused;
        }
        DB::table('home_cutover_devices')->where('id', $d->id)->update(['moved_on' => null, 'updated_at' => now()]);

        return null;
    }

    public function remove(string $userId, string $deviceId): ?string
    {
        $d = $this->editable($userId, $deviceId, $refused);
        if ($d === null) {
            return $refused;
        }
        DB::table('home_cutover_devices')->where('id', $d->id)->delete();

        return null;
    }

    /** @return list<array{key: string, name: string}> the person's own connected devices */
    public function connections(string $userId): array
    {
        if (! Schema::hasTable('user_integrations')) {
            return [];
        }
        $out = [];
        foreach (DB::table('user_integrations')->where('user_id', $userId)->where('enabled', true)->orderBy('provider')->limit(100)->get(['provider', 'config']) as $row) {
            $t = Integrations::provider((string) $row->provider);
            if (! $t || ($t['group'] ?? '') !== 'devices') {
                continue;
            }
            $config = json_decode((string) $row->config, true) ?: [];
            $out[] = ['key' => (string) $row->provider, 'name' => (string) ($config['_label'] ?? $t['name'])];
        }

        return $out;
    }

    /** Sets the seen day to today from a real answer or a command. A move day that is earlier is impossible here: today is never before it. */
    private function seenNow(object $d, string $how, string $userId): void
    {
        $today = $this->today($userId);
        if ($d->moved_on !== null && $today > substr((string) $d->moved_on, 0, 10)) {
            return; // the row keeps its earlier seen day; a later one would stand after the move day
        }
        DB::table('home_cutover_devices')->where('id', $d->id)->update(['seen_on' => $today, 'seen_how' => $how, 'updated_at' => now()]);
    }

    /** The row when the person may change it, else null with the sentence. */
    private function editable(string $userId, string $deviceId, ?string &$refused): ?object
    {
        $refused = null;
        $d = self::ready() && Str::isUuid($deviceId) ? DB::table('home_cutover_devices')->where('id', strtolower($deviceId))->first() : null;
        // A row of another household answers like a row that is not there.
        if ($d === null || $this->households->membership($userId, (string) $d->household_id) === null) {
            $refused = __('That device is not on a list of your household.');

            return null;
        }
        if (! $this->mayEdit($userId, (string) $d->household_id)) {
            $refused = __('Only the head or an adult of the household changes the cut-over list.');

            return null;
        }

        return $d;
    }

    private function row(object $r, string $userId): array
    {
        $seen = $r->seen_on !== null ? substr((string) $r->seen_on, 0, 10) : null;
        $moved = $r->moved_on !== null ? substr((string) $r->moved_on, 0, 10) : null;

        return [
            'id' => (string) $r->id, 'name' => (string) $r->name, 'old_system' => (string) ($r->old_system ?? ''),
            'connection' => $r->connection !== null ? (string) $r->connection : null,
            'can_check' => $r->connection !== null && (string) $r->connection_owner_id === $userId,
            'seen_on' => $seen, 'seen_how' => in_array($r->seen_how, self::SEEN_HOW, true) ? (string) $r->seen_how : null, 'moved_on' => $moved,
            'state' => $moved !== null ? 'moved' : ($seen !== null ? 'seen' : 'waiting'),
            // The rule of the list, read from the row itself: a move day is never before the seen day.
            'order_ok' => $moved === null || ($seen !== null && $moved >= $seen),
        ];
    }

    /** Today in the person's own time zone. */
    private function today(string $userId): string
    {
        $tz = (string) (DB::table('users')->where('id', $userId)->value('timezone') ?: 'UTC');
        try {
            return Carbon::now($tz)->toDateString();
        } catch (\Throwable) {
            return Carbon::now('UTC')->toDateString();
        }
    }

    /** A day in the form 2027-01-31 that is not in the future, or today when none is given. Null when it is not a day. */
    private function day(string $userId, ?string $day): ?string
    {
        $today = $this->today($userId);
        if ($day === null || trim($day) === '') {
            return $today;
        }
        $day = trim($day);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) !== 1) {
            return null;
        }
        try {
            $parsed = Carbon::createFromFormat('!Y-m-d', $day, 'UTC');
        } catch (\Throwable) {
            return null;
        }

        return $parsed !== null && $parsed->toDateString() === $day && $day <= $today ? $day : null;
    }
}
