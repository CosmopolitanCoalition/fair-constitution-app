<?php

namespace App\Services\Devices;

use App\Models\User;
use App\Services\Household\Households;
use App\Services\Organizations\OrgAssets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane pair-surfaces (W-0510, W-0532). The identity of a paired device: its owner, its room and
 * its level. DevicePairing makes the device and its key. This class adds what the device is for.
 *
 * Owner. A person, a household or an organization. The person who pairs a device can give it to a
 * household they are an active member of (not as a guest), or to an organization they belong to.
 *
 * Level. What the device may do, proved on every call of its key:
 *   S1  speak only. The device hears and speaks. It opens no screen session.
 *   S2  speak and show what the owner shares. A screen opens as a guest screen of its household.
 *   S3  everything, after a person signs in. A screen of a household opens locked: a member picks
 *       themselves and signs in with their display PIN or passkey. A person's own screen opens as
 *       that person, as before. A voice or a face never signs a person in.
 *
 * A removed device is refused at its next call: its key is revoked, and the check here refuses a
 * key whose device is no longer paired.
 */
class DeviceIdentity
{
    public const LEVELS = ['S1', 'S2', 'S3'];

    public const OWNERS = ['person', 'household', 'organization'];

    /** The lowest level a key scope needs. A scope not named here needs no level. */
    public const SCOPE_LEVEL = ['assistant:voice' => 'S1', 'kiosk:login' => 'S2'];

    public const ROOM_MAX = 60;

    /** The most devices one list shows. */
    private const LIST_LIMIT = 200;

    /** Whether the table has the identity columns. Read once for each instance. */
    private ?bool $ready = null;

    public function __construct(private readonly DevicePairing $pairing, private readonly Households $households) {}

    /** True when the device table has the owner, room and level columns. */
    public function ready(): bool
    {
        return $this->ready ??= Schema::hasTable('device_pairings') && Schema::hasColumn('device_pairings', 'level');
    }

    /** 1, 2 or 3 for a known level. 0 for anything else. */
    public static function rank(?string $level): int
    {
        $i = array_search($level, self::LEVELS, true);

        return $i === false ? 0 : $i + 1;
    }

    /** A known level, or null. */
    public static function level(?string $level): ?string
    {
        return in_array($level, self::LEVELS, true) ? $level : null;
    }

    /** The level a new device gets when the person picks none. */
    public static function defaultLevel(string $allowed, string $ownerType): string
    {
        if ($allowed === 'voice') {
            return 'S1';
        }

        return $ownerType === 'person' ? 'S3' : 'S2';
    }

    /** The level of one device. A node before the database update treats every device as S3, as before. */
    public function levelOf(string $deviceId): string
    {
        if (! $this->ready()) {
            return 'S3';
        }

        return self::level((string) DB::table('device_pairings')->where('id', $deviceId)->value('level')) ?? 'S3';
    }

    /** The device row that holds this key, or null when the key is not a device key. */
    public function ofKey(string $apiKeyId): ?object
    {
        if (! Schema::hasTable('device_pairings') || $apiKeyId === '') {
            return null;
        }

        return DB::table('device_pairings')->where('api_key_id', $apiKeyId)->orderByDesc('created_at')->first();
    }

    /**
     * The check on every call of a key. Null when the call may go on. "revoked" when the key
     * belongs to a device that was removed. "level" when the device's level is below $need.
     * A key that is not a device key is not checked here.
     */
    public function prove(string $apiKeyId, ?string $need): ?string
    {
        $row = $this->ofKey($apiKeyId);
        if ($row === null) {
            return null;
        }
        if ((string) $row->status !== 'paired') {
            return 'revoked';
        }
        if ($need !== null && $this->ready() && self::rank((string) ($row->level ?? '')) < self::rank($need)) {
            return 'level';
        }

        return null;
    }

    /** The check for one key scope. */
    public function proveScope(string $apiKeyId, string $scope): ?string
    {
        return $this->prove($apiKeyId, self::SCOPE_LEVEL[$scope] ?? null);
    }

    /**
     * The owner id the person may give a device, or null when they may not.
     * A person gives a device to themselves, to a household they belong to (not as a guest), or
     * to an organization they belong to now.
     */
    public function mayOwn(string $userId, string $type, ?string $ownerId): ?string
    {
        if ($type === 'person') {
            return $ownerId === null || $ownerId === '' || $ownerId === $userId ? $userId : null;
        }
        if ($ownerId === null || ! Str::isUuid($ownerId)) {
            return null;
        }
        if ($type === 'household') {
            if (! Schema::hasTable('household_members')) {
                return null;
            }
            $m = $this->households->membership($userId, $ownerId);

            return $m !== null && (string) $m->role !== 'guest' ? $ownerId : null;
        }
        if ($type === 'organization') {
            return rescue(fn () => app(OrgAssets::class)->sees($userId, $ownerId), false, false) ? $ownerId : null;
        }

        return null;
    }

    /**
     * Sets the owner, room and level of a device the person just approved by its code.
     * $d holds owner_type, owner_id, room and level, each optional.
     *
     * @param  array<string, mixed>  $d
     */
    public function place(string $userId, string $typedCode, array $d): void
    {
        if (! $this->ready()) {
            return;
        }
        $row = DB::table('device_pairings')->where('code_hash', DevicePairing::hashCode($typedCode))
            ->where('user_id', $userId)->where('status', 'approved')->first(['id', 'allowed']);
        if ($row === null) {
            return;
        }
        $type = in_array($d['owner_type'] ?? null, self::OWNERS, true) ? (string) $d['owner_type'] : 'person';
        $owner = $this->mayOwn($userId, $type, isset($d['owner_id']) ? (string) $d['owner_id'] : null);
        if ($owner === null) {
            [$type, $owner] = ['person', $userId];
        }
        DB::table('device_pairings')->where('id', $row->id)->update([
            'owner_type' => $type, 'owner_id' => $owner,
            'room' => self::room($d['room'] ?? null),
            'level' => self::level($d['level'] ?? null) ?? self::defaultLevel((string) $row->allowed, $type),
            'updated_at' => now(),
        ]);
    }

    /**
     * Changes the name, room, level or owner of a device. Null when done, or a sentence that
     * says why not. Only a person who may manage the device changes it.
     *
     * @param  array<string, mixed>  $d
     */
    public function update(User $user, string $id, array $d): ?string
    {
        $row = $this->manageable($user, $id);
        if ($row === null) {
            return 'not-found';
        }
        // The key of a device acts for the person who paired it. Only that person decides who owns it.
        $pairer = (string) $row->user_id === (string) $user->getKey();
        if (! $pairer && array_key_exists('owner_type', $d)) {
            return __('Only the person who paired this device changes its owner.');
        }
        $set = [];
        if (array_key_exists('name', $d) && is_string($d['name']) && trim($d['name']) !== '') {
            $set['name'] = Str::limit(trim($d['name']), 80, '');
        }
        if ($this->ready()) {
            if (array_key_exists('room', $d)) {
                $set['room'] = self::room($d['room']);
            }
            if (array_key_exists('level', $d)) {
                $level = self::level(is_string($d['level']) ? $d['level'] : null);
                if ($level === null) {
                    return __('Pick a level: S1, S2 or S3.');
                }
                // A household's S3 screen opens locked. Any other S3 screen opens as the person who paired it, so only that person sets S3.
                if ($level === 'S3' && ! $pairer && ($row->owner_type ?? 'person') !== 'household') {
                    return __('Only the person who paired this device sets level S3.');
                }
                $set['level'] = $level;
            }
            if (array_key_exists('owner_type', $d)) {
                $type = in_array($d['owner_type'], self::OWNERS, true) ? (string) $d['owner_type'] : null;
                // The new owner is checked against the person who paired the device: the key acts for that person.
                $owner = $type === null ? null : $this->mayOwn((string) $row->user_id, $type, isset($d['owner_id']) ? (string) $d['owner_id'] : null);
                if ($owner === null) {
                    return __('The device cannot belong to that owner.');
                }
                $set['owner_type'] = $type;
                $set['owner_id'] = $owner;
            }
        }
        if ($set !== []) {
            DB::table('device_pairings')->where('id', $row->id)->update($set + ['updated_at' => now()]);
        }

        return null;
    }

    /** Removes a device and revokes its key at once. False when the person may not manage it. */
    public function revoke(User $user, string $id): bool
    {
        $row = $this->manageable($user, $id);

        return $row !== null && $this->pairing->remove((string) $row->user_id, (string) $row->id);
    }

    /**
     * The device, when this person may change it: the person who paired it, a head of the
     * household that owns it, or an officer of the organization that owns it.
     */
    public function manageable(User $user, string $id): ?object
    {
        if (! Str::isUuid($id)) {
            return null;
        }
        $row = DB::table('device_pairings')->where('id', $id)->whereIn('status', ['approved', 'paired'])->first();
        if ($row === null) {
            return null;
        }
        $uid = (string) $user->getKey();
        if ((string) $row->user_id === $uid) {
            return $row;
        }
        if (! $this->ready() || $row->owner_id === null) {
            return null;
        }
        if ($row->owner_type === 'household' && Schema::hasTable('household_members')) {
            $m = $this->households->membership($uid, (string) $row->owner_id);

            return $m !== null && (string) $m->role === 'head' ? $row : null;
        }
        if ($row->owner_type === 'organization') {
            return rescue(fn () => app(OrgAssets::class)->mayManage($user, (string) $row->owner_id), false, false) ? $row : null;
        }

        return null;
    }

    /**
     * The devices a person sees on the node: their own, and the devices of the households and
     * organizations they belong to. Each row says whether the person may change it.
     *
     * @return list<array<string, mixed>>
     */
    public function devices(User $user): array
    {
        $uid = (string) $user->getKey();
        $own = $this->pairing->devices($uid)->all();
        if (! $this->ready()) {
            return array_map(fn ($d) => $d + ['owner_type' => 'person', 'owner_id' => $uid, 'owner_name' => null, 'room' => null, 'level' => 'S3', 'mine' => true, 'manage' => true], $own);
        }
        $extra = DB::table('device_pairings')->whereIn('id', array_column($own, 'id'))->get(['id', 'owner_type', 'owner_id', 'room', 'level'])->keyBy('id');
        $out = [];
        foreach ($own as $d) {
            $x = $extra[$d['id']] ?? null;
            $out[] = $d + self::identity($x, $uid) + ['mine' => true, 'manage' => true];
        }
        // The devices of the person's households and organizations, paired by another member.
        $groups = [];
        if (Schema::hasTable('household_members')) {
            foreach ($this->households->ids($uid, true) as $hid) {
                $groups[] = ['household', $hid];
            }
        }
        foreach ((array) rescue(fn () => app(OrgAssets::class)->orgsOf($uid), [], false) as $oid) {
            $groups[] = ['organization', (string) $oid];
        }
        if ($groups !== []) {
            $rows = DB::table('device_pairings')->where('status', 'paired')->where('user_id', '!=', $uid)
                ->where(function ($w) use ($groups) {
                    foreach ($groups as [$type, $id]) {
                        $w->orWhere(fn ($q) => $q->where('owner_type', $type)->where('owner_id', $id));
                    }
                })->orderBy('name')->limit(self::LIST_LIMIT)->get();
            $live = DB::table('api_keys')->whereIn('id', $rows->pluck('api_key_id')->filter()->values()->all())->whereNull('revoked_at')
                ->get(['id', 'last_used_at'])->keyBy('id');
            foreach ($rows as $r) {
                $key = $r->api_key_id ? ($live[$r->api_key_id] ?? null) : null;
                if ($key === null) {
                    continue;
                }
                $out[] = [
                    'id' => (string) $r->id, 'name' => (string) $r->name, 'kind' => (string) $r->kind, 'allowed' => (string) $r->allowed,
                    'layout' => DevicePairing::layout($r->layout ?? null), 'collected' => true,
                    'paired_at' => $r->approved_at, 'last_seen_at' => $key->last_used_at,
                    // Lane voice-satellite (W-0726): the device sends its spoken requests to the node as audio.
                    'satellite' => ! empty($r->satellite_at ?? null),
                ] + self::identity($r, $uid) + ['mine' => false, 'manage' => $this->manageable($user, (string) $r->id) !== null];
            }
        }
        $names = $this->ownerNames($out);
        foreach ($out as &$d) {
            $d['owner_name'] = $names[$d['owner_type'].':'.$d['owner_id']] ?? null;
        }
        unset($d);

        return $out;
    }

    /**
     * The owners a person can pick for a device: themselves, their households, their organizations.
     *
     * @return list<array{type: string, id: string, name: ?string}>
     */
    public function owners(string $userId): array
    {
        $out = [['type' => 'person', 'id' => $userId, 'name' => null]];
        if (Schema::hasTable('household_members')) {
            $ids = $this->households->ids($userId, true);
            if ($ids !== []) {
                foreach (DB::table('households')->whereIn('id', $ids)->orderBy('name')->limit(50)->get(['id', 'name']) as $h) {
                    $out[] = ['type' => 'household', 'id' => (string) $h->id, 'name' => (string) $h->name];
                }
            }
        }
        $orgs = (array) rescue(fn () => app(OrgAssets::class)->orgsOf($userId), [], false);
        if ($orgs !== [] && Schema::hasTable('organizations')) {
            foreach (DB::table('organizations')->whereIn('id', array_slice($orgs, 0, 50))->orderBy('name')->get(['id', 'name']) as $o) {
                $out[] = ['type' => 'organization', 'id' => (string) $o->id, 'name' => (string) $o->name];
            }
        }

        return $out;
    }

    /**
     * What a device of level S2 or more reads about its owner: the owner's name and the screens
     * of the same owner with their rooms. Nothing of any one person. $askedHousehold is a
     * household the device names. A device reads only its own owner: any other household is refused.
     *
     * @return array<string, mixed>|null  null when the device asks for an owner that is not its own
     */
    public function home(object $device, ?string $askedHousehold = null): ?array
    {
        $type = $this->ready() ? (string) ($device->owner_type ?? 'person') : 'person';
        $ownerId = (string) ($device->owner_id ?? $device->user_id);
        if ($askedHousehold !== null && $askedHousehold !== '' && ($type !== 'household' || $askedHousehold !== $ownerId)) {
            return null;
        }
        $name = $this->ownerNames([['owner_type' => $type, 'owner_id' => $ownerId]])[$type.':'.$ownerId] ?? null;
        $screens = [];
        if ($this->ready()) {
            $screens = DB::table('device_pairings')->where('status', 'paired')->whereIn('allowed', ['display', 'both'])
                ->where('owner_type', $type)->where('owner_id', $ownerId)->orderBy('name')->limit(50)->get(['id', 'name', 'room', 'level'])
                ->map(fn ($s) => ['id' => (string) $s->id, 'name' => (string) $s->name, 'room' => $s->room, 'level' => self::level($s->level) ?? 'S3'])->all();
        }

        return ['owner_type' => $type, 'owner_id' => $ownerId, 'owner_name' => $name, 'screens' => $screens];
    }

    /** The facts a device reads about itself. */
    public function facts(object $device): array
    {
        return [
            'id' => (string) $device->id, 'name' => (string) $device->name, 'kind' => (string) $device->kind,
            'allowed' => (string) $device->allowed, 'room' => $device->room ?? null,
            'level' => $this->ready() ? (self::level($device->level ?? null) ?? 'S3') : 'S3', 'owner_type' => $this->ready() ? (string) ($device->owner_type ?? 'person') : 'person',
        ];
    }

    /**
     * Sets the display session of a paired screen by its level, right after the screen signed in
     * with its key. S2: the screen shows only what its household shares (guest mode). S3 of a
     * household: the screen opens locked, and a member signs in with their display PIN or passkey.
     * S3 of a person: the screen stays that person's own, as before.
     */
    public function openDisplay(Request $request, string $apiKeyId): void
    {
        if (! $this->ready() || ! $request->hasSession()) {
            return;
        }
        $row = $this->ofKey($apiKeyId);
        if ($row === null) {
            return;
        }
        $level = self::level($row->level ?? null) ?? 'S3';
        if ($row->owner_type === 'household' && $row->owner_id !== null) {
            $request->session()->put('display.household', (string) $row->owner_id);
        }
        if ($level === 'S2') {
            $request->session()->put('display.mode', 'guest');
        } elseif ($level === 'S3' && $row->owner_type === 'household' && $row->owner_id !== null) {
            $request->session()->put('display.mode', 'locked');
        }
    }

    /**
     * True when a person may sign in on the screen behind this request. A paired screen below
     * level S3, or one that was removed, takes no sign-in. A session that is not a paired screen
     * is not checked here.
     */
    public function maySignIn(Request $request): bool
    {
        if (! $this->ready() || ! $request->hasSession()) {
            return true;
        }
        $keyId = (string) ($request->session()->get('display.device') ?: $request->session()->get('kiosk_key', ''));
        if (! Str::isUuid($keyId)) {
            return true;
        }
        $row = $this->ofKey($keyId);

        return $row === null || ((string) $row->status === 'paired' && (self::level($row->level ?? null) ?? 'S3') === 'S3');
    }

    /** A room name as typed: trimmed and short. An empty name is no room. */
    public static function room(mixed $room): ?string
    {
        if (! is_string($room)) {
            return null;
        }
        $room = trim((string) preg_replace('/\s+/', ' ', $room));

        return $room === '' ? null : Str::limit($room, self::ROOM_MAX, '');
    }

    /** @return array{owner_type: string, owner_id: string, room: ?string, level: string} */
    private static function identity(?object $row, string $uid): array
    {
        return [
            'owner_type' => (string) ($row->owner_type ?? 'person'),
            'owner_id' => (string) ($row->owner_id ?? $uid),
            'room' => $row->room ?? null,
            'level' => self::level($row->level ?? null) ?? 'S3',
        ];
    }

    /**
     * The names of the households and organizations in a list of devices. A person owner has no
     * name here: the page says "you" or "a member".
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, string>
     */
    private function ownerNames(array $rows): array
    {
        $want = ['household' => [], 'organization' => []];
        foreach ($rows as $r) {
            if (isset($want[$r['owner_type']])) {
                $want[$r['owner_type']][] = (string) $r['owner_id'];
            }
        }
        $out = [];
        foreach (['household' => 'households', 'organization' => 'organizations'] as $type => $table) {
            $ids = array_values(array_unique(array_filter($want[$type], fn ($v) => Str::isUuid($v))));
            if ($ids === [] || ! Schema::hasTable($table)) {
                continue;
            }
            foreach (DB::table($table)->whereIn('id', $ids)->limit(100)->get(['id', 'name']) as $r) {
                $out[$type.':'.$r->id] = (string) $r->name;
            }
        }

        return $out;
    }
}
