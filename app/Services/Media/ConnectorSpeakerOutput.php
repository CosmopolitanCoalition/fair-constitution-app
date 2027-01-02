<?php

namespace App\Services\Media;

use App\Services\Integrations\DeviceActions;
use App\Services\Integrations\Integrations;
use App\Services\Node\SelfAddress;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Speaker output over the services a person connected. No vendor library is used.
 *
 * Two sources are read:
 *   Home Assistant   every media_player entity is a speaker. An entity that plays together with
 *                    others (group_members) is a speaker group. Calls go to the media_player services.
 *   A device the person connected directly (a connector template in the group "devices") that
 *                    has a play or a pause action. Calls go through DeviceActions by role. A device whose
 *                    template has the role play_media also plays a chosen file, with no Home Assistant.
 *                    A Sonos speaker also says what it plays and keeps a queue (SonosSpeaker).
 *
 * The list of Home Assistant speakers is kept for a few seconds, so a page and its strip do not
 * ask the home hub twice in a row. A call to a speaker drops the kept list. For the same time after it
 * a new list is kept for two seconds only: a TV reports its new level late, so a list read at once can hold the old one.
 */
class ConnectorSpeakerOutput implements SpeakerOutput
{
    /** Seconds one read of the Home Assistant speaker list is reused. */
    private const REUSE_SECONDS = 20;

    /** Seconds a list is reused when a speaker was changed a moment ago. */
    private const CHANGED_SECONDS = 2;

    /** The media_player service for each action. */
    private const HA_SERVICES = [
        'play' => 'media_play', 'pause' => 'media_pause', 'stop' => 'media_stop', 'next' => 'media_next_track', 'previous' => 'media_previous_track',
        'volume' => 'volume_set', 'volume_up' => 'volume_up', 'volume_down' => 'volume_down', 'mute' => 'volume_mute', 'unmute' => 'volume_mute',
    ];

    /** The connector template role for each action. */
    private const DEVICE_ROLES = [
        'play' => 'play', 'pause' => 'pause', 'stop' => 'stop', 'next' => 'next', 'previous' => 'previous',
        'volume' => 'set_volume', 'volume_up' => 'volume_up', 'volume_down' => 'volume_down', 'mute' => 'mute', 'unmute' => 'unmute',
    ];

    public function __construct(private readonly Integrations $integrations, private readonly DeviceActions $devices, private readonly SonosSpeaker $sonos) {}

    public function connected(string $userId): bool
    {
        // The row is read alone. The token of the service is opened only when a call is made.
        $home = DB::table('user_integrations')->where('user_id', $userId)->where('provider', 'home_assistant')->where('enabled', true)->exists();

        return $home || $this->direct($userId, false) !== [];
    }

    public function speakers(string $userId): array
    {
        return array_merge($this->homeAssistant($userId), $this->direct($userId));
    }

    public function find(string $userId, string $spoken): ?array
    {
        $want = self::clean($spoken);
        if ($want === '') {
            return null;
        }
        $all = $this->speakers($userId);
        // An exact name wins over a name that only contains the words.
        foreach ($all as $s) {
            if (self::clean((string) $s['name']) === $want) {
                return $s;
            }
        }
        // Whole words only: "it" is not the kitchen.
        foreach ($all as $s) {
            if (\App\Services\Flows\Spoken\SpokenScript::holds(self::clean((string) $s['name']), $want)) {
                return $s;
            }
        }

        return null;
    }

    public function byId(string $userId, string $speakerId): ?array
    {
        foreach ($this->speakers($userId) as $s) {
            if ($s['id'] === $speakerId) {
                return $s;
            }
        }

        return null;
    }

    /** The speaker with this id. A speaker connected directly is not asked for its state here: an order needs its name only. */
    private function named(string $userId, string $speakerId): ?array
    {
        return str_starts_with($speakerId, 'device:') ? collect($this->direct($userId, false))->firstWhere('id', $speakerId) : $this->byId($userId, $speakerId);
    }

    /** The address of a Sonos speaker that this person may use now, or null for any other speaker. */
    private function sonosHost(string $userId, string $speakerId): ?string
    {
        $key = str_starts_with($speakerId, 'device:') ? substr($speakerId, 7) : '';
        if (Integrations::base($key) !== 'sonos') {
            return null;
        }
        $host = (string) ($this->integrations->load($userId, $key)['config']['host'] ?? '');

        return $host !== '' && Integrations::safeUrl('http://'.$host) ? $host : null;
    }

    public function act(string $userId, string $speakerId, string $action, ?int $value = null): string
    {
        if (! in_array($action, self::ACTIONS, true)) {
            return __('That is not something a speaker can do.');
        }
        $speaker = $this->named($userId, $speakerId);
        if ($speaker === null) {
            return __('That speaker was not found.');
        }
        if ($action === 'volume' && $value === null) {
            return __('Say a volume from 0 to 100.');
        }
        $value = $value === null ? null : max(0, min(100, $value));
        if (($host = $this->sonosHost($userId, $speakerId)) !== null) {
            return $this->sonos->act($host, (string) $speaker['name'], $action, $value);
        }
        if (str_starts_with($speakerId, 'device:')) {
            // The device is found again by its name, in the form the device lookup compares.
            $named = DeviceActions::plainName((string) $speaker['name']);
            $said = $this->devices->run($userId, $named, self::DEVICE_ROLES[$action], $action === 'volume' ? $value : null);

            return $said ?? __('That speaker was not found.');
        }
        $data = match ($action) {
            'volume' => ['volume_level' => round($value / 100, 2)],
            'mute' => ['is_volume_muted' => true],
            'unmute' => ['is_volume_muted' => false],
            default => [],
        };

        return $this->service($userId, self::HA_SERVICES[$action], ['entity_id' => substr($speakerId, 3)] + $data, (string) $speaker['name']);
    }

    public function playMedia(string $userId, string $speakerId, string $url, string $title, bool $queue = false): string
    {
        $speaker = $this->named($userId, $speakerId);
        if ($speaker === null) {
            return __('That speaker was not found.');
        }
        if (($host = $this->sonosHost($userId, $speakerId)) !== null && ! SelfAddress::isThisMachine($url)) {
            return $this->sonos->play($host, (string) $speaker['name'], $url, $title, self::mime($title), $queue);
        }
        if (str_starts_with($speakerId, 'device:')) {
            // A direct speaker opens one address at a time. It keeps no queue of this box.
            if ($queue) {
                return __('The :name takes one file at a time.', ['name' => $speaker['name']]);
            }
            if (SelfAddress::isThisMachine($url)) {
                return __('The :name cannot open a file at this address of the box. Open Statecraft at the home-network address of the box and try again.', ['name' => $speaker['name']]);
            }

            return $this->devices->playFile($userId, substr($speakerId, 7), $url, $title, self::mime($title));
        }
        // Home Assistant takes the call and the speaker then opens the address itself, so a wrong address is silent.
        if (SelfAddress::isThisMachine($url)) {
            return __('The :name cannot open a file at this address of the box. Open Statecraft at the home-network address of the box and try again.', ['name' => $speaker['name']]);
        }
        $data = ['entity_id' => substr($speakerId, 3), 'media_content_id' => $url, 'media_content_type' => 'music'];
        if ($queue) {
            $data['enqueue'] = 'add';
        }

        // A file added to the queue changes no speaker in the list, so the kept list stays.
        return $this->service($userId, 'play_media', $data, (string) $speaker['name'], $queue);
    }

    /** The sound type a speaker is told, from the ending of the file name. */
    private static function mime(string $title): string
    {
        return match (strtolower(pathinfo($title, PATHINFO_EXTENSION))) {
            'flac' => 'audio/flac', 'm4a', 'mp4', 'aac' => 'audio/mp4', 'ogg', 'oga', 'opus' => 'audio/ogg', 'wav' => 'audio/wav',
            default => 'audio/mpeg',
        };
    }

    /** One call to a Home Assistant media_player service. */
    private function service(string $userId, string $service, array $data, string $name, bool $keepList = false): string
    {
        $client = $this->integrations->client($userId, 'home_assistant');
        if (! $client) {
            return __('Home Assistant is not connected.');
        }
        try {
            $ok = $client->post('/api/services/media_player/'.$service, $data)->successful();
        } catch (\Throwable) {
            return __('Home Assistant did not answer.');
        }
        if (! $keepList) {
            Cache::forget(self::cacheKey($userId));
            Cache::put(self::cacheKey($userId).':changed', true, self::REUSE_SECONDS);
        }

        return $ok ? '' : __('The :name refused that.', ['name' => $name]);
    }

    /** @return list<array<string, mixed>> the media_player entities of the person's Home Assistant */
    private function homeAssistant(string $userId): array
    {
        $kept = Cache::get(self::cacheKey($userId));
        if (is_array($kept)) {
            return $kept;
        }
        $client = $this->integrations->client($userId, 'home_assistant');
        if (! $client) {
            return [];
        }
        try {
            $states = $client->timeout(4)->get('/api/states')->json();
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach (is_array($states) ? $states : [] as $s) {
            $entity = (string) ($s['entity_id'] ?? '');
            if (! str_starts_with($entity, 'media_player.') || ($s['state'] ?? '') === 'unavailable') {
                continue;
            }
            $a = is_array($s['attributes'] ?? null) ? $s['attributes'] : [];
            $members = is_array($a['group_members'] ?? null) ? count($a['group_members']) : 1;
            $state = (string) ($s['state'] ?? '');
            $out[] = [
                'id' => 'ha:'.$entity,
                'name' => (string) ($a['friendly_name'] ?? substr($entity, 13)),
                'source' => 'Home Assistant',
                'group' => $members > 1,
                'members' => max(1, $members),
                'state' => in_array($state, ['playing', 'paused', 'off'], true) ? $state : 'idle',
                'volume' => is_numeric($a['volume_level'] ?? null) ? (int) round(((float) $a['volume_level']) * 100) : null,
                'title' => trim(implode(' - ', array_filter([(string) ($a['media_artist'] ?? ''), (string) ($a['media_title'] ?? '')]))) ?: null,
            ];
            if (count($out) >= 200) {
                break;
            }
        }
        usort($out, fn ($x, $y) => strcasecmp($x['name'], $y['name']));
        Cache::put(self::cacheKey($userId), $out, Cache::has(self::cacheKey($userId).':changed') ? self::CHANGED_SECONDS : self::REUSE_SECONDS);

        return $out;
    }

    /** @return list<array<string, mixed>> the directly connected devices that can play or pause */
    private function direct(string $userId, bool $ask = true): array
    {
        $out = [];
        $sonos = [];
        foreach ($this->devices->devices($userId) as $d) {
            $roles = array_column($d['template']['actions'] ?? [], 'role');
            if (! in_array('play', $roles, true) && ! in_array('pause', $roles, true)) {
                continue;
            }
            $out[] = ['id' => 'device:'.$d['key'], 'name' => $d['name'], 'source' => (string) $d['template']['name'],
                'group' => false, 'members' => 1, 'state' => null, 'volume' => null, 'title' => null];
            if (Integrations::base($d['key']) === 'sonos') {
                $out[array_key_last($out)]['name'] = trim((string) ($d['config']['_label'] ?? '')) ?: $d['name'];
                if ($ask && ($host = $this->sonosHost($userId, 'device:'.$d['key'])) !== null) {
                    $sonos['device:'.$d['key']] = $host;
                }
            }
        }
        $now = $sonos === [] ? [] : $this->sonos->status($sonos);

        return array_map(fn (array $s) => ($now[$s['id']] ?? []) + $s, $out);
    }

    private static function cacheKey(string $userId): string
    {
        return 'mdp:speakers:'.$userId;
    }

    /** A name as it is compared: lower case, no marks, without "the" and without the word speaker. */
    public static function clean(string $name): string
    {
        $lex = \App\Services\Assistant\Voice\CommandWords::current();
        $s = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[^\p{L}\p{M}\p{N} ]+/u', ' ', mb_strtolower($name))));

        return $lex->withoutTail('media_speaker_words', $lex->withoutLead('the_my', $s));
    }
}
