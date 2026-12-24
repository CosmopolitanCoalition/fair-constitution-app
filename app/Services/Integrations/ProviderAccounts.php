<?php

namespace App\Services\Integrations;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane many-accounts (W-0606): several accounts of one service for one person.
 *
 * An account is one row of user_integrations. Its key is "service" for the first account and
 * "service.slot" for each further one (Integrations::base gives the service). The name the person
 * gives is the "_label" value of the row's settings. Copied mail carries the key in
 * mail_messages.account. Copied events and contacts carry it in external_source. This class gives
 * the names for the lists, adds an account under a free key, and removes or detaches the items of
 * one account. Every query is bounded by the person's id and a row limit.
 */
class ProviderAccounts
{
    /** How many accounts of one service a person may hold. */
    public const PER_SERVICE = 12;

    /** How many connected services a person may hold in all (the same limit the service page uses). */
    private const PER_PERSON = 80;

    private const CHUNK = 500;

    /** How many chunks one call may work through. A larger account takes more than one call. */
    private const CHUNKS_PER_CALL = 40;

    /**
     * The person's accounts by key, with the name to show in a list.
     *
     * @return array<string, array{key: string, service: string, service_name: string, name: ?string, shown: string, copies: bool}>
     */
    public function names(string $userId): array
    {
        $out = [];
        foreach ($this->rows($userId) as $row) {
            $key = (string) $row->provider;
            $provider = Integrations::provider($key);
            if (! $provider) {
                continue;
            }
            $label = self::label($row);
            $out[$key] = [
                'key' => $key, 'service' => (string) $provider['id'], 'service_name' => (string) $provider['name'], 'name' => $label,
                'shown' => $label !== null ? $label.' · '.$provider['name'] : (string) $provider['name'],
                'copies' => in_array($provider['id'], AccountSync::PROVIDERS, true),
            ];
        }

        return $out;
    }

    /** The name of the calendar that holds the events copied from one account. */
    public function calendarName(string $userId, string $key): string
    {
        $row = DB::table('user_integrations')->where('user_id', $userId)->where('provider', $key)->first(['provider', 'config']);
        $label = $row ? self::label($row) : null;

        return mb_substr($label ?? ucfirst($key), 0, 80);
    }

    /**
     * Add one more account of a service under a free key. The service settings (the app id and the
     * stored secret) are copied from an account the person already has, so the person only signs in.
     *
     * @return array{ok: bool, key?: string, message?: string}
     */
    public function add(string $userId, string $service, string $name, ?string $copyFrom = null): array
    {
        $provider = Integrations::provider($service);
        if (! $provider || $provider['id'] !== $service) {
            return ['ok' => false, 'message' => __('That service is not known.')];
        }
        $name = trim($name);
        if ($name === '') {
            return ['ok' => false, 'message' => __('Give the account a name.')];
        }
        $rows = $this->rows($userId);
        if (count($rows) >= self::PER_PERSON) {
            return ['ok' => false, 'message' => __('Too many connected services.')];
        }
        $mine = array_values(array_filter($rows, fn ($r) => Integrations::base((string) $r->provider) === $service));
        if (count($mine) >= self::PER_SERVICE) {
            return ['ok' => false, 'message' => __('You have the largest number of accounts of this service.')];
        }
        foreach ($mine as $r) {
            if (mb_strtolower((string) self::label($r)) === mb_strtolower($name)) {
                return ['ok' => false, 'message' => __('You already have an account with that name. Use a different name.')];
            }
        }
        $key = $this->freeKey($userId, $service, $name, array_map(fn ($r) => (string) $r->provider, $mine));
        if ($key === null) {
            return ['ok' => false, 'message' => __('Use a different name.')];
        }
        // The settings to copy: the named account when it is the person's and of this service, else the first one.
        $source = null;
        foreach ($mine as $r) {
            if ($source === null || (string) $r->provider === $copyFrom) {
                $source = $r;
            }
            if ((string) $r->provider === $copyFrom) {
                break;
            }
        }
        $config = [];
        // A thing the person chooses by name (the Page) belongs to the other account. A copy would send posts of the new account there.
        $chosen = array_column(ConnectGuides::find($service)['choose'] ?? [], 'field');
        foreach ($source ? (json_decode((string) $source->config, true) ?: []) : [] as $k => $v) {
            // Keys the node set itself start with "_": the stored sign-in of the other account and its name. They are not copied.
            if (! str_starts_with((string) $k, '_') && ! in_array($k, $chosen, true)) {
                $config[$k] = $v;
            }
        }
        $config['_label'] = mb_substr($name, 0, 60);
        DB::table('user_integrations')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $userId, 'provider' => $key, 'enabled' => true, 'config' => json_encode($config),
            'secret_id' => $source->secret_id ?? null, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['ok' => true, 'key' => $key];
    }

    /**
     * Remove what was copied from one account, or hand it to the person as their own items.
     *
     * Remove: the account's mail, events and contacts are deleted. A contact that carries the
     * person's own notes or follow-ups is kept as the person's own contact. Keep: events and
     * contacts lose the mark of the account and stay. Mail stays under the account's key.
     * Items of other accounts are never matched: every query names this person and this key.
     *
     * @return array{done: bool, mail: int, events: int, contacts: int, kept: int}
     */
    public function removeItems(string $userId, string $key, bool $keep = false): array
    {
        $out = ['done' => true, 'mail' => 0, 'events' => 0, 'contacts' => 0, 'kept' => 0];
        if ($key === '' || ! Schema::hasTable('mail_messages')) {
            return $out;
        }
        $left = self::CHUNKS_PER_CALL;

        while (! $keep && $left-- > 0) {
            $ids = DB::table('mail_messages')->where('user_id', $userId)->where('account', $key)->limit(self::CHUNK)->pluck('id')->all();
            if ($ids === []) {
                break;
            }
            $out['mail'] += DB::table('mail_messages')->where('user_id', $userId)->whereIn('id', $ids)->delete();
        }

        while ($left-- > 0) {
            $ids = DB::table('personal_events')->where('user_id', $userId)->where('external_source', $key)->limit(self::CHUNK)->pluck('id')->all();
            if ($ids === []) {
                break;
            }
            $q = DB::table('personal_events')->where('user_id', $userId)->whereIn('id', $ids);
            if ($keep) {
                $out['kept'] += $q->update(['external_source' => null, 'external_id' => null, 'updated_at' => now()]);
            } else {
                $out['events'] += $q->delete();
                $this->forgetLinks('event', $ids);
            }
        }

        while ($left-- > 0) {
            $ids = DB::table('crm_contacts')->where('user_id', $userId)->where('external_source', $key)->limit(self::CHUNK)->pluck('id')->all();
            if ($ids === []) {
                break;
            }
            // A contact with the person's own notes or follow-ups is the person's work. It is kept without the mark of the account.
            $own = $keep ? $ids : array_values(array_unique(array_merge(
                DB::table('crm_notes')->whereIn('contact_id', $ids)->distinct()->pluck('contact_id')->all(),
                DB::table('crm_followups')->whereIn('contact_id', $ids)->distinct()->pluck('contact_id')->all(),
            )));
            if ($own !== []) {
                $out['kept'] += DB::table('crm_contacts')->where('user_id', $userId)->whereIn('id', $own)->update(['external_source' => null, 'external_id' => null, 'updated_at' => now()]);
            }
            $gone = array_values(array_diff($ids, $own));
            if ($gone !== []) {
                $out['contacts'] += DB::table('crm_contacts')->where('user_id', $userId)->whereIn('id', $gone)->delete();
                $this->forgetLinks('contact', $gone);
            }
        }

        $out['done'] = ! $this->hasItems($userId, $key, $keep);
        if ($out['done']) {
            // The calendar that held the account's events. It stays as the person's own when it still holds events.
            // Its source becomes "kept". The source "native" names the one calendar that new events go to by default.
            foreach (DB::table('personal_calendars')->where('user_id', $userId)->where('source', $key)->limit(20)->pluck('id') as $calendarId) {
                $used = $keep || DB::table('personal_events')->where('calendar_id', $calendarId)->exists();
                if ($used) {
                    DB::table('personal_calendars')->where('id', $calendarId)->update(['source' => 'kept', 'updated_at' => now()]);
                } else {
                    DB::table('personal_calendars')->where('id', $calendarId)->delete();
                    $this->forgetLinks('calendar', [(string) $calendarId]);
                }
            }
        }
        // One feed row per kind: the person's open screens load their lists again.
        $feed = app(\App\Services\Personal\ChangeFeed::class);
        if ($out['events'] > 0 || $out['kept'] > 0) {
            $feed->record($userId, 'event', null, 'synced');
        }
        if ($out['contacts'] > 0 || $out['kept'] > 0) {
            $feed->record($userId, 'contact', null, 'synced');
        }

        return $out;
    }

    /**
     * Rows in other tables that name removed items by id and have no foreign key: the "who can see
     * this" rows, and the contact link of an outside thread. One bounded statement per table.
     *
     * @param  list<string>  $ids
     */
    private function forgetLinks(string $kind, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        if (Schema::hasTable('item_audiences')) {
            DB::table('item_audiences')->where('kind', $kind)->whereIn('item_id', $ids)->delete();
        }
        if ($kind === 'contact' && Schema::hasTable('outside_threads')) {
            DB::table('outside_threads')->whereIn('contact_id', $ids)->update(['contact_id' => null, 'updated_at' => now()]);
        }
    }

    /** True while rows of this account are left to remove or hand over. */
    private function hasItems(string $userId, string $key, bool $keep): bool
    {
        return (! $keep && DB::table('mail_messages')->where('user_id', $userId)->where('account', $key)->exists())
            || DB::table('personal_events')->where('user_id', $userId)->where('external_source', $key)->exists()
            || DB::table('crm_contacts')->where('user_id', $userId)->where('external_source', $key)->exists();
    }

    /**
     * A key no account of the person uses and no kept mail is filed under. The first account of a
     * service takes the service's own key. A further one takes "service.slot", the slot made from
     * the name, with a number when that slot is taken.
     *
     * @param  list<string>  $taken
     */
    private function freeKey(string $userId, string $service, string $name, array $taken): ?string
    {
        // Integrations::validKey allows 24 characters in all and a slot of 1 to 8 letters and digits.
        $room = min(8, 24 - strlen($service) - 1);
        if ($room < 1) {
            return null;
        }
        $slug = substr((string) preg_replace('/[^a-z0-9]/', '', strtolower(Str::ascii($name))), 0, $room) ?: 'a';
        $candidates = [$service, $service.'.'.$slug];
        for ($n = 2; $n <= 99; $n++) {
            $candidates[] = $service.'.'.substr($slug, 0, max(0, $room - strlen((string) $n))).$n;
        }
        $hasMail = Schema::hasTable('mail_messages');
        foreach ($candidates as $key) {
            if (in_array($key, $taken, true) || ! Integrations::validKey($key)) {
                continue;
            }
            if ($hasMail && DB::table('mail_messages')->where('user_id', $userId)->where('account', $key)->exists()) {
                continue;
            }

            return $key;
        }

        return null;
    }

    /** The person's connected services. One bounded read by the person's id. */
    private function rows(string $userId): array
    {
        return DB::table('user_integrations')->where('user_id', $userId)->orderBy('created_at')->limit(self::PER_PERSON + 1)->get(['provider', 'config', 'secret_id'])->all();
    }

    /** The name the person gave an account, or null when it has none. */
    private static function label(object $row): ?string
    {
        $label = trim((string) ((json_decode((string) $row->config, true) ?: [])['_label'] ?? ''));

        return $label === '' ? null : $label;
    }
}
