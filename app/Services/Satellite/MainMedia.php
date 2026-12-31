<?php

namespace App\Services\Satellite;

use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Consent\ConsentLedger;
use App\Services\Federation\FederationClient;
use App\Services\Media\PersonalMediaFolder;
use App\Services\Media\Play\LivePlay;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane main-media: a helper box lists and plays the owner's own media library on the main box.
 *
 * The helper box asks the main box over the signed peer channel, under the owner's own-box link and
 * the grant "media_library: read" that the approval of the own box wrote. The main box answers for
 * the person the link names there and for no other person. Two requests exist:
 *   list   one folder of the library, in the shape the Media page lists
 *   play   a short-lived address for one file
 * The player of the helper box opens that address on the main box directly. The main box answers
 * the byte ranges itself. No file passes through the helper box.
 */
class MainMedia
{
    public const WIRE_PATH = '/api/federation/main-media';

    /** The kinds a listed item may have. */
    private const KINDS = ['folder', 'audio', 'video'];

    /** A tokened address path of the main box. */
    private const ADDRESS = '#^/sound/out/[A-Za-z0-9]{48}\z#';

    /** The most items one folder answer keeps. */
    private const ITEMS = 1000;

    /** The most files one spoken "play" sends to another box. */
    private const QUEUE = 100;

    public function __construct(
        private readonly FederationClient $client,
        private readonly PersonalMediaFolder $folder,
    ) {}

    // ── The helper box asks ──────────────────────────────────────────────────────────────────

    /**
     * What the Media page needs to offer the main box: its name, or null when
     * the person has no active own-box link.
     *
     * @return array{name: string}|null
     */
    public static function offer(?User $by): ?array
    {
        if ($by === null) {
            return null;
        }
        $link = app(OwnBox::class)->mainLink($by);

        return $link === null ? null : ['name' => (string) ($link->peer_name ?: __('Main box'))];
    }

    /**
     * One folder of the owner's library on the main box.
     *
     * @return array{0: int, 1: array<string, mixed>} [status, answer]
     */
    public function list(User $by, string $path): array
    {
        [$status, $answer] = $this->ask($by, ['op' => 'list', 'path' => $path]);
        if ($status !== 200) {
            return [$status, $answer];
        }
        $items = [];
        foreach (array_slice(is_array($answer['items'] ?? null) ? array_values($answer['items']) : [], 0, self::ITEMS) as $it) {
            if (! is_array($it) || ! is_string($it['name'] ?? null) || ! is_string($it['path'] ?? null) || ! in_array($it['kind'] ?? null, self::KINDS, true)) {
                continue;
            }
            $dir = $it['kind'] === 'folder';
            $items[] = ['art' => null, 'name' => mb_substr($it['name'], 0, 255), 'dir' => $dir, 'path' => mb_substr($it['path'], 0, 2000),
                'kind' => (string) $it['kind'], 'size' => ! $dir && is_int($it['size'] ?? null) ? $it['size'] : null];
        }

        return [200, ['path' => is_string($answer['path'] ?? null) ? mb_substr($answer['path'], 0, 2000) : '', 'items' => $items]];
    }

    /**
     * The address the player opens for one file. It is the main box's address as this box reaches it.
     *
     * @return array{0: int, 1: array<string, mixed>} [status, answer]
     */
    public function play(User $by, string $path): array
    {
        // A box with little memory asks for a picture it can show without a stop.
        $most = LivePlay::boxWidth();
        [$status, $answer, $base] = $this->ask($by, ['op' => 'play', 'path' => $path] + ($most === null ? [] : ['most' => $most]));
        if ($status !== 200) {
            return [$status, $answer];
        }
        $address = $answer['address'] ?? null;
        if (! is_string($address) || preg_match(self::ADDRESS, $address) !== 1 || ! in_array($answer['kind'] ?? null, ['audio', 'video'], true)) {
            return self::fault(502, 'no_answer');
        }

        return [200, ['address' => rtrim((string) $base, '/').$address.($most === null || $answer['kind'] !== 'video' ? '' : '?most='.$most), 'kind' => (string) $answer['kind'],
            'name' => is_string($answer['name'] ?? null) ? mb_substr($answer['name'], 0, 255) : basename($path),
            'expires_at' => is_string($answer['expires_at'] ?? null) ? mb_substr($answer['expires_at'], 0, 40) : null]
            + (is_numeric($answer['live'] ?? null) ? ['live' => (float) $answer['live']] : [])];
    }

    /**
     * One signed request to the main box under the person's own-box link. One try, a short wait.
     *
     * @return array{0: int, 1: array<string, mixed>, 2: ?string} [status, answer, the main box address]
     */
    private function ask(User $by, array $body): array
    {
        $link = app(OwnBox::class)->mainLink($by);
        if ($link === null) {
            return [...self::fault(403, 'not_owner'), null];
        }
        $peer = FederationPeer::query()->where('server_id', $link->peer_server_id)->first();
        if ($peer === null || ! $peer->isTrusted() || trim((string) $peer->url) === '') {
            return [...self::fault(504, 'no_answer'), null];
        }
        $timeout = max(1, (int) config('satellite.media.timeout_s', 8));
        try {
            $response = $this->client->post((string) $peer->url, self::WIRE_PATH, ['link' => (string) $link->wire_id] + $body, $timeout);
        } catch (\Throwable) {
            return [...self::fault(504, 'no_answer'), null];
        }
        $json = $response->json();
        if ($response->successful() && is_array($json) && ($json['state'] ?? null) === 'ok') {
            return [200, $json, (string) $peer->url];
        }
        $state = is_array($json) ? ($json['state'] ?? null) : null;

        return [...match (true) {
            $response->status() === 404 && $state === 'not_found' => self::fault(404, 'not_found'),
            $state === 'no_library' => self::fault(409, 'no_library'),
            in_array($state, ['no_link', 'not_own_box', 'not_covered'], true) => self::fault(403, 'refused'),
            default => self::fault(504, 'no_answer'),
        }, null];
    }

    /**
     * A refusal for the page: a text key and the English sentence.
     *
     * @return array{0: int, 1: array{state: string, message_key: string, message: string}}
     */
    private static function fault(int $status, string $state): array
    {
        $said = [
            'not_owner' => __('Only the owner of this box can open the main box media.'),
            'no_answer' => __('The main box did not answer. Try again later.'),
            'refused' => __('The main box did not allow this box to read your media library.'),
            'no_library' => __('No media library is connected on the main box.'),
            'not_found' => __('This file or folder is not in your library on the main box.'),
        ][$state];

        return [$status, ['state' => $state, 'message_key' => 'c_personal.mmb_'.$state, 'message' => $said]];
    }

    // ── The main box answers ─────────────────────────────────────────────────────────────────

    /**
     * One signed request from a box of the same person. The link must be an own-box link to this
     * node, and the person here must have let that box read the media library. Only that person's
     * library is read. Returns [status, answer].
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function receive(FederationPeer $peer, array $body): array
    {
        if (! OwnBox::ready()) {
            return [503, ['state' => 'not_ready']];
        }
        $wire = $body['link'] ?? null;
        $op = $body['op'] ?? null;
        $path = $body['path'] ?? '';
        if (! is_string($wire) || ! Str::isUuid($wire) || ! in_array($op, ['list', 'play'], true) || ! is_string($path) || mb_strlen($path) > 2000) {
            return [422, ['state' => 'invalid']];
        }
        $link = DB::table('peer_links')->where('wire_id', strtolower($wire))->where('peer_server_id', (string) $peer->server_id)->first();
        if ($link === null || $link->status !== 'active' || $link->direction !== 'incoming' || $link->target_id === null) {
            return [403, ['state' => 'no_link']];
        }
        if (! OwnBox::isOwnBox($link)) {
            return [403, ['state' => 'not_own_box']];
        }
        $owner = (string) $link->target_id;
        $grantee = ConsentLedger::party('person', null, (string) $peer->server_id);
        if (! app(ConsentLedger::class)->allowed($grantee, 'media_library', 'read', ConsentLedger::person($owner))) {
            return [403, ['state' => 'not_covered']];
        }
        if (User::query()->find($owner) === null) {
            return [403, ['state' => 'no_link']];
        }
        $root = $this->folder->root($owner);
        if ($root === null) {
            return [409, ['state' => 'no_library']];
        }
        $rel = trim(str_replace('\\', '/', $path), '/');

        return $op === 'list' ? $this->answerList($owner, $root, $rel) : $this->answerPlay($owner, $root, $rel, is_int($body['most'] ?? null) ? max(320, $body['most']) : null);
    }

    /**
     * A screen command of a turn that another box of the person sent. Files of this box are named so that the player there
     * reads them from this box: "main:" and the list, the first one plays and the others follow.
     *
     * @param  array{act: string, arg: string}  $act
     * @return array{act: string, arg: string}
     */
    public function screenAct(string $owner, array $act): array
    {
        $root = $this->folder->root($owner);
        $paths = [];
        if ($act['act'] === 'nav' && str_starts_with($act['arg'], '/workspace/music?play=screen')) {
            $queue = \Illuminate\Support\Facades\DB::table('music_queues')->where('room_key', 'screen:'.$owner)->value('items');
            $ids = array_slice(array_map('strval', (array) json_decode((string) $queue, true)), 0, self::QUEUE);
            $rows = \Illuminate\Support\Facades\DB::table('music_tracks')->where('user_id', $owner)->whereIn('id', $ids)->pluck('path', 'id');
            $paths = array_values(array_filter(array_map(fn ($id) => $rows[$id] ?? null, $ids)));
        } elseif ($act['act'] === 'media' && str_starts_with($act['arg'], 'mix:')) {
            // The list is made here already, without the locked libraries.
            return ['act' => 'media', 'arg' => 'main:'.substr($act['arg'], 4)];
        } elseif ($act['act'] === 'media' && preg_match('/^open:(audio|video):(.+)$/su', $act['arg'], $m) === 1) {
            // The files after it in the same folder follow, as they do in the player of this box.
            $folder = str_contains($m[2], '/') ? dirname($m[2]) : '';
            $all = $root === null ? [] : array_column(array_filter($this->folder->listing($root, $folder) ?? [], fn ($i) => $i['kind'] === $m[1]), 'path');
            $at = array_search($m[2], $all, true);
            $paths = $at === false ? [$m[2]] : array_slice($all, $at, self::QUEUE);
            $locked = $this->lockedCheck($owner);
            $paths = array_values(array_filter($paths, fn ($p) => ! $locked($p)));
        } else {
            return $act;
        }
        if ($root === null || $paths === []) {
            return $act;
        }

        return ['act' => 'media', 'arg' => 'main:'.json_encode(array_map(fn ($p) => ['path' => $p, 'name' => pathinfo($p, PATHINFO_FILENAME),
            'kind' => PersonalMediaFolder::playKind($p) ?? 'audio'], $paths), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
    }

    /** Is a path in a locked library of the person? The locked area is never open for another box. When the lock cannot be read, every path is locked. */
    private function lockedCheck(string $owner): \Closure
    {
        return rescue(fn () => app(\App\Services\Personal\Groupings::class)->mediaHiddenCheck($owner), fn () => fn (string $path): bool => true, false);
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function answerList(string $owner, string $root, string $rel): array
    {
        $items = $this->folder->listing($root, $rel);
        $locked = $this->lockedCheck($owner);
        if ($items !== null) {
            $items = $rel !== '' && $locked($rel) ? null : array_values(array_filter($items, fn ($i) => ! $locked($i['path'])));
        }

        return $items === null ? [404, ['state' => 'not_found']] : [200, ['state' => 'ok', 'path' => $rel, 'items' => $items]];
    }

    /**
     * The length of a film that this box changes while it plays on the other box. That film takes a start time (?at=).
     *
     * @return array{live?: float}
     */
    private function liveSeconds(string $file, ?int $most): array
    {
        $plan = app(LivePlay::class)->plan($file, $most);

        return $plan === null || $plan['direct'] ? [] : ['live' => $plan['seconds']];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function answerPlay(string $owner, string $root, string $rel, ?int $most = null): array
    {
        $file = $rel === '' ? null : $this->folder->resolve($root, $rel);
        $kind = $file !== null && is_file($file) ? PersonalMediaFolder::playKind($file) : null;
        if ($kind === null || $this->lockedCheck($owner)($rel)) {
            return [404, ['state' => 'not_found']];
        }
        $seconds = (int) round(max(0.01, (float) config('satellite.media.play_hours', 6)) * 3600);
        $token = $this->folder->outToken($owner, $rel, $seconds);

        return [200, ['state' => 'ok', 'address' => PersonalMediaFolder::OUT_PATH.$token, 'kind' => $kind, 'name' => basename($file),
            'expires_at' => now()->addSeconds($seconds)->toIso8601String()] + $this->liveSeconds($file, $most)];
    }
}
