<?php

namespace App\Services\NodeMail\Hosted;

use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Node\ReachDocument;
use App\Services\NodeMail\NodeMailDomains;
use App\Services\NodeMail\NodeMailInbox;
use App\Support\AddressText;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * W-0508: this box as the host of inboxes for the people below its place.
 *
 * The operator switches one standing offer on. A linked box below this place reads the offer. A
 * person there accepts it, and this box then takes mail for the hosted address of that person.
 * A box in between passes the requests on, so a state reaches a person whose box is linked with
 * the county only.
 *
 * The box of the person makes a key pair. This box keeps the public half. Each message is sealed
 * to that key when it arrives, so this box and the boxes in between cannot read the mail that
 * waits here. Each request about an inbox carries a signature of the same key.
 *
 * A box may speak only for names at or below its own place in the tree. That place comes from its
 * signed reach document.
 */
class HostedInboxHost
{
    public const WIRE_PATH = '/api/federation/hosted-inbox';

    /** The most boxes a request passes through. A place has at most this many labels. */
    private const MAX_HOPS = AddressText::MAX_LABELS;

    /** How far the clock of the other box may be off, in seconds. */
    private const CLOCK = 900;

    /** The most messages and bytes of one collect answer. One message always fits. */
    private const COLLECT_MAX = 20;

    private const COLLECT_BYTES = 4194304;

    /** The limits the operator can change, with the smallest and largest value of each. */
    public const LIMITS = ['keep_days' => [1, 365], 'quota_mb' => [1, 10240], 'people_max' => [1, 1000000]];

    public function __construct(
        private readonly ReachDocument $reach,
        private readonly NodeMailDomains $domains,
        private readonly HostedWire $wire,
    ) {}

    public function ready(): bool
    {
        return Schema::hasTable('hosted_inboxes') && Schema::hasTable('hosted_inbox_settings') && Schema::hasTable('hosted_inbox_offers');
    }

    // ── The standing offer ───────────────────────────────────────────────────────────────────

    /** @return array{offered: bool, keep_days: int, quota_mb: int, people_max: int} */
    public function settings(): array
    {
        $row = $this->ready() ? DB::table('hosted_inbox_settings')->orderBy('created_at')->first() : null;
        $out = ['offered' => (bool) ($row->offered ?? false)];
        foreach (self::LIMITS as $key => [$min, $max]) {
            $out[$key] = max($min, min($max, (int) ($row->{$key} ?? config('nodemail.hosted.'.$key, $min))));
        }

        return $out;
    }

    /** @param array<string, mixed> $d */
    public function save(User $by, array $d): ?string
    {
        if (! $this->ready()) {
            return __('This box is not ready for hosted inboxes yet.');
        }
        if (! $by->is_operator) {
            return __('Only the operator of this box can change this offer.');
        }
        if (! empty($d['offered']) && $this->reach->treeName() === null) {
            return __('Give this box a place in the tree first.');
        }
        $values = ['updated_by' => (string) $by->id, 'updated_at' => now()];
        if (array_key_exists('offered', $d)) {
            $values['offered'] = (bool) $d['offered'];
        }
        foreach (self::LIMITS as $key => [$min, $max]) {
            if (array_key_exists($key, $d)) {
                $values[$key] = $d[$key] === null || $d[$key] === '' ? null : max($min, min($max, (int) $d[$key]));
            }
        }
        $row = DB::table('hosted_inbox_settings')->orderBy('created_at')->first();
        if ($row !== null) {
            DB::table('hosted_inbox_settings')->where('id', $row->id)->update($values);
        } else {
            DB::table('hosted_inbox_settings')->insert($values + ['id' => (string) Str::uuid(), 'created_at' => now()]);
        }

        return null;
    }

    /**
     * The offer of this box, or null when it offers no inbox.
     *
     * @return array{place: string, name: string, domain: string, keep_days: int, quota_mb: int}|null
     */
    public function offer(): ?array
    {
        $place = $this->reach->treeName();
        $settings = $this->settings();
        if (! $settings['offered'] || $place === null) {
            return null;
        }

        return ['place' => $place, 'name' => $this->boxName($place), 'domain' => (string) ($this->domains->origin() ?? $place),
            'keep_days' => $settings['keep_days'], 'quota_mb' => $settings['quota_mb']];
    }

    // ── Messages of other boxes ──────────────────────────────────────────────────────────────

    /**
     * One message of a linked box.
     *
     * @param  array<string, mixed>  $body
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function receive(FederationPeer $peer, array $body): array
    {
        $mine = $this->reach->treeName();
        if (! $this->ready() || $mine === null) {
            return [503, ['state' => 'not_ready']];
        }
        if (! $this->wire->linked((string) $peer->server_id)) {
            return [403, ['state' => 'no_link']];
        }
        $type = is_string($body['type'] ?? null) ? $body['type'] : '';
        if ($type === 'mail') {
            return $this->receiveMail($peer, $body);
        }
        $below = $this->wire->readPlace($peer);
        if ($below === null || HostedAddress::between($below, $mine, $this->domains->roots()) === null) {
            return [403, ['state' => 'outside']];
        }
        if ($type === 'offers') {
            return [200, ['state' => 'ok', 'offers' => $this->offersFor()]];
        }
        if (! in_array($type, ['accept', 'collect', 'ack', 'end'], true)) {
            return [422, ['state' => 'invalid']];
        }
        $place = AddressText::chain(is_string($body['place'] ?? null) ? $body['place'] : null);
        if ($place === null) {
            return [422, ['state' => 'invalid']];
        }
        if ($place !== $mine) {
            return $this->passOn($place, $mine, $body);
        }

        // The signed text names the action, the inbox and the time.
        $text = is_string($body['text'] ?? null) ? $body['text'] : '';
        $said = strlen($text) <= 20000 ? json_decode($text, true) : null;
        if (! is_array($said) || ($said['type'] ?? null) !== $type || ($said['place'] ?? null) !== $mine || ! is_string($said['inbox'] ?? null) || ! Str::isUuid($said['inbox'])) {
            return [422, ['state' => 'invalid']];
        }
        if (abs(now()->timestamp - (int) ($said['at'] ?? 0)) > self::CLOCK) {
            return [409, ['state' => 'clock']];
        }
        $signature = is_string($body['signature'] ?? null) ? $body['signature'] : '';
        if ($type === 'accept') {
            return HostedWire::signedBy($text, $signature, is_string($said['key'] ?? null) ? $said['key'] : '')
                ? $this->accept($peer, $below, $mine, $said) : [403, ['state' => 'refused']];
        }
        $inbox = DB::table('hosted_inboxes')->where('wire_id', $said['inbox'])->whereNull('user_id')->first();
        if ($inbox === null) {
            return [200, ['state' => 'ended']];
        }
        if (! HostedWire::signedBy($text, $signature, (string) $inbox->public_key)) {
            return [403, ['state' => 'refused']];
        }

        return match ($type) {
            'collect' => $this->collect($inbox),
            'ack' => $this->ack($inbox, (array) ($said['ids'] ?? [])),
            'end' => $this->finish($inbox),
        };
    }

    /** The offers a box below may read: the own offer, and the offers of the boxes above. */
    private function offersFor(): array
    {
        $out = [];
        $own = $this->offer();
        if ($own !== null) {
            $out[] = $own;
        }
        foreach (DB::table('hosted_inbox_offers')->orderBy('place')->limit(self::MAX_HOPS)->get() as $row) {
            $out[] = ['place' => (string) $row->place, 'name' => (string) $row->name, 'domain' => (string) $row->domain,
                'keep_days' => (int) $row->keep_days, 'quota_mb' => (int) $row->quota_mb];
        }

        return $out;
    }

    /**
     * The request is for a place above this one. It goes to the box this offer came from.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function passOn(string $place, string $mine, array $body): array
    {
        $hop = (int) ($body['hop'] ?? 0) + 1;
        if ($hop > self::MAX_HOPS || HostedAddress::between($mine, $place, $this->domains->roots()) === null) {
            return [403, ['state' => 'outside']];
        }
        $via = DB::table('hosted_inbox_offers')->where('place', $place)->value('via_server_id') ?? $this->wire->boxAbove($mine, $place, $this->domains->roots());
        $answer = $via === null ? null : $this->wire->tell((string) $via, [
            'type' => $body['type'], 'place' => $place, 'hop' => $hop, 'text' => $body['text'] ?? '', 'signature' => $body['signature'] ?? '',
        ]);

        return $answer ?? [502, ['state' => 'unreachable']];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function accept(FederationPeer $peer, string $below, string $mine, array $said): array
    {
        $offer = $this->offer();
        if ($offer === null) {
            return [409, ['state' => 'not_offered']];
        }
        $local = AddressText::label(is_string($said['local'] ?? null) ? $said['local'] : null);
        $home = AddressText::chain(is_string($said['home'] ?? null) ? $said['home'] : null);
        $chain = $home === null ? null : HostedAddress::between($home, $mine, $this->domains->roots());
        if ($local === null || $chain === null || HostedAddress::text($local, $chain, $mine) === null) {
            return [422, ['state' => 'invalid']];
        }
        // The linked box speaks only for names at its own place or below it.
        if ($home !== $below && ! str_ends_with($home, '.'.$below)) {
            return [403, ['state' => 'outside']];
        }
        $state = $this->open($local, $chain, $home, $said['inbox'], null, (string) $peer->server_id, (string) $said['key']);

        return $state === 'active'
            ? [200, ['state' => 'active', 'address' => HostedAddress::text($local, $chain, $mine), 'domain' => $offer['domain']]]
            : [409, ['state' => $state]];
    }

    /**
     * Opens one hosted inbox. The answer is active, taken or full. The same request twice changes nothing.
     */
    public function open(string $local, string $chain, string $home, string $wireId, ?string $userId, ?string $viaServer, ?string $key): string
    {
        return DB::transaction(function () use ($local, $chain, $home, $wireId, $userId, $viaServer, $key) {
            $row = DB::table('hosted_inboxes')->where('local', $local)->where('chain', $chain)->lockForUpdate()->first();
            if ($row !== null && $row->status !== 'ended') {
                $same = $row->wire_id === $wireId && (string) $row->public_key === (string) $key && (string) $row->user_id === (string) $userId;

                return $same && $row->status === 'active' ? 'active' : 'taken';
            }
            // A person of this box may hold the same text as a sub-profile. That address keeps its holder.
            if (! str_contains($chain, '.') && Schema::hasTable('addresses')
                && DB::table('addresses')->where('zone', $this->reach->treeName())->where('local', $local)->where('sub', $chain)->exists()) {
                return 'taken';
            }
            if (DB::table('hosted_inboxes')->whereIn('status', ['active', 'closing'])->count() >= $this->settings()['people_max']) {
                return 'full';
            }
            $values = ['wire_id' => $wireId, 'home' => $home, 'user_id' => $userId, 'via_server_id' => $viaServer, 'public_key' => $key,
                'status' => 'active', 'bytes' => 0, 'collected_at' => null, 'updated_at' => now()];
            if ($row !== null) {
                DB::table('hosted_inboxes')->where('id', $row->id)->update($values);
            } else {
                DB::table('hosted_inboxes')->insert($values + ['id' => (string) Str::uuid(), 'local' => $local, 'chain' => $chain, 'created_at' => now()]);
            }

            return 'active';
        });
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function collect(object $inbox): array
    {
        $disk = Storage::disk(NodeMailInbox::disk());
        $mail = [];
        $bytes = 0;
        $more = false;
        foreach (DB::table('hosted_inbox_mail')->where('hosted_inbox_id', $inbox->id)->orderBy('created_at')->orderBy('id')->limit(self::COLLECT_MAX + 1)->get() as $row) {
            if (count($mail) >= self::COLLECT_MAX || ($mail !== [] && $bytes + (int) $row->bytes > self::COLLECT_BYTES)) {
                $more = true;
                break;
            }
            $sealed = $disk->get((string) $row->path);
            if ($sealed === null) {
                $this->drop($inbox, [$row]); // The file is gone, so there is nothing to hand over.

                continue;
            }
            $bytes += (int) $row->bytes;
            $mail[] = ['id' => (string) $row->id, 'sealed' => base64_encode($sealed)];
        }
        DB::table('hosted_inboxes')->where('id', $inbox->id)->update(['collected_at' => now()]);
        if ($mail === [] && ! $more && $inbox->status !== 'active') {
            $this->finish($inbox);

            return [200, ['state' => 'ended']];
        }

        return [200, ['state' => 'ok', 'mail' => $mail, 'more' => $more]];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function ack(object $inbox, array $ids): array
    {
        $ids = array_slice(array_values(array_filter($ids, fn ($id) => is_string($id) && Str::isUuid($id))), 0, self::COLLECT_MAX);
        $this->drop($inbox, DB::table('hosted_inbox_mail')->where('hosted_inbox_id', $inbox->id)->whereIn('id', $ids)->get()->all());

        return [200, ['state' => 'ok']];
    }

    /**
     * Ends an inbox and removes the mail that still waits in it.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function finish(object $inbox): array
    {
        DB::table('hosted_inboxes')->where('id', $inbox->id)->update(['status' => 'ended', 'updated_at' => now()]);
        while (($rows = DB::table('hosted_inbox_mail')->where('hosted_inbox_id', $inbox->id)->limit(200)->get()->all()) !== []) {
            $this->drop($inbox, $rows);
        }

        return [200, ['state' => 'ended']];
    }

    /** The operator ends one inbox. It takes no new mail. Mail that waits can still be collected. */
    public function close(User $by, string $id): ?string
    {
        if (! $by->is_operator) {
            return __('Only the operator of this box can end a hosted inbox.');
        }
        $inbox = Str::isUuid($id) && $this->ready() ? DB::table('hosted_inboxes')->where('id', $id)->where('status', 'active')->first() : null;
        if ($inbox === null) {
            return __('That inbox is not open.');
        }
        if (DB::table('hosted_inbox_mail')->where('hosted_inbox_id', $inbox->id)->exists()) {
            DB::table('hosted_inboxes')->where('id', $inbox->id)->update(['status' => 'closing', 'updated_at' => now()]);
        } else {
            $this->finish($inbox);
        }

        return null;
    }

    // ── Mail that arrives ────────────────────────────────────────────────────────────────────

    /**
     * Keeps one message for a person of a box below, sealed to that person. False when there is no
     * room or the inbox is closed.
     */
    public function keep(string $inboxId, string $raw, string $from, string $to): bool
    {
        $inbox = DB::table('hosted_inboxes')->where('id', $inboxId)->where('status', 'active')->whereNull('user_id')->first();
        if ($inbox === null) {
            return false;
        }
        $sealed = HostedWire::sealTo((string) $inbox->public_key, json_encode(['from' => $from, 'to' => $to])."\n".$raw);
        if ($sealed === null) {
            return false;
        }
        $size = strlen($sealed);
        $limit = $this->settings()['quota_mb'] * 1048576;
        // The room is taken in one statement, so two messages at once cannot pass the limit.
        if (DB::table('hosted_inboxes')->where('id', $inbox->id)->where('status', 'active')->where('bytes', '<=', $limit - $size)->increment('bytes', $size) !== 1) {
            return false;
        }
        $id = (string) Str::uuid();
        $path = 'hosted-mail/'.$inbox->id.'/'.$id;
        if (! Storage::disk(NodeMailInbox::disk())->put($path, $sealed)) {
            DB::table('hosted_inboxes')->where('id', $inbox->id)->decrement('bytes', $size);

            return false;
        }
        DB::table('hosted_inbox_mail')->insert(['id' => $id, 'hosted_inbox_id' => $inbox->id, 'path' => $path, 'bytes' => $size, 'created_at' => now()]);

        return true;
    }

    /**
     * Mail of a linked box for an address this box hosts. It needs no mail server on either side.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function receiveMail(FederationPeer $peer, array $body): array
    {
        $to = is_string($body['to'] ?? null) ? $body['to'] : '';
        $from = is_string($body['from'] ?? null) ? mb_strtolower(trim($body['from'])) : '';
        $raw = is_string($body['raw'] ?? null) ? base64_decode($body['raw'], true) : false;
        if ($raw === false || $raw === '' || strlen($to) > AddressText::MAX_LENGTH) {
            return [422, ['state' => 'invalid']];
        }
        // The linked box may send only for names at its own place or below it.
        $sender = AddressText::parse($from, $this->domains->roots());
        $place = $this->wire->readPlace($peer);
        if ($sender === null || $place === null || ($sender['chain'] !== $place && ! str_ends_with($sender['chain'], '.'.$place))) {
            return [403, ['state' => 'outside']];
        }
        $found = $this->domains->recipient($to);
        if ($found['state'] !== 'ok' || empty($found['hosted'])) {
            return [200, ['state' => 'unknown']];
        }

        return [200, ['state' => app(NodeMailInbox::class)->takeHosted($raw, $from, $to, $found)]];
    }

    // ── Upkeep and the page ──────────────────────────────────────────────────────────────────

    /** Removes mail nobody collected in the days of the offer, one bounded batch. Returns how many. */
    public function sweep(int $batch = 200): int
    {
        if (! $this->ready()) {
            return 0;
        }
        $rows = DB::table('hosted_inbox_mail')->where('created_at', '<', now()->subDays($this->settings()['keep_days']))->orderBy('created_at')->limit($batch)->get();
        foreach ($rows->groupBy('hosted_inbox_id') as $inboxId => $group) {
            $this->drop((object) ['id' => $inboxId], $group->all());
        }

        return $rows->count();
    }

    /** What the operator sees. It names addresses and sizes, never a sender or a text. */
    public function view(): array
    {
        $place = $this->reach->treeName();
        $live = fn () => DB::table('hosted_inboxes')->whereIn('status', ['active', 'closing']);

        return $this->settings() + ['place' => $place, 'count' => $live()->count(), 'bytes' => (int) $live()->sum('bytes'),
            'inboxes' => $live()->orderByDesc('created_at')->limit(100)->get()->map(fn ($r) => [
                'id' => (string) $r->id, 'address' => $r->local.'+'.str_replace('.', '+', (string) $r->chain).'@'.$place,
                'here' => $r->user_id !== null, 'bytes' => (int) $r->bytes, 'closing' => $r->status === 'closing', 'collected_at' => $r->collected_at,
            ])->all()];
    }

    public function boxName(string $place): string
    {
        $name = trim((string) DB::table('instance_settings')->whereNull('deleted_at')->value('instance_name'));

        return $name === '' ? $place : mb_substr($name, 0, 200);
    }

    /** @param list<object> $rows */
    private function drop(object $inbox, array $rows): void
    {
        foreach ($rows as $row) {
            Storage::disk(NodeMailInbox::disk())->delete((string) $row->path);
            if (DB::table('hosted_inbox_mail')->where('id', $row->id)->delete() === 1) {
                DB::table('hosted_inboxes')->where('id', $inbox->id)->where('bytes', '>=', (int) $row->bytes)->decrement('bytes', (int) $row->bytes);
            }
        }
    }
}
