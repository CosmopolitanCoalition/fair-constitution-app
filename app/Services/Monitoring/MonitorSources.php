<?php

namespace App\Services\Monitoring;

use App\Services\Household\Households;
use App\Services\Integrations\Integrations;
use App\Services\Organizations\OrgAssets;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane monitoring (W-0724, W-0739): the Zabbix, UniFi and SNMP connections the node watches, and who they belong to.
 *
 * A source is made from a connection in user_integrations the first time the node reads it. The
 * person who made the connection is its keeper: only the keeper changes its settings. The tasks and
 * signals go to the owner of the source: the organization or household that owns the stored key,
 * else the first household of the keeper, else the keeper alone. The keeper can change the owner
 * to a household or organization they belong to.
 *
 * Who sees a source: the keeper, and the members of the household or organization that owns it,
 * at the moment of the read. Everyone else is told it does not exist.
 */
class MonitorSources
{
    public const KINDS = ['zabbix', 'unifi', 'snmp'];

    public const OWNER_TYPES = ['person', 'household', 'organization'];

    private static ?bool $ready = null;

    /** True when the monitoring tables exist. */
    public static function ready(): bool
    {
        return (self::$ready ?? false) ?: (self::$ready = Schema::hasTable('monitor_sources') && Schema::hasTable('monitor_problems')
            && Schema::hasTable('monitor_devices') && Schema::hasTable('monitor_clients'));
    }

    /** Forgets what was read about the tables. Tests that build the tables call this. */
    public static function reset(): void
    {
        self::$ready = null;
    }

    /** The monitoring kind of a connection key, or null when it is not one. */
    public static function kindOf(string $provider): ?string
    {
        $base = Integrations::base($provider);

        return in_array($base, self::KINDS, true) ? $base : null;
    }

    /**
     * Makes a source row for each monitoring connection of one person that has none yet.
     * Reads only that person's own connections.
     */
    public function ensureFor(string $userId): void
    {
        if (! self::ready() || ! Schema::hasTable('user_integrations')) {
            return;
        }
        $rows = DB::table('user_integrations')->where('user_id', $userId)->limit(100)->get(['user_id', 'provider', 'secret_id']);
        foreach ($rows as $row) {
            if (self::kindOf((string) $row->provider) !== null) {
                $this->ensure($row);
            }
        }
    }

    /** The source of one connection row, made on first use. */
    public function ensure(object $integration): object
    {
        $userId = (string) $integration->user_id;
        $provider = (string) $integration->provider;
        $found = DB::table('monitor_sources')->where('user_id', $userId)->where('provider', $provider)->first();
        if ($found) {
            return $found;
        }
        [$type, $id] = $this->defaultOwner($userId, $integration->secret_id ?? null);
        DB::table('monitor_sources')->insertOrIgnore([
            'id' => (string) Str::uuid(), 'user_id' => $userId, 'provider' => $provider, 'kind' => (string) self::kindOf($provider),
            'owner_type' => $type, 'owner_id' => $id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('monitor_sources')->where('user_id', $userId)->where('provider', $provider)->first();
    }

    /**
     * The owner a new source starts with.
     *
     * @return array{0: string, 1: string}
     */
    private function defaultOwner(string $userId, ?string $secretId): array
    {
        if ($secretId && Schema::hasColumn('user_secrets', 'owner_type')) {
            $secret = DB::table('user_secrets')->where('id', $secretId)->first(['owner_type', 'owner_id']);
            if ($secret && in_array($secret->owner_type, ['household', 'organization'], true) && Str::isUuid((string) $secret->owner_id)) {
                return [(string) $secret->owner_type, (string) $secret->owner_id];
            }
        }
        if (Schema::hasTable('household_members')) {
            $household = app(Households::class)->ids($userId, true)[0] ?? null;
            if ($household !== null) {
                return ['household', $household];
            }
        }

        return ['person', $userId];
    }

    /** Is this person the keeper of the source? Only the keeper changes it. */
    public function keeps(string $userId, object $source): bool
    {
        return (string) $source->user_id === $userId;
    }

    /** Does this person see the source right now? */
    public function sees(string $userId, object $source): bool
    {
        if ($this->keeps($userId, $source)) {
            return true;
        }

        return $this->belongsTo($userId, (string) $source->owner_type, (string) $source->owner_id);
    }

    /** Does this person belong to the owner right now? */
    public function belongsTo(string $userId, string $type, string $id): bool
    {
        return match ($type) {
            'person' => $id === $userId,
            'household' => Schema::hasTable('household_members') && app(Households::class)->membership($userId, $id) !== null,
            'organization' => app(OrgAssets::class)->sees($userId, $id),
            default => false,
        };
    }

    /**
     * The sources this person sees: their own, and those owned by their households and organizations.
     *
     * @return list<object>
     */
    public function visibleTo(string $userId): array
    {
        if (! self::ready()) {
            return [];
        }
        $this->ensureFor($userId);
        $owners = [['person', $userId]];
        if (Schema::hasTable('household_members')) {
            foreach (app(Households::class)->ids($userId) as $h) {
                $owners[] = ['household', $h];
            }
        }
        foreach (app(OrgAssets::class)->orgsOf($userId) as $o) {
            $owners[] = ['organization', $o];
        }

        return DB::table('monitor_sources')
            ->where(function ($q) use ($userId, $owners) {
                $q->where('user_id', $userId);
                foreach ($owners as [$type, $id]) {
                    $q->orWhere(fn ($w) => $w->where('owner_type', $type)->where('owner_id', $id));
                }
            })
            ->orderBy('kind')->orderBy('provider')->limit(50)->get()->all();
    }

    /** The source a person may see, or null. Null is answered as "not found". */
    public function find(string $userId, string $sourceId): ?object
    {
        if (! self::ready() || ! Str::isUuid($sourceId)) {
            return null;
        }
        $source = DB::table('monitor_sources')->where('id', $sourceId)->first();

        return $source && $this->sees($userId, $source) ? $source : null;
    }

    /**
     * The priority table of a source: the owner's choices over the defaults of its kind.
     *
     * @return array<string, int>
     */
    public static function priorities(object $source): array
    {
        $defaults = (array) config('monitoring.priorities.'.$source->kind, []);
        $saved = json_decode((string) ($source->priorities ?? ''), true);
        $out = [];
        foreach ($defaults as $key => $value) {
            $v = is_array($saved) && isset($saved[$key]) ? (int) $saved[$key] : (int) $value;
            $out[(string) $key] = max(0, min(3, $v));
        }

        return $out;
    }

    /** The keeper saves a new priority table. Unknown rows are left out. Returns null or a plain sentence. */
    public function savePriorities(string $userId, object $source, array $given): ?string
    {
        if (! $this->keeps($userId, $source)) {
            return __('Only the person who made this connection changes it.');
        }
        $table = [];
        foreach (array_keys(self::priorities($source)) as $key) {
            if (isset($given[$key]) && is_numeric($given[$key])) {
                $table[$key] = max(0, min(3, (int) $given[$key]));
            }
        }
        DB::table('monitor_sources')->where('id', $source->id)->update(['priorities' => json_encode($table), 'updated_at' => now()]);

        return null;
    }

    /** The keeper gives the source to a household or organization they belong to, or back to themselves. */
    public function setOwner(string $userId, object $source, string $type, ?string $id): ?string
    {
        if (! $this->keeps($userId, $source)) {
            return __('Only the person who made this connection changes it.');
        }
        $id = $type === 'person' ? $userId : (string) $id;
        if (! in_array($type, self::OWNER_TYPES, true) || ! Str::isUuid($id) || ! $this->belongsTo($userId, $type, $id)) {
            return __('You can only pick yourself, or a household or organization you belong to.');
        }
        DB::table('monitor_sources')->where('id', $source->id)->update(['owner_type' => $type, 'owner_id' => $id, 'updated_at' => now()]);

        return null;
    }

    /** The keeper names the networks where an unknown client raises a signal. */
    public function saveNetworks(string $userId, object $source, array $names): ?string
    {
        if (! $this->keeps($userId, $source)) {
            return __('Only the person who made this connection changes it.');
        }
        $clean = array_values(array_unique(array_filter(array_map(fn ($n) => mb_substr(trim((string) $n), 0, 80), $names), fn ($n) => $n !== '')));
        DB::table('monitor_sources')->where('id', $source->id)->update(['protected_networks' => json_encode(array_slice($clean, 0, 20)), 'updated_at' => now()]);

        return null;
    }

    /** @return list<string> */
    public static function networks(object $source): array
    {
        $list = json_decode((string) ($source->protected_networks ?? ''), true);

        return is_array($list) ? array_values(array_map('strval', $list)) : [];
    }

    /**
     * The keeper makes a new secret for the inbound push address. Only its hash is kept. The secret
     * is returned to the keeper this once.
     */
    public function makePushSecret(string $userId, object $source): ?string
    {
        if (! $this->keeps($userId, $source) || $source->kind !== 'zabbix') {
            return null;
        }
        $secret = Str::random(48);
        DB::table('monitor_sources')->where('id', $source->id)->update(['push_hash' => hash('sha256', $secret), 'push_hint' => substr($secret, -4), 'updated_at' => now()]);

        return $secret;
    }

    /** The keeper turns the inbound push address off. */
    public function dropPushSecret(string $userId, object $source): bool
    {
        if (! $this->keeps($userId, $source)) {
            return false;
        }
        DB::table('monitor_sources')->where('id', $source->id)->update(['push_hash' => null, 'push_hint' => null, 'updated_at' => now()]);

        return true;
    }

    /** Does the given secret open the push address of this source? A source with no secret opens to nobody. */
    public static function pushAllowed(object $source, string $given): bool
    {
        return $source->push_hash !== null && $given !== '' && hash_equals((string) $source->push_hash, hash('sha256', $given));
    }
}
