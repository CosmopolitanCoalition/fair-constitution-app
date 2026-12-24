<?php

namespace App\Services\Devices;

use App\Support\ApiKeys;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Pairing a device by a short code (W-0510, W-0532).
 *
 * A new device (a voice satellite, a TV, a phone) asks for a code and shows it. A signed-in person
 * types the code on their own device and picks what the device may do. The device then collects
 * its own key once, through a poll. The key is an ordinary ApiKeys key of that person with only
 * the scopes of the choice. Removing the device revokes that key at once.
 *
 * The code and the device's poll secret are stored as hashes. The key is made at the moment the
 * device collects it, so no usable key is ever stored.
 */
class DevicePairing
{
    public const KINDS = ['voice', 'tv', 'phone', 'other'];

    /** What a person can allow, and the key scopes each choice gives. */
    public const ALLOW = [
        'display' => ['kiosk:login'],
        'voice' => ['assistant:voice'],
        'both' => ['kiosk:login', 'assistant:voice'],
    ];

    /** The page layouts of a paired screen. "car" has large buttons and a short set of pages (W-0549). */
    public const LAYOUTS = ['standard', 'car'];

    /** Minutes a code can be typed, and minutes an approved device has to collect its key. */
    public const CODE_MINUTES = 10;

    public const COLLECT_MINUTES = 10;

    /** The most paired devices one person keeps. */
    public const MAX_DEVICES = 50;

    /** Letters and digits that are hard to mix up. No I, O, 0 or 1. */
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private const CODE_LENGTH = 8;

    /**
     * A device asks to be paired. The answer holds the code to show and the secret to poll with.
     * Both are given here and nowhere else.
     *
     * The device can ask for a page layout. The person who approves can change it.
     *
     * @return array{code: string, poll_token: string, expires_in: int, interval: int}
     */
    public function start(string $name, string $kind, ?string $layout = null): array
    {
        // Requests nobody approved are dropped a day after they ran out. The index on expires_at bounds this.
        DB::table('device_pairings')->where('status', 'waiting')->where('expires_at', '<', now()->subDay())->delete();

        $kind = in_array($kind, self::KINDS, true) ? $kind : 'other';
        $name = trim($name) !== '' ? Str::limit(trim($name), 80, '') : __('Device');
        $poll = Str::random(48);
        do {
            $code = '';
            for ($i = 0; $i < self::CODE_LENGTH; $i++) {
                $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
        } while (DB::table('device_pairings')->where('code_hash', self::hashCode($code))->exists());

        DB::table('device_pairings')->insert([
            'id' => (string) Str::uuid(), 'name' => $name, 'kind' => $kind,
            'code_hash' => self::hashCode($code), 'poll_hash' => hash('sha256', $poll),
            'status' => 'waiting', 'expires_at' => now()->addMinutes(self::CODE_MINUTES),
            'created_at' => now(), 'updated_at' => now(),
        ] + (self::hasLayout() ? ['layout' => self::layout($layout)] : []));

        return [
            'code' => substr($code, 0, 4).'-'.substr($code, 4),
            'poll_token' => $poll,
            'expires_in' => self::CODE_MINUTES * 60,
            'interval' => 3,
        ];
    }

    /** The code as typed, without spaces, dashes or lower case. */
    public static function normalize(string $typed): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $typed));
    }

    /** A known layout name. Anything else is the standard layout. */
    public static function layout(?string $layout): string
    {
        return in_array($layout, self::LAYOUTS, true) ? $layout : 'standard';
    }

    /** True when the table has the layout column. A box before that database update has standard screens only. */
    private static function hasLayout(): bool
    {
        return Schema::hasColumn('device_pairings', 'layout');
    }

    /** The layout of the paired device that holds this key. Standard when the key is not a paired device's key. */
    public function layoutOfKey(string $apiKeyId): string
    {
        if (! self::hasLayout()) {
            return 'standard';
        }

        return self::layout(DB::table('device_pairings')->where('api_key_id', $apiKeyId)->where('status', 'paired')->value('layout'));
    }

    /** The stored hash of a code. Public for DeviceIdentity::place (lane pair-surfaces), which finds the row a code approved. */
    public static function hashCode(string $code): string
    {
        return hash('sha256', 'device-pairing:'.self::normalize($code));
    }

    /**
     * The device a live code names, for the "is this your device" line. Null when the code is
     * wrong, ran out or was used.
     */
    public function waiting(string $typed): ?object
    {
        return DB::table('device_pairings')->where('code_hash', self::hashCode($typed))
            ->where('status', 'waiting')->where('expires_at', '>', now())
            ->first(self::hasLayout() ? ['id', 'name', 'kind', 'layout'] : ['id', 'name', 'kind']);
    }

    /**
     * A person approves a code. True when the code was live and is now theirs. A code works once:
     * the update only matches a row that still waits.
     */
    public function approve(string $userId, string $typed, string $allowed, ?string $name = null, ?string $layout = null): bool
    {
        if (! isset(self::ALLOW[$allowed])) {
            return false;
        }
        $set = ['status' => 'approved', 'user_id' => $userId, 'allowed' => $allowed, 'approved_at' => now(), 'updated_at' => now()];
        if ($name !== null && trim($name) !== '') {
            $set['name'] = Str::limit(trim($name), 80, '');
        }
        // With no layout chosen at approval, the layout the device asked for stays.
        if ($layout !== null && self::hasLayout()) {
            $set['layout'] = self::layout($layout);
        }

        return DB::table('device_pairings')->where('code_hash', self::hashCode($typed))
            ->where('status', 'waiting')->where('expires_at', '>', now())->update($set) === 1;
    }

    /**
     * The device polls with its secret. The status is waiting, paired (with the key, once) or gone.
     *
     * @return array{status: string, key?: string, key_id?: string, allowed?: string, scopes?: list<string>, layout?: string}
     */
    public function collect(string $pollToken): array
    {
        $row = DB::table('device_pairings')->where('poll_hash', hash('sha256', $pollToken))->first();
        if (! $row) {
            return ['status' => 'gone'];
        }
        if ($row->status === 'waiting') {
            return ['status' => now()->lt($row->expires_at) ? 'waiting' : 'gone'];
        }
        if ($row->status !== 'approved' || ! isset(self::ALLOW[(string) $row->allowed])) {
            // Already collected, or removed by the person. The key is never given twice.
            return ['status' => 'gone'];
        }
        if (now()->gt(Carbon::parse($row->approved_at)->addMinutes(self::COLLECT_MINUTES))) {
            return ['status' => 'gone'];
        }
        // Only one poll wins this update, so only one key is ever made for a device. The key is
        // made in the same transaction, so a removal that comes at the same moment sees the key.
        $scopes = self::ALLOW[(string) $row->allowed];
        $issued = DB::transaction(function () use ($row, $scopes) {
            $won = DB::table('device_pairings')->where('id', $row->id)->where('status', 'approved')
                ->update(['status' => 'paired', 'paired_at' => now(), 'updated_at' => now()]) === 1;
            if (! $won) {
                return null;
            }
            $issued = ApiKeys::issue((string) $row->user_id, Str::limit(__('Device: :name', ['name' => $row->name]), 80, ''), $scopes);
            DB::table('device_pairings')->where('id', $row->id)->update(['api_key_id' => $issued['id']]);

            return $issued;
        });
        if ($issued === null) {
            return ['status' => 'gone'];
        }

        return ['status' => 'paired', 'key' => $issued['key'], 'key_id' => $issued['id'], 'allowed' => (string) $row->allowed, 'scopes' => $scopes, 'layout' => self::layout($row->layout ?? null)];
    }

    /** How many devices the person has that are approved or paired. */
    public function count(string $userId): int
    {
        return $this->devices($userId)->count();
    }

    /**
     * The person's devices, newest first. A device whose key was revoked elsewhere is left out.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function devices(string $userId): Collection
    {
        $rows = DB::table('device_pairings')->where('user_id', $userId)->whereIn('status', ['approved', 'paired'])
            ->orderByDesc('approved_at')->limit(self::MAX_DEVICES * 2)->get();
        $keys = DB::table('api_keys')->whereIn('id', $rows->pluck('api_key_id')->filter()->values()->all())
            ->get(['id', 'last_used_at', 'revoked_at'])->keyBy('id');

        return $rows->map(function ($d) use ($keys) {
            $key = $d->api_key_id ? ($keys[$d->api_key_id] ?? null) : null;
            if ($d->status === 'paired' && (! $key || $key->revoked_at)) {
                return null;
            }
            if ($d->status === 'approved' && now()->gt(Carbon::parse($d->approved_at)->addMinutes(self::COLLECT_MINUTES))) {
                return null;
            }

            return [
                'id' => $d->id, 'name' => $d->name, 'kind' => $d->kind, 'allowed' => $d->allowed,
                'layout' => self::layout($d->layout ?? null),
                'collected' => $d->status === 'paired',
                'paired_at' => $d->approved_at,
                'last_seen_at' => $key?->last_used_at,
                // Lane voice-satellite (W-0726): the device sends its spoken requests to the node as audio.
                'satellite' => ! empty($d->satellite_at ?? null),
            ];
        })->filter()->values();
    }

    /** Removes the person's device and revokes its key at once. False when it is not their device. */
    public function remove(string $userId, string $id): bool
    {
        $row = DB::table('device_pairings')->where('id', $id)->where('user_id', $userId)->whereIn('status', ['approved', 'paired'])->first();
        if (! $row) {
            return false;
        }
        DB::transaction(function () use ($row, $userId) {
            DB::table('device_pairings')->where('id', $row->id)->update(['status' => 'removed', 'removed_at' => now(), 'updated_at' => now()]);
            // The key is read after the update, so a key made a moment ago is revoked too.
            $keyId = DB::table('device_pairings')->where('id', $row->id)->value('api_key_id');
            if ($keyId) {
                DB::table('api_keys')->where('id', $keyId)->where('user_id', $userId)->whereNull('revoked_at')
                    ->update(['revoked_at' => now(), 'updated_at' => now()]);
            }
            // A removed device gets no more notifications: its notification subscription goes with it.
            if (Schema::hasTable('web_push_subscriptions') && Schema::hasColumn('web_push_subscriptions', 'device_pairing_id')) {
                DB::table('web_push_subscriptions')->where('device_pairing_id', $row->id)->delete();
            }
        });

        return true;
    }
}
