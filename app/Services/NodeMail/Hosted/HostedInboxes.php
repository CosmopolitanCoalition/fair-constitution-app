<?php

namespace App\Services\NodeMail\Hosted;

use App\Models\User;
use App\Services\Credentials\PersonalSecrets;
use App\Services\Node\ReachDocument;
use App\Services\NodeMail\NodeMailDomains;
use App\Services\NodeMail\NodeMailInbox;
use App\Support\AddressText;
use App\Support\CredentialVault;
use App\Support\RealPeople;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0508: hosted inboxes on the side of the person.
 *
 * A county, a state, a country, a planet or the mesh root can offer an inbox to the people below
 * it (HostedInboxHost). This class reads the offers of the linked boxes above this box and keeps
 * them here. Each person accepts or declines each offer. Nothing is opened before a yes.
 *
 * After a yes this box collects the mail of the hosted address, opens it with the key of the
 * person and puts it in the inbox of that person. The host then removes its sealed copy.
 */
class HostedInboxes
{
    public const PROVIDER = 'hosted_inbox';

    /** The most rounds of one collect. The next run takes the rest. */
    private const MAX_ROUNDS = 10;

    public function __construct(
        private readonly ReachDocument $reach,
        private readonly NodeMailDomains $domains,
        private readonly HostedInboxHost $host,
        private readonly HostedWire $wire,
        private readonly NodeMailInbox $inbox,
    ) {}

    public function ready(): bool
    {
        return $this->host->ready() && Schema::hasTable('hosted_inbox_choices') && Schema::hasTable('addresses') && Schema::hasTable('user_secrets');
    }

    /** Reads the offers of the linked boxes above. Returns how many of them answered. */
    public function refresh(): int
    {
        $mine = $this->reach->treeName();
        if (! $this->ready() || $mine === null) {
            return 0;
        }
        $roots = $this->domains->roots();
        $above = $this->wire->above($mine, $roots);
        // An offer that came over a link that is gone is gone too.
        DB::table('hosted_inbox_offers')->when($above !== [], fn ($q) => $q->whereNotIn('via_server_id', array_keys($above)))->delete();
        $answered = 0;
        $taken = [];
        foreach (array_slice($above, 0, 20, true) as $server => $at) {
            $answer = $this->wire->tell($server, ['type' => 'offers']);
            if ($answer === null || $answer[0] !== 200) {
                continue; // The offers read before stay until the box answers.
            }
            $answered++;
            $seen = [];
            foreach (array_slice(is_array($answer[1]['offers'] ?? null) ? $answer[1]['offers'] : [], 0, 24) as $offer) {
                $place = is_array($offer) && is_string($offer['place'] ?? null) ? AddressText::chain($offer['place']) : null;
                // A box offers for its own place or passes on the offer of a place above it.
                if ($place === null || ($place !== $at && HostedAddress::between($at, $place, $roots) === null) || isset($taken[$place])) {
                    continue;
                }
                $taken[$place] = true;
                $seen[] = $place;
                $values = ['name' => mb_substr(is_string($offer['name'] ?? null) ? $offer['name'] : $place, 0, 200),
                    'domain' => AddressText::chain(is_string($offer['domain'] ?? null) ? $offer['domain'] : null) ?? $place,
                    'via_server_id' => $server, 'keep_days' => max(0, min(3650, (int) ($offer['keep_days'] ?? 0))),
                    'quota_mb' => max(0, min(1048576, (int) ($offer['quota_mb'] ?? 0))), 'seen_at' => now(), 'updated_at' => now()];
                if (DB::table('hosted_inbox_offers')->where('place', $place)->update($values) === 0) {
                    DB::table('hosted_inbox_offers')->insert($values + ['id' => (string) Str::uuid(), 'place' => $place, 'created_at' => now()]);
                }
            }
            DB::table('hosted_inbox_offers')->where('via_server_id', $server)->when($seen !== [], fn ($q) => $q->whereNotIn('place', $seen))->delete();
        }

        return $answered;
    }

    /**
     * The offers for one person, and what the person decided on each.
     *
     * @return list<array<string, mixed>>
     */
    public function view(User $user): array
    {
        if (! $this->ready()) {
            return [];
        }
        $choices = DB::table('hosted_inbox_choices')->where('user_id', $user->id)->orderBy('created_at')->limit(200)->get()->keyBy(fn ($c) => $c->address_id.'|'.$c->place);
        $out = [];
        foreach ($this->offered($user) as $key => $o) {
            $out[$key] = ['key' => $key, 'place' => $o['place'], 'name' => $o['name'], 'address' => $o['address'], 'mail' => self::mail($o['address'], $o['domain']),
                'keep_days' => $o['keep_days'], 'quota_mb' => $o['quota_mb'], 'here' => $o['via'] === null, 'status' => 'offered', 'offered' => true, 'note' => null];
        }
        foreach ($choices as $key => $c) {
            if (! isset($out[$key]) && ! in_array($c->status, ['waiting', 'accepted', 'ending'], true)) {
                continue; // The offer is gone and nothing is open.
            }
            $out[$key] ??= ['key' => $key, 'place' => (string) $c->place, 'name' => (string) $c->host_name, 'address' => (string) $c->address,
                'mail' => self::mail((string) $c->address, (string) $c->domain), 'keep_days' => null, 'quota_mb' => null, 'here' => $c->via_server_id === null, 'offered' => false];
            $out[$key]['status'] = (string) $c->status;
            $out[$key]['note'] = $c->note;
        }

        return array_values($out);
    }

    /** The person says yes to one offer. Null when the inbox is open or the request waits for the host. */
    public function accept(User $user, string $key): ?string
    {
        if (! $this->ready()) {
            return __('This box is not ready for hosted inboxes yet.');
        }
        $offer = $this->offered($user)[$key] ?? null;
        if ($offer === null) {
            return __('That offer is not open any more.');
        }
        $row = $this->choice($user, $offer);
        if ($row !== null && $row->status === 'accepted') {
            return null;
        }
        if ($row !== null && $row->status === 'ending') {
            return __('The host has not confirmed the end of the last inbox yet. Try again later.');
        }
        if ($row === null || $row->status !== 'waiting') {
            $values = ['host_name' => $offer['name'], 'domain' => $offer['domain'], 'via_server_id' => $offer['via'], 'local' => $offer['local'], 'home' => $offer['home'],
                'address' => $offer['address'], 'status' => 'waiting', 'wire_id' => (string) Str::uuid(), 'secret_id' => null, 'note' => null, 'checked_at' => null];
            if ($offer['via'] !== null) {
                $pair = HostedWire::newKey();
                $values['secret_id'] = PersonalSecrets::keep((string) $user->id, __('Hosted inbox: :address', ['address' => $offer['address']]), self::PROVIDER, $pair['secret']);
                // The vault keeps the last characters of a secret as a reminder. No part of a key is kept in the open.
                DB::table('user_secrets')->where('id', $values['secret_id'])->update(['hint' => '']);
            }
            $this->write($user, $offer, $values);
            $row = $this->choice($user, $offer);
        }

        return $this->ask($row);
    }

    /** The person says no to one offer. An open inbox is ended with end(). */
    public function decline(User $user, string $key): ?string
    {
        $offer = $this->ready() ? ($this->offered($user)[$key] ?? null) : null;
        if ($offer === null) {
            return __('That offer is not open any more.');
        }
        $row = $this->choice($user, $offer);
        if ($row !== null && in_array($row->status, ['waiting', 'accepted', 'ending'], true)) {
            return $this->end($user, $key);
        }
        $this->write($user, $offer, ['host_name' => $offer['name'], 'domain' => $offer['domain'], 'via_server_id' => $offer['via'], 'local' => $offer['local'],
            'home' => $offer['home'], 'address' => $offer['address'], 'status' => 'declined', 'note' => null]);

        return null;
    }

    /** The person ends an open inbox. The mail that waits at the host is collected first. */
    public function end(User $user, string $key): ?string
    {
        [$address, $place] = array_pad(explode('|', $key, 2), 2, '');
        $row = $this->ready() && Str::isUuid($address)
            ? DB::table('hosted_inbox_choices')->where('user_id', $user->id)->where('address_id', $address)->where('place', $place)->whereIn('status', ['waiting', 'accepted', 'ending'])->first() : null;
        if ($row === null) {
            return __('That inbox is not open.');
        }
        $this->finish($row);

        return null;
    }

    /**
     * One bounded run: collects mail, asks again where a host did not answer, and tells the hosts
     * about ended inboxes. Returns how many messages were stored.
     */
    public function run(?int $batch = null): int
    {
        if (! $this->ready()) {
            return 0;
        }
        $batch = max(1, min(1000, $batch ?? (int) config('nodemail.hosted.batch', 100)));
        $every = max(1, (int) config('nodemail.hosted.collect_minutes', 5));
        $stored = 0;
        $due = DB::table('hosted_inbox_choices')->whereIn('status', ['waiting', 'accepted', 'ending'])
            ->where(fn ($q) => $q->whereNull('checked_at')->orWhere('checked_at', '<=', now()->subMinutes($every)))
            ->orderByRaw('checked_at is not null')->orderBy('checked_at')->limit($batch)->get();
        foreach ($due as $row) {
            DB::table('hosted_inbox_choices')->where('id', $row->id)->update(['checked_at' => now()]);
            // The name may have moved to another person, or the account may be closed. The inbox ends then.
            $holds = DB::table('addresses')->where('id', $row->address_id)->where('owner_type', 'user')->where('owner_id', $row->user_id)->exists()
                && RealPeople::query()->where('id', $row->user_id)->exists();
            if ($row->status === 'ending' || ! $holds) {
                $this->finish($row);
            } elseif ($row->status === 'waiting') {
                $this->ask($row);
            } elseif ($row->via_server_id !== null) {
                $stored += $this->collect($row);
            } elseif (! DB::table('hosted_inboxes')->where('wire_id', $row->wire_id)->where('status', 'active')->exists()) {
                $this->closed($row, 'host_ended');
            }
        }

        return $stored;
    }

    // ── Steps ────────────────────────────────────────────────────────────────────────────────

    /** Sends the yes of the person to the host. */
    private function ask(object $row): ?string
    {
        if ($row->via_server_id === null) {
            $chain = (string) HostedAddress::between((string) $row->home, (string) $row->place, $this->domains->roots());
            $state = $this->host->offer() === null ? 'not_offered'
                : $this->host->open((string) $row->local, $chain, (string) $row->home, (string) $row->wire_id, (string) $row->user_id, null, null);
        } else {
            $answer = $this->say($row, 'accept', ['local' => $row->local, 'home' => $row->home]);
            $state = (string) ($answer[1]['state'] ?? 'unreachable');
        }
        if ($state === 'active') {
            DB::table('hosted_inbox_choices')->where('id', $row->id)->update(['status' => 'accepted', 'note' => null, 'checked_at' => null, 'updated_at' => now()]);

            return null;
        }
        if (in_array($state, ['unreachable', 'not_ready', 'clock'], true)) {
            DB::table('hosted_inbox_choices')->where('id', $row->id)->update(['note' => $state, 'updated_at' => now()]);

            return null; // The answer is kept as waiting, and the next run asks again.
        }
        $this->closed($row, 'refused');

        return match ($state) {
            'taken' => __('That address is in use at the host.'),
            'full' => __('The host has no room for more inboxes.'),
            'not_offered' => __('The host does not offer inboxes any more.'),
            default => __('The host did not take the request.'),
        };
    }

    /** Collects, opens and stores the mail of one inbox. The host removes a message after it is stored here. */
    private function collect(object $row): int
    {
        $secret = $this->secret($row);
        if ($secret === null) {
            return 0;
        }
        $stored = 0;
        for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
            $answer = $this->say($row, 'collect');
            $state = (string) ($answer[1]['state'] ?? '');
            if ($state === 'ended') {
                $this->closed($row, 'host_ended');

                return $stored;
            }
            if ($state !== 'ok') {
                return $stored;
            }
            $done = [];
            foreach ((array) ($answer[1]['mail'] ?? []) as $item) {
                $id = is_array($item) && is_string($item['id'] ?? null) ? $item['id'] : '';
                $sealed = is_string($item['sealed'] ?? null) ? base64_decode($item['sealed'], true) : false;
                $text = $sealed === false ? null : HostedWire::openWith($secret, $sealed);
                // The first line names the sender. The message follows as it came.
                [$head, $raw] = array_pad(explode("\n", (string) $text, 2), 2, '');
                $head = json_decode($head, true);
                if (! Str::isUuid($id)) {
                    continue;
                }
                // A message that does not open with this key never opens. It is removed at the host too.
                if (is_array($head) && $raw !== '') {
                    $stored += count($this->inbox->store($raw, (string) ($head['from'] ?? ''), (string) $row->address, [(string) $row->user_id]));
                }
                $done[] = $id;
            }
            if ($done === [] || $this->say($row, 'ack', ['ids' => $done]) === null || empty($answer[1]['more'])) {
                return $stored;
            }
        }

        return $stored;
    }

    private function finish(object $row): void
    {
        if ($row->via_server_id === null) {
            $inbox = DB::table('hosted_inboxes')->where('wire_id', $row->wire_id)->where('user_id', $row->user_id)->first();
            if ($inbox !== null) {
                $this->host->finish($inbox);
            }
            $this->closed($row, null);

            return;
        }
        if ($row->status === 'accepted') {
            $this->collect($row);
        }
        if (DB::table('hosted_inbox_choices')->where('id', $row->id)->value('status') === 'ended') {
            return;
        }
        $answer = $this->say($row, 'end');
        // A host that holds no link and no inbox any more has nothing to end.
        if (in_array($answer[1]['state'] ?? null, ['ended', 'no_link', 'refused'], true) || ! $this->wire->linked((string) $row->via_server_id)) {
            $this->closed($row, null);
        } else {
            DB::table('hosted_inbox_choices')->where('id', $row->id)->update(['status' => 'ending', 'updated_at' => now()]);
        }
    }

    /** The inbox is over. Its key is not needed any more. */
    private function closed(object $row, ?string $note): void
    {
        DB::table('hosted_inbox_choices')->where('id', $row->id)->update(['status' => 'ended', 'note' => $note, 'secret_id' => null, 'updated_at' => now()]);
        if ($row->secret_id) {
            DB::table('user_secrets')->where('id', $row->secret_id)->where('provider', self::PROVIDER)->delete();
        }
    }

    /** One signed request about an inbox. Null when the host did not answer. */
    private function say(object $row, string $type, array $more = []): ?array
    {
        $secret = $this->secret($row);
        if ($secret === null) {
            return null;
        }
        $text = (string) json_encode($more + ['type' => $type, 'place' => $row->place, 'inbox' => $row->wire_id, 'at' => now()->timestamp,
            'key' => base64_encode(sodium_crypto_sign_publickey_from_secretkey((string) base64_decode($secret, true)))]);

        return $this->wire->tell((string) $row->via_server_id, ['type' => $type, 'place' => $row->place, 'text' => $text, 'signature' => HostedWire::sign($text, $secret)]);
    }

    private function secret(object $row): ?string
    {
        $stored = $row->secret_id ? DB::table('user_secrets')->where('id', $row->secret_id)->where('provider', self::PROVIDER)->first() : null;

        return $stored === null ? null : CredentialVault::open($stored);
    }

    /**
     * Each offer that fits an address of the person, by "address id|place".
     *
     * @return array<string, array<string, mixed>>
     */
    private function offered(User $user): array
    {
        $offers = [];
        $own = $this->host->offer();
        if ($own !== null) {
            $offers[] = $own + ['via' => null];
        }
        foreach (DB::table('hosted_inbox_offers')->orderByDesc(DB::raw('length(place)'))->limit(24)->get() as $o) {
            $offers[] = ['place' => (string) $o->place, 'name' => (string) $o->name, 'domain' => (string) $o->domain,
                'keep_days' => (int) $o->keep_days, 'quota_mb' => (int) $o->quota_mb, 'via' => (string) $o->via_server_id];
        }
        $out = [];
        $roots = $this->domains->roots();
        $names = $offers === [] ? [] : DB::table('addresses')->where('owner_type', 'user')->where('owner_id', $user->id)->where('sub', '')
            ->where('zone_kind', '!=', 'domain')->orderBy('created_at')->limit(20)->get(['id', 'local', 'zone']);
        foreach ($names as $name) {
            foreach ($offers as $offer) {
                $chain = HostedAddress::between((string) $name->zone, $offer['place'], $roots);
                $address = $chain === null ? null : HostedAddress::text((string) $name->local, $chain, $offer['place']);
                if ($address !== null) {
                    $out[$name->id.'|'.$offer['place']] = $offer + ['address_id' => (string) $name->id, 'local' => (string) $name->local, 'home' => (string) $name->zone, 'address' => $address];
                }
            }
        }

        return $out;
    }

    private function choice(User $user, array $offer): ?object
    {
        return DB::table('hosted_inbox_choices')->where('user_id', $user->id)->where('address_id', $offer['address_id'])->where('place', $offer['place'])->first();
    }

    private function write(User $user, array $offer, array $values): void
    {
        $key = ['user_id' => (string) $user->id, 'address_id' => $offer['address_id'], 'place' => $offer['place']];
        $values += ['updated_at' => now()];
        if (DB::table('hosted_inbox_choices')->where($key)->update($values) === 0) {
            DB::table('hosted_inbox_choices')->insert($key + $values + ['id' => (string) Str::uuid(), 'created_at' => now()]);
        }
    }

    /** The address with the full mail domain of the host, as a sender outside the mesh writes it. */
    private static function mail(string $address, string $domain): string
    {
        return substr($address, 0, (int) strrpos($address, '@') + 1).$domain;
    }
}
