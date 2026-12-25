<?php

namespace App\Services\PrivateNetwork;

use App\Models\FederationPeer;
use App\Services\Federation\FederationClient;
use App\Services\Node\BundlePrograms;
use App\Services\Node\DirectPath;
use App\Services\Node\TlsSites;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * W-1112 - the private network between linked boxes, seen from this box.
 *
 * Any box can be a meeting point. One of them is in use at a time; the others stand ready. A box on the
 * network asks the meeting point in use over the signed channel for its place, and gets a one-time key that
 * only it can open. When the meeting point does not answer any more, the first box in the line that stands
 * ready takes the role, and the boxes follow it with a new key. Each meeting point has its own name and its
 * own program, so no key and no data moves between boxes.
 *
 * The page and the assistant only write down what the owner chose. tick() does the work each minute: it asks
 * the other boxes, sets the rules and writes the files of the two programs. The private network is an extra
 * way: signed messages go on over https or a relay when it is down.
 *
 * Methods that change something return null when they succeed, or one sentence that says why they did not.
 */
class PrivateNetwork
{
    /** The path on another box that takes every message about the private network. */
    public const WIRE_PATH = PrivatePath::WIRE_PATH;

    public const CLIENT = 'private_net';

    /** Seconds after which an answer of the meeting point, or a sign of the client program, is old. */
    private const FRESH = 180;

    private const MOVES = 'private-network-role';

    public function __construct(
        private readonly NetworkStore $store,
        private readonly MeetingPoint $meeting,
        private readonly FederationClient $client,
        private readonly BundlePrograms $programs,
        private readonly PrivatePath $path,
        private readonly EntryNode $entry,
        private readonly PersonalDevices $devices,
    ) {}

    // ── What the owner chooses ───────────────────────────────────────────────────────────────

    /** This box becomes a meeting point. With no other one in use it is the one in use; else it stands ready. */
    public function serve(string $userId, ?string $host = null): ?string
    {
        if (! $this->store->ready()) {
            return $this->notReady();
        }
        $values = ['serving' => true, 'joins' => true, 'updated_by' => $userId, 'note' => null];
        if ($host !== null && trim($host) !== '' && MeetingPoint::publicHostname() === null) {
            $name = MeetingPoint::name($host);
            if ($name === null) {
                return __('Give a name with a dot in it, for example net.example.org. Numbers do not work here.');
            }
            $values['host'] = $name;
        }
        $row = $this->store->row();
        if ($this->meeting->host((object) (array_merge((array) $row, $values))) === null) {
            return __('This box has no public name yet. Give the meeting point a name first.');
        }
        $row = $this->store->write($values);
        if ($row->primary_server_id === null) {
            $this->lead((string) Str::uuid(), 1, null, []);
        } elseif ($row->primary_server_id === $this->store->serverId()) {
            // A new name is told to every box again.
            $this->store->write(['primary_url' => $this->meeting->url(), 'primary_name' => $this->store->name(), 'told' => []]);
        }
        if (MeetingPoint::publicHostname() === null) {
            $this->programs->request(DirectPath::PROGRAM, 'start', $userId);
        }

        return $this->programs->request(MeetingPoint::PROGRAM, 'start', $userId) ?? $this->programs->request(self::CLIENT, 'start', $userId);
    }

    /** This box is no meeting point any more. A box that stands ready takes the role from it. Nothing refuses this. */
    public function stopServing(string $userId): ?string
    {
        if (! $this->store->ready()) {
            return $this->notReady();
        }
        $row = $this->store->write(['serving' => false, 'updated_by' => $userId]);
        if ($row->primary_server_id === $this->store->serverId()) {
            $this->meeting->forgetMembers();
            $this->clear(null);
        }

        return $this->programs->request(MeetingPoint::PROGRAM, 'stop', $userId);
    }

    /** This box comes onto the private network of a box it is linked with. */
    public function join(string $userId, ?string $serverId = null): ?string
    {
        if (! $this->store->ready()) {
            return $this->notReady();
        }
        $row = $this->store->write(['joins' => true, 'updated_by' => $userId, 'note' => null]);
        $offers = $this->offers($row);
        if ($serverId !== null) {
            $serverId = strtolower($serverId);
            if (! isset($offers[$serverId])) {
                return __('That box offers no meeting point to this box.');
            }
            if ($row->primary_server_id !== $serverId) {
                $this->follow($serverId, $offers[$serverId]);
            }
        } elseif ($row->primary_server_id === null && count($offers) === 1) {
            $this->follow((string) array_key_first($offers), reset($offers));
        }

        return $this->programs->request(self::CLIENT, 'start', $userId);
    }

    public function leave(string $userId): ?string
    {
        if (! $this->store->ready()) {
            return $this->notReady();
        }
        $row = $this->store->row();
        if ($row->serving && $row->primary_server_id === $this->store->serverId()) {
            return __('This box is the meeting point in use. Move the role to another box, or switch the meeting point off first.');
        }
        // The way in through another box goes over this network, so it ends with it.
        $this->entry->stopEntering($userId);
        $this->store->write(['joins' => false, 'updated_by' => $userId]);
        $this->clear(null);

        return $this->programs->request(self::CLIENT, 'stop', $userId);
    }

    /** The owner says whether a box that stands ready may take the role by itself. */
    public function byItself(string $userId, bool $on): ?string
    {
        if (! $this->store->ready()) {
            return $this->notReady();
        }
        $this->store->write(['moves_by_itself' => $on, 'updated_by' => $userId]);

        return null;
    }

    /**
     * Moves the role. From the box in use it goes to a box that stands ready. On a box that stands ready it
     * comes to this box, when the box in use does not answer.
     */
    public function move(string $userId, ?string $serverId = null): ?string
    {
        if (! $this->store->ready()) {
            return $this->notReady();
        }
        $row = $this->store->row();
        $self = $this->store->serverId();
        if ($row->primary_server_id === $self) {
            $serverId = strtolower((string) $serverId);
            $links = $this->store->links();
            if (! in_array($serverId, $this->meeting->successors(), true) || ! isset($links[$serverId])) {
                return __('That box does not stand ready to be the meeting point.');
            }
            $answer = $this->tell($links[$serverId], ['type' => 'handover', 'network_id' => $row->network_id, 'epoch' => $row->epoch + 1]);
            $offer = $answer === null || $answer[0] !== 200 || ($answer[1]['state'] ?? '') !== 'taken' ? null : self::cleanOffer($answer[1], $links[$serverId]);
            if ($offer === null) {
                return __('That box did not take the role. Nothing changed.');
            }
            $this->follow($serverId, $offer);
            $this->store->write(['updated_by' => $userId]);

            return null;
        }
        if (! $row->serving || $row->primary_server_id === null) {
            return __('This box does not stand ready to be the meeting point.');
        }
        if (! $row->primary_closed && $this->answers((string) $row->primary_url)) {
            return __('The meeting point in use answers. Move the role on that box.');
        }
        if (! $this->meeting->works($row)) {
            return __('The meeting point on this box does not run yet. Wait a few minutes, then try again.');
        }
        $this->take($row);
        $this->store->write(['updated_by' => $userId]);

        return null;
    }

    // ── Messages from another box ────────────────────────────────────────────────────────────

    /**
     * Takes one message from a box. The signature is checked already: the sender is the box the signature
     * names, never a value in the body. Only a box with an approved link is answered.
     *
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public function receive(FederationPeer $peer, array $body): array
    {
        if (! $this->store->ready()) {
            return [503, ['state' => 'not_ready']];
        }
        $from = strtolower((string) $peer->server_id);
        $links = $this->store->links();
        if (! isset($links[$from])) {
            return [403, ['state' => 'no_link']];
        }

        return match ($body['type'] ?? null) {
            'hello' => $this->takeHello($from, $links, $body),
            'primary' => $this->alone(fn () => $this->takePrimary($from, $peer, $body)),
            'handover' => $this->alone(fn () => $this->takeHandover($from, $body)),
            'see' => $this->takeSee($body),
            'bye' => $this->takeBye($from),
            'prove' => $this->path->answer($from, $body['nonce'] ?? null, $this->store->row()->address, $this->seen()['own']),
            'way', 'entry', 'entry_end' => $this->entry->receive($links[$from], $body),
            'device', 'device_end' => $this->devices->receive($links[$from], $links, $body),
            default => [422, ['state' => 'invalid']],
        };
    }

    /** A box on the network, or one that wants to come on it, says what it is linked with and asks for its place. */
    private function takeHello(string $from, array $links, array $body): array
    {
        $row = $this->store->row();
        if ($row->primary_server_id !== $this->store->serverId()) {
            return $row->primary_server_id === null ? [200, ['state' => 'closed']] : [200, ['state' => 'moved'] + $this->plan($row)];
        }
        $others = array_values(array_unique(array_map('strtolower', array_filter(array_slice(is_array($body['links'] ?? null) ? $body['links'] : [], 0, 1000), fn ($l) => is_string($l) && Str::isUuid($l)))));
        $url = self::cleanUrl($body['url'] ?? null);
        $wayIn = is_string($body['way_in'] ?? null) && Str::isUuid($body['way_in']) ? strtolower($body['way_in']) : null;
        $this->meeting->member($from, $links[$from]->name, $others, ($body['can_serve'] ?? false) === true, $url, $wayIn, $word = PersonalDevices::clean($body));
        if ($word['devices'] !== null) {
            $this->meeting->keepDevices($from, $word['devices']);
        }
        $answer = ['state' => 'member', 'places' => (object) $this->meeting->places($from), 'devices' => (object) $this->meeting->deviceStates($from), 'houses' => (object) $this->meeting->houses($from)] + $this->plan($row);
        if (($body['need_key'] ?? false) === true) {
            $answer['key'] = $this->meeting->sealedKey($links[$from], $links, (string) $row->network_id);
        }

        return [200, $answer];
    }

    /** A box says that it is the meeting point in use of a network. */
    private function takePrimary(string $from, FederationPeer $peer, array $body): array
    {
        $offer = self::cleanOffer($body, $peer);
        if ($offer === null) {
            return [422, ['state' => 'invalid']];
        }
        $row = $this->store->row();
        $row = $this->store->write(['offers' => [$from => $offer] + $row->offers]);
        $same = $row->network_id === $offer['network_id'];
        if ($same && $row->primary_server_id === $from) {
            if ($offer['epoch'] >= $row->epoch) {
                $this->store->write(['epoch' => $offer['epoch'], 'primary_url' => $offer['url'], 'primary_name' => $offer['name'], 'primary_closed' => false]);
            }

            return [200, ['state' => 'following']];
        }
        // The role moves inside one network only to a box of its line, and only forward.
        if ($same && $row->primary_server_id !== null) {
            if ($offer['epoch'] <= $row->epoch || ! in_array($from, $row->successors, true)) {
                return [200, ['state' => 'older']];
            }
            if ($row->primary_server_id === $this->store->serverId()) {
                // While the program of this box works and other boxes still ask here, no box can say the role away,
                // whatever number of followers it names. A box that was away gives the role up when others followed
                // the new one: they do not ask here any more.
                if ($this->meeting->works($row) && (($body['followers'] ?? 0) === 0 || $this->meeting->stillAsked($from))) {
                    return [200, ['state' => 'still_primary'] + $this->plan($row)];
                }
            } elseif (! $row->primary_closed && $this->recent($row->primary_ok_at)) {
                return [200, ['state' => 'primary_alive']];
            }
            $this->follow($from, $offer);

            return [200, ['state' => 'following']];
        }
        if ($row->primary_server_id === null && $row->joins && count($this->offers($row)) === 1) {
            $this->follow($from, $offer);

            return [200, ['state' => 'following']];
        }

        return [200, ['state' => 'noted']];
    }

    /** The owner moves the role to this box. Only the meeting point in use can say so. */
    private function takeHandover(string $from, array $body): array
    {
        $row = $this->store->row();
        $epoch = is_int($body['epoch'] ?? null) ? $body['epoch'] : 0;
        if ($row->primary_server_id !== $from || $row->network_id !== ($body['network_id'] ?? null) || $epoch !== $row->epoch + 1 || ! $this->meeting->works($row)) {
            return [409, ['state' => 'not_ready']];
        }
        $row = $this->lead((string) $row->network_id, $epoch, $from, $this->line($row));

        return [200, ['state' => 'taken'] + $this->plan($row)];
    }

    /** A box in the line asks whether this box sees the meeting point in use. */
    private function takeSee(array $body): array
    {
        $row = $this->store->row();
        if ($row->network_id === null || $row->network_id !== ($body['network_id'] ?? null) || $row->primary_server_id !== ($body['primary'] ?? null)) {
            return [200, ['state' => 'none']];
        }
        if ($row->primary_server_id === $this->store->serverId()) {
            return [200, ['state' => $this->meeting->works($row) ? 'up' : 'down']];
        }

        return [200, ['state' => ! $row->primary_closed && $this->recent($row->primary_ok_at) ? 'up' : ($row->failed_since !== null || $row->primary_closed ? 'down' : 'none')]];
    }

    private function takeBye(string $from): array
    {
        $this->meeting->remove($from);
        if ($this->store->row()->primary_server_id === $this->store->serverId()) {
            $this->meeting->sync($this->store->links());
        }

        return [200, ['state' => 'gone']];
    }

    // ── The work of each minute ──────────────────────────────────────────────────────────────

    public function tick(): void
    {
        if (! $this->store->ready() || $this->store->row()->id === null) {
            return;
        }
        $links = $this->store->links();
        $this->tidy($links);
        $row = $this->store->row();
        if ($row->serving) {
            $this->keepProgram($row);
        }
        $this->sayBye($links);
        $row = $this->store->row();
        $key = null;
        if ($row->primary_server_id === $this->store->serverId()) {
            $key = $this->doLead($row, $links);
        } elseif ($row->primary_server_id !== null) {
            $key = $this->doFollow($row, $links);
        } elseif ($row->joins && count($offers = $this->offers($row)) === 1) {
            $this->follow((string) array_key_first($offers), reset($offers));
        }
        $this->writeClientFiles($key);
        $seen = $this->client();
        $row = $this->store->row();
        $address = $seen['state'] === 'on' ? $seen['address'] : null;
        if ($row->address !== $address) {
            // On the network with a new address: the next minute asks the meeting point where the other boxes are.
            $this->store->write(['address' => $address] + ($address === null ? [] : ['hello_at' => null]));
        }
        // The way of the messages, and the way in through a linked box.
        $this->path->keep($links, $this->seen(), $this->client);
        $this->entry->keep($links);
        $this->devices->keep($links);
    }

    /** Offers of boxes that are no longer linked go, and so does the network of a meeting point that is no longer linked. */
    private function tidy(array $links): void
    {
        $row = $this->store->row();
        $offers = array_intersect_key($row->offers, $links);
        if (count($offers) !== count($row->offers)) {
            $this->store->write(['offers' => $offers]);
        }
        if ($row->primary_server_id !== null && $row->primary_server_id !== $this->store->serverId() && ! isset($links[$row->primary_server_id])) {
            $this->clear('link_ended', false);
        }
    }

    /** The settings, the names on port 443, the admin key and the copy of the data of the program on this box. */
    private function keepProgram(object $row): void
    {
        try {
            $changed = $this->meeting->writeFiles($row);
            if (MeetingPoint::publicHostname() === null) {
                app(TlsSites::class)->write();
            }
            // The host step makes the key, and it starts the program again so that new settings are read.
            if (($changed || $this->meeting->keyNeeded($row)) && Cache::add('private-network-start:'.md5((string) $this->meeting->host($row)), 1, 900)) {
                $this->programs->request(MeetingPoint::PROGRAM, 'start', $row->updated_by, 'timer');
            }
            $this->meeting->copyData();
        } catch (\RuntimeException $e) {
            report($e);
        }
    }

    /** This box is the meeting point in use: the rules, the devices, its own place, and the word to the linked boxes. */
    private function doLead(object $row, array $links): ?string
    {
        $self = $this->store->serverId();
        $this->meeting->member($self, $this->store->name(), array_keys($links), true, $this->meeting->url($row), $row->way_server_id, $word = $this->devices->word());
        $this->meeting->keepDevices($self, $word['devices'] ?? []);
        $this->meeting->sync($links);
        $this->devices->take($this->meeting->deviceStates($self), $this->meeting->houses($self), $links);
        $this->path->take($this->meeting->places($self), $links);
        $line = $this->meeting->successors();
        if ($line !== $row->successors) {
            $this->store->write(['successors' => $line]);
        }
        $said = 0;
        foreach ($links as $id => $peer) {
            // A box that does not answer is asked again after some minutes. A few boxes each minute are enough.
            if (isset($row->told[$id]) || $said >= 20 || ! Cache::add('private-network-tell:'.$id, 1, 290)) {
                continue;
            }
            $said++;
            $answer = $this->tell($peer, ['type' => 'primary', 'followers' => $this->meeting->followers()] + $this->offer($row));
            $state = $answer === null ? null : ($answer[1]['state'] ?? null);
            if ($state === 'still_primary' && $id === $row->before_server_id) {
                // The box that had the role is back. The role goes back when its public name answers too: a box
                // whose program runs behind a closed port cannot be the meeting point.
                $offer = self::cleanOffer($answer[1], $peer);
                if ($offer !== null && $offer['network_id'] === $row->network_id && $this->answers($offer['url'])) {
                    $this->follow($id, $offer);

                    return null;
                }
            }
            if (in_array($state, ['following', 'noted', 'older'], true)) {
                $this->store->write(['told' => [$id => $row->epoch] + $this->store->row()->told]);
            }
        }

        return $row->joins && $this->client()['state'] === 'waiting' ? $this->meeting->oneTimeKey($self, $links) : null;
    }

    /** Another box is the meeting point in use: is it there, what is this box's place, and does this box have to take the role? */
    private function doFollow(object $row, array $links): ?string
    {
        $id = (string) $row->primary_server_id;
        $up = ! $row->primary_closed && $this->answers((string) $row->primary_url);
        $row = $this->store->write($up ? ['primary_ok_at' => now(), 'failed_since' => null] : ['failed_since' => $row->failed_since ?? now()]);
        $needKey = $row->joins && $this->client()['state'] === 'waiting';
        $key = null;
        if ($needKey || $this->devices->waiting() || ! $this->within($row->hello_at, (int) config('private_network.hello_every'))) {
            $answer = $this->tell($links[$id], ['type' => 'hello', 'network_id' => $row->network_id, 'links' => array_keys($links), 'can_serve' => $this->meeting->works($row),
                'url' => $row->serving ? $this->meeting->url($row) : null, 'need_key' => $needKey, 'way_in' => $row->way_server_id] + $this->devices->word());
            $body = $answer !== null && $answer[0] === 200 ? $answer[1] : [];
            switch ($body['state'] ?? null) {
                case 'member':
                    $offer = self::cleanOffer($body, $links[$id]);
                    if ($offer !== null) {
                        $row = $this->store->write(['hello_at' => now(), 'network_id' => $offer['network_id'], 'epoch' => $offer['epoch'], 'primary_url' => $offer['url'], 'primary_name' => $offer['name'],
                            'successors' => self::ids($body['successors'] ?? null), 'primary_closed' => false, 'note' => null]);
                        $key = is_string($body['key'] ?? null) ? $this->meeting->openKey($body['key'], $id, $offer['network_id']) : null;
                        $this->path->take(is_array($body['places'] ?? null) ? array_slice($body['places'], 0, 1000, true) : [], $links);
                        $this->devices->take(is_array($body['devices'] ?? null) ? $body['devices'] : [], is_array($body['houses'] ?? null) ? $body['houses'] : [], $links);
                    }
                    break;
                case 'moved':
                    // The box that had the role says who has it now.
                    $next = is_string($body['primary'] ?? null) ? strtolower($body['primary']) : '';
                    $offer = isset($links[$next]) && $next !== $id ? self::cleanOffer($body, $links[$next]) : null;
                    if ($offer !== null) {
                        $this->follow($next, $offer);
                    } elseif ($next !== $this->store->serverId()) {
                        $this->clear('not_linked', false);
                    }

                    return null;
                case 'closed':
                    if ($row->successors === []) {
                        $this->clear('closed', false);

                        return null;
                    }
                    $row = $this->store->write(['primary_closed' => true, 'hello_at' => now()]);
                    $up = false;
                    break;
            }
        }
        if (! $up && $row->moves_by_itself && $this->mayTake($row, $links)) {
            $this->take($row);
        }

        return $key;
    }

    /**
     * May this box take the role now? It stands ready, it waited its turn, nobody else still sees the meeting
     * point in use, and this box itself is not the one that is cut off.
     */
    private function mayTake(object $row, array $links): bool
    {
        $place = array_search($this->store->serverId(), $row->successors, true);
        if (! $row->serving || $place === false) {
            return false;
        }
        $wait = (int) config('private_network.take_after') * ($place + ($row->primary_closed ? 0 : 1));
        if ($wait > 0 && now()->getTimestamp() - Carbon::parse($row->failed_since)->getTimestamp() < $wait) {
            return false;
        }
        if (! $this->meeting->works($row)) {
            return false;
        }
        $asked = $answered = 0;
        foreach ($links as $id => $peer) {
            if ($id === $row->primary_server_id || $asked >= 20) {
                continue;
            }
            $asked++;
            $answer = $this->tell($peer, ['type' => 'see', 'network_id' => $row->network_id, 'primary' => $row->primary_server_id]);
            if ($answer === null) {
                continue;
            }
            $answered++;
            if (($answer[1]['state'] ?? null) === 'up') {
                return false;
            }
        }

        // Boxes are linked and not one of them answers: this box is the one that is cut off.
        return $asked === 0 || $answered > 0;
    }

    // ── The role ─────────────────────────────────────────────────────────────────────────────

    private function take(object $row): void
    {
        $this->lead((string) $row->network_id, $row->epoch + 1, (string) $row->primary_server_id, $this->line($row));
    }

    /** This box is the meeting point in use from now on. */
    private function lead(string $networkId, int $epoch, ?string $before, array $line): object
    {
        return $this->store->write(['network_id' => $networkId, 'epoch' => $epoch, 'primary_server_id' => $this->store->serverId(), 'primary_name' => $this->store->name(), 'primary_url' => $this->meeting->url(),
            'primary_closed' => false, 'before_server_id' => $before, 'successors' => $line, 'told' => [], 'hello_at' => null, 'primary_ok_at' => null, 'failed_since' => null, 'note' => null]);
    }

    /** Another box is the meeting point in use from now on. The box that was it before is told goodbye. */
    private function follow(string $serverId, array $offer): void
    {
        $row = $this->store->row();
        $self = $this->store->serverId();
        $owed = $row->owed;
        if ($row->primary_server_id === $self) {
            $this->meeting->forgetMembers();
        } elseif ($row->primary_server_id !== null && $row->primary_server_id !== $serverId) {
            $owed[$row->primary_server_id] = now()->getTimestamp();
        }
        unset($owed[$serverId]);
        $this->store->write(['network_id' => $offer['network_id'], 'epoch' => $offer['epoch'], 'primary_server_id' => $serverId, 'primary_name' => $offer['name'], 'primary_url' => $offer['url'],
            'primary_closed' => false, 'before_server_id' => null, 'told' => [], 'owed' => $owed, 'hello_at' => null, 'primary_ok_at' => null, 'failed_since' => null, 'note' => null]
            + ($row->network_id === $offer['network_id'] ? [] : ['successors' => []]));
    }

    /** This box is on no network any more. */
    private function clear(?string $note, bool $sayBye = true): void
    {
        $row = $this->store->row();
        $owed = $row->owed;
        if ($sayBye && $row->primary_server_id !== null && $row->primary_server_id !== $this->store->serverId()) {
            $owed[$row->primary_server_id] = now()->getTimestamp();
        }
        $offers = $row->offers;
        if ($note !== null) {
            unset($offers[$row->primary_server_id]);
        }
        $this->store->write(['network_id' => null, 'epoch' => 0, 'primary_server_id' => null, 'primary_name' => null, 'primary_url' => null, 'primary_closed' => false, 'before_server_id' => null,
            'successors' => [], 'offers' => $offers, 'told' => [], 'owed' => $owed, 'hello_at' => null, 'primary_ok_at' => null, 'failed_since' => null, 'note' => $note, 'places' => []]);
    }

    /** The goodbyes another box did not get yet. After a week it forgot this box by itself. */
    private function sayBye(array $links): void
    {
        $row = $this->store->row();
        $left = $row->owed;
        foreach ($left as $id => $since) {
            $answer = isset($links[$id]) && $since > now()->subWeek()->getTimestamp() && $id !== $row->primary_server_id ? $this->tell($links[$id], ['type' => 'bye']) : false;
            if ($answer !== null) {
                unset($left[$id]);
            }
        }
        if ($left !== $row->owed) {
            $this->store->write(['owed' => $left]);
        }
    }

    /** The line of boxes that stand ready, without this box. */
    private function line(object $row): array
    {
        return array_values(array_diff($row->successors, [$this->store->serverId()]));
    }

    // ── The client program ───────────────────────────────────────────────────────────────────

    private function clientFile(string $name): string
    {
        return rtrim((string) config('private_network.client_dir'), '/\\').'/'.$name;
    }

    /** Writes what the client program reads: the meeting point to use, and a one-time key when it waits for one. */
    public function writeClientFiles(?string $key = null): void
    {
        $row = $this->store->row();
        MeetingPoint::folder($this->clientFile(''));
        $server = $row->joins && $row->primary_url !== null ? (string) $row->primary_url : '';
        // At home this box reaches its own meeting point inside the box network, not around the router.
        $front = $server !== '' && $row->primary_server_id === $this->store->serverId() && MeetingPoint::publicHostname() === null ? 'tlsproxy' : '';
        $files = ['server' => $server, 'front' => $front, 'name' => PersonalDevices::appName($this->store->serverId()),
            // Whether this box offers itself as the way out to the internet. The rules say who may use it.
            'exit' => $server !== '' && $row->exits ? 'on' : ''];
        foreach ($files as $name => $text) {
            $path = $this->clientFile($name);
            if (! is_file($path) || trim((string) @file_get_contents($path)) !== $text) {
                MeetingPoint::put($path, $text."\n", 0644);
            }
        }
        if ($server === '') {
            @unlink($this->clientFile('join.key'));
        } elseif ($key !== null) {
            // The program reads this file once and deletes it.
            MeetingPoint::put($this->clientFile('join.key'), $key."\n", 0600);
        }
    }

    /**
     * What the client program says about itself: none (it does not run), off, waiting (it needs a key), joining or on.
     *
     * @return array{state: string, address: ?string}
     */
    public function client(): array
    {
        $in = json_decode((string) @file_get_contents($this->clientFile('state.json')), true);
        $state = is_array($in) && is_int($in['at'] ?? null) && now()->getTimestamp() - $in['at'] < self::FRESH && in_array($in['state'] ?? null, ['off', 'waiting', 'joining', 'on'], true) ? $in['state'] : 'none';
        $server = is_array($in) ? (string) ($in['server'] ?? '') : '';
        if ($state !== 'none' && $server !== (string) $this->store->row()->primary_url) {
            // It did not read the newest choice yet.
            $state = $state === 'off' ? 'off' : 'joining';
        }
        $address = $state === 'on' && filter_var($in['address'] ?? null, FILTER_VALIDATE_IP) ? $in['address'] : null;

        return ['state' => $state, 'address' => $address];
    }

    /**
     * What the client program sees on the network: the key of this box, and the key behind the address of each
     * other box. Old news counts as nothing.
     *
     * @return array{own: ?string, keys: array<string, string>}
     */
    public function seen(): array
    {
        $file = $this->clientFile('peers.json');
        $in = $this->client()['state'] === 'on' && is_file($file) && now()->getTimestamp() - filemtime($file) < self::FRESH ? json_decode((string) @file_get_contents($file), true) : null;
        $key = fn (mixed $node): ?string => is_array($node) && is_string($node['PublicKey'] ?? null) && preg_match('/^nodekey:[0-9a-f]{64}$/D', $node['PublicKey']) === 1 ? $node['PublicKey'] : null;
        $keys = [];
        foreach (is_array($in['Peer'] ?? null) ? $in['Peer'] : [] as $node) {
            foreach ($key($node) !== null && is_array($node['TailscaleIPs'] ?? null) ? $node['TailscaleIPs'] : [] as $address) {
                if (is_string($address) && PrivatePath::inRange($address)) {
                    $keys[$address] = $key($node);
                }
            }
        }

        return ['own' => $key($in['Self'] ?? null), 'keys' => $keys];
    }

    // ── What the page and the assistant show ─────────────────────────────────────────────────

    /** @return array<string, mixed> */
    public function state(): array
    {
        $ready = $this->store->ready();
        $row = $ready ? $this->store->row() : null;
        if ($row === null) {
            return ['ready' => false, 'role' => 'none', 'serving' => false, 'joins' => false, 'offers' => [], 'members' => [], 'line' => [], 'paths' => [], 'entry' => null];
        }
        $self = $this->store->serverId();
        $links = $this->store->links();
        $role = match (true) {
            $row->primary_server_id === $self => 'in_use',
            $row->primary_server_id === null => 'none',
            $row->serving => 'ready',
            default => 'member',
        };
        $members = [];
        $line = $this->meeting->successors();
        $all = $role === 'in_use' ? $this->meeting->members() : collect();
        foreach ($all as $m) {
            if ($m->server_id === $self) {
                continue;
            }
            $theirs = (array) json_decode((string) $m->links, true);
            $members[] = ['id' => (string) $m->server_id, 'name' => $m->name, 'on' => $m->status === 'joined' && (bool) $m->online, 'joined' => $m->status === 'joined', 'can_serve' => in_array($m->server_id, $line, true),
                // Who would lose the network when the role goes to this box: a box follows only a box it is linked with.
                'left_behind' => array_values($all->filter(fn ($o) => ! in_array($o->server_id, [$self, $m->server_id], true) && ! in_array($o->server_id, $theirs, true))->map(fn ($o) => (string) $o->name)->all())];
        }
        $client = $this->client();
        $meeting = $this->programs->ready() ? $this->programs->health(MeetingPoint::PROGRAM) : ['state' => 'unknown', 'waiting' => null];
        // The host step reports the end of a request only. A meeting point that stopped after that is asked itself.
        $gone = $meeting['state'] === 'running' && $meeting['waiting'] === null && $row->serving && ! $this->meeting->keyNeeded($row) && ! $this->meeting->works($row);
        if ($gone) {
            $meeting['state'] = 'stopped';
        }

        return [
            'ready' => true, 'role' => $role, 'serving' => $row->serving, 'joins' => $row->joins, 'by_itself' => $row->moves_by_itself, 'note' => $row->note,
            'host' => $this->meeting->host($row), 'host_fixed' => MeetingPoint::publicHostname() !== null, 'certificate' => $row->serving || $this->meeting->host($row) !== null ? $this->meeting->certificate($row) : false,
            'program' => ['state' => $meeting['state'], 'waiting' => $meeting['waiting'] !== null, 'key' => ! $this->meeting->keyNeeded($row)],
            'primary' => $row->primary_server_id === null ? null : ['id' => $row->primary_server_id, 'name' => $row->primary_name, 'url' => $row->primary_url,
                'up' => $role === 'in_use' ? ($gone ? false : null) : ($row->failed_since === null && ! $row->primary_closed ? ($row->primary_ok_at === null ? null : true) : false),
                'since' => $row->failed_since === null ? null : Carbon::parse($row->failed_since)->toIso8601String()],
            'client' => $client['state'], 'address' => $client['address'], 'links' => count($links), 'members' => $members, 'line' => $role === 'in_use' ? $line : $row->successors,
            'offers' => array_values(array_map(fn ($id, $o) => ['id' => $id, 'name' => $o['name'], 'used' => $id === $row->primary_server_id], array_keys($offers = $this->offers($row)), $offers)),
            // How the messages to each linked box go now, and the way in through a linked box.
            'paths' => $this->path->paths($links), 'entry' => $this->entry->state(),
        ];
    }

    /** @return array<string, array<string, mixed>> the meeting points of boxes that are linked now */
    private function offers(object $row): array
    {
        return array_intersect_key($row->offers, $this->store->links());
    }

    // ── Small helpers ────────────────────────────────────────────────────────────────────────

    /** What every box may know about the meeting point in use. The line names boxes by their number only. */
    private function plan(object $row): array
    {
        return $this->offer($row) + ['primary' => $row->primary_server_id, 'successors' => $row->primary_server_id === $this->store->serverId() ? $this->meeting->successors() : $row->successors];
    }

    private function offer(object $row): array
    {
        return ['network_id' => $row->network_id, 'epoch' => (int) $row->epoch, 'url' => $row->primary_url, 'name' => $row->primary_name];
    }

    /** @return array{network_id: string, epoch: int, url: string, name: string}|null */
    private static function cleanOffer(array $in, FederationPeer $peer): ?array
    {
        $url = self::cleanUrl($in['url'] ?? null);
        $epoch = $in['epoch'] ?? null;
        if ($url === null || ! is_string($in['network_id'] ?? null) || ! Str::isUuid($in['network_id']) || ! is_int($epoch) || $epoch < 1 || $epoch > 1000000000) {
            return null;
        }

        return ['network_id' => strtolower($in['network_id']), 'epoch' => $epoch, 'url' => $url, 'name' => mb_substr((string) ($peer->name ?: ($in['name'] ?? '')), 0, 200)];
    }

    /** "https://" and a plain name, nothing else. */
    private static function cleanUrl(mixed $url): ?string
    {
        if (! is_string($url) || ! str_starts_with($url, 'https://')) {
            return null;
        }
        $name = MeetingPoint::name(substr($url, 8));

        return $name !== null && $url === 'https://'.$name ? $url : null;
    }

    /** @return list<string> */
    private static function ids(mixed $list): array
    {
        return array_values(array_map('strtolower', array_filter(array_slice(is_array($list) ? $list : [], 0, 20), fn ($i) => is_string($i) && Str::isUuid($i))));
    }

    /** Does the meeting point answer on its public name? Only a name a linked box gave is asked, and no redirect is followed. */
    private function answers(string $url): bool
    {
        try {
            return self::cleanUrl($url) !== null && Http::timeout(6)->withoutRedirecting()->get($url.'/health')->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    private function recent(?string $at): bool
    {
        return $this->within($at, self::FRESH);
    }

    private function within(?string $at, int $seconds): bool
    {
        return $at !== null && now()->getTimestamp() - Carbon::parse($at)->getTimestamp() < $seconds;
    }

    /** One message at a time may move the role. */
    private function alone(callable $work): array
    {
        try {
            return Cache::lock(self::MOVES, 30)->block(5, $work);
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            return [503, ['state' => 'busy']];
        }
    }

    /**
     * Posts one signed message. Returns the HTTP status and the answer, or null when the box was not reached.
     *
     * @return array{0: int, 1: array<string, mixed>}|null
     */
    private function tell(FederationPeer $peer, array $payload): ?array
    {
        try {
            $r = $this->client->post((string) $peer->url, self::WIRE_PATH, $payload, 10);
            $body = $r->json();

            return [$r->status(), is_array($body) ? $body : []];
        } catch (\Throwable) {
            return null;
        }
    }

    private function notReady(): string
    {
        return __('This box needs a database update before that can be saved.');
    }
}
