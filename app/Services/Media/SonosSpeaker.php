<?php

namespace App\Services\Media;

use App\Services\Node\BoxAddress;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Sonos speakers on the home network, over UPnP on port 1400. No account and no key.
 *
 * find()    the owner asks the box to look one time. The box opens port 1400 on each address of its own home
 *           network, asks the speakers that answer for the rooms, and keeps each room as a connection of the owner.
 *           The usual multicast look does not leave a container, so it is not used here.
 * status()  what each speaker does now: playing or paused, the title and the volume.
 * act()     play, pause, skip and volume. Speakers that play as a group obey one leader, so play, pause and skip go to it.
 * play()    puts a file at the end of the speaker's own queue and starts there. The songs that stand in the queue stay.
 */
class SonosSpeaker
{
    private const PORT = 1400;

    /** Seconds the grouping of the speakers is reused. */
    private const GROUP_SECONDS = 15;

    /** Service => control path. */
    private const PATHS = [
        'AVTransport' => '/MediaRenderer/AVTransport/Control',
        'RenderingControl' => '/MediaRenderer/RenderingControl/Control',
        'ZoneGroupTopology' => '/ZoneGroupTopology/Control',
    ];

    // ── Find ─────────────────────────────────────────────────────────────────────────────────

    /**
     * Look at the home network and keep every room as a connection of this person. A room that is connected already
     * gets its new address and keeps the name the person gave it.
     *
     * @return array{found: int, added: int, names: list<string>}|null null when the box does not know its home network
     */
    public function find(string $userId): ?array
    {
        $net = $this->network();
        if ($net === null) {
            return null;
        }
        $open = $this->answering(array_map(fn (int $n) => $net.$n, range(1, 254)));
        $rooms = [];
        $seen = [];
        foreach ($open as $ip) {
            if (isset($seen[$ip])) {
                continue;
            }
            foreach ($this->zones($ip, true) as $z) {
                // A speaker is taken only at an address that answered this box. An answer cannot point anywhere else.
                if (in_array($z['host'], $open, true)) {
                    $seen[$z['host']] = true;
                    if (! $z['hidden']) {
                        $rooms[$z['id']] = $z;
                    }
                }
            }
        }
        $rows = DB::table('user_integrations')->where('user_id', $userId)->where('provider', 'like', 'sonos%')->get(['id', 'provider', 'config']);
        $added = 0;
        foreach ($rooms as $z) {
            $row = $rows->first(function ($r) use ($z) {
                $c = json_decode((string) $r->config, true) ?: [];

                return ($c['_udn'] ?? null) === $z['id'] || (! isset($c['_udn']) && ($c['host'] ?? null) === $z['host']);
            });
            if ($row) {
                $config = ['host' => $z['host'], '_udn' => $z['id']] + (json_decode((string) $row->config, true) ?: []);
                DB::table('user_integrations')->where('id', $row->id)->update(['config' => json_encode($config), 'updated_at' => now()]);

                continue;
            }
            DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $userId, 'provider' => 'sonos.'.substr(md5($z['id']), 0, 8), 'enabled' => true,
                'config' => json_encode(['host' => $z['host'], '_udn' => $z['id'], '_label' => $z['name']]), 'created_at' => now(), 'updated_at' => now()]);
            $added++;
        }

        return ['found' => count($rooms), 'added' => $added, 'names' => array_values(array_column($rooms, 'name'))];
    }

    /** The first three numbers of the home network of the box ("192.168.1."), or null on a box with no private address. */
    private function network(): ?string
    {
        $host = (string) parse_url((string) BoxAddress::lan(), PHP_URL_HOST);
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false || preg_match('/^(10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)/', $host) !== 1) {
            return null;
        }

        return substr($host, 0, (int) strrpos($host, '.') + 1);
    }

    /**
     * The addresses that open port 1400. All are tried at the same time, for little more than one second.
     *
     * @param  list<string>  $ips
     * @return list<string>
     */
    protected function answering(array $ips): array
    {
        $wait = [];
        foreach ($ips as $ip) {
            $s = @stream_socket_client('tcp://'.$ip.':'.self::PORT, $no, $why, 0, STREAM_CLIENT_ASYNC_CONNECT | STREAM_CLIENT_CONNECT);
            if ($s !== false) {
                stream_set_blocking($s, false);
                $wait[$ip] = $s;
            }
        }
        $open = [];
        $until = microtime(true) + 1.2;
        while ($wait !== [] && microtime(true) < $until) {
            $read = null;
            $write = $failed = $wait;
            if (! @stream_select($read, $write, $failed, 0, 200000)) {
                continue;
            }
            foreach ($write + $failed as $ip => $s) {
                if (@stream_socket_get_name($s, true) !== false) {
                    $open[] = $ip;
                }
                fclose($s);
                unset($wait[$ip]);
            }
        }
        array_map('fclose', $wait);

        return $open;
    }

    // ── Status ───────────────────────────────────────────────────────────────────────────────

    /**
     * What each speaker does now. All are asked at the same time. One that does not answer has no state.
     *
     * @param  array<string, string>  $hosts  key => address
     * @return array<string, array{state: ?string, title: ?string, volume: ?int, group: bool, members: int}>
     */
    public function status(array $hosts): array
    {
        $zones = $hosts === [] ? [] : $this->zones((string) reset($hosts));
        $lead = array_map(fn (string $h) => $this->leader($h, $zones), $hosts);
        $answers = $hosts === [] ? [] : Http::pool(function (Pool $pool) use ($hosts, $lead) {
            $out = [];
            foreach ($hosts as $key => $host) {
                foreach ([['t', $lead[$key]['host'], 'AVTransport', 'GetTransportInfo', []], ['p', $lead[$key]['host'], 'AVTransport', 'GetPositionInfo', []], ['v', $host, 'RenderingControl', 'GetVolume', ['Channel' => 'Master']]] as [$as, $at, $service, $action, $args]) {
                    [$url, $head, $body] = self::envelope($at, $service, $action, $args);
                    $out[] = $pool->as($key.'|'.$as)->connectTimeout(1)->timeout(2)->withHeaders($head)->withBody($body, 'text/xml; charset="utf-8"')->post($url);
                }
            }

            return $out;
        });
        $read = function (string $key, string $tag) use ($answers): ?string {
            $r = $answers[$key] ?? null;

            return $r instanceof \Illuminate\Http\Client\Response && $r->successful() ? self::tag($r->body(), $tag) : null;
        };
        $out = [];
        foreach ($hosts as $key => $host) {
            $state = $read($key.'|t', 'CurrentTransportState');
            $volume = $read($key.'|v', 'CurrentVolume');
            $out[$key] = [
                'state' => match ($state) { null => null, 'PLAYING', 'TRANSITIONING' => 'playing', 'PAUSED_PLAYBACK' => 'paused', default => 'idle' },
                'title' => self::title((string) $read($key.'|p', 'TrackMetaData')),
                'volume' => is_numeric($volume) ? (int) $volume : null,
                'group' => $lead[$key]['members'] > 1, 'members' => $lead[$key]['members'],
            ];
        }

        return $out;
    }

    /**
     * "Artist - Title" from the details a speaker gives, or null. For a file of this box a speaker gives the random word
     * of its address as the title, so the box uses the name it kept when it sent the file.
     */
    private static function title(string $didl): ?string
    {
        $from = (string) self::tag($didl, 'res');
        if (str_contains($from, PersonalMediaFolder::OUT_PATH)) {
            return Cache::get(self::songKey($from));
        }
        $live = self::tag($didl, 'r:streamContent');
        $words = array_filter([self::tag($didl, 'dc:creator'), self::tag($didl, 'dc:title')]);

        return ($live ?: trim(implode(' - ', $words))) ?: null;
    }

    private static function songKey(string $url): string
    {
        return 'sonos:song:'.md5($url);
    }

    // ── Act and play ─────────────────────────────────────────────────────────────────────────

    /** One action. An empty string when it was done, else one sentence that says why not. */
    public function act(string $host, string $name, string $action, ?int $value = null): string
    {
        $at = in_array($action, ['play', 'pause', 'stop', 'next', 'previous'], true) ? $this->leader($host, $this->zones($host))['host'] : $host;
        [$service, $call, $args] = match ($action) {
            'play' => ['AVTransport', 'Play', ['Speed' => '1']],
            'pause' => ['AVTransport', 'Pause', []],
            'stop' => ['AVTransport', 'Stop', []],
            'next' => ['AVTransport', 'Next', []],
            'previous' => ['AVTransport', 'Previous', []],
            'volume' => ['RenderingControl', 'SetVolume', ['Channel' => 'Master', 'DesiredVolume' => (string) $value]],
            'volume_up', 'volume_down' => ['RenderingControl', 'SetRelativeVolume', ['Channel' => 'Master', 'Adjustment' => $action === 'volume_up' ? '5' : '-5']],
            'mute', 'unmute' => ['RenderingControl', 'SetMute', ['Channel' => 'Master', 'DesiredMute' => $action === 'mute' ? '1' : '0']],
        };

        return $this->call($at, $name, $service, $call, $args)[0];
    }

    /**
     * Put one file at the end of the queue of the speaker. $queue false also starts it. The songs that stood in the
     * queue before are not removed.
     */
    public function play(string $host, string $name, string $url, string $title, string $mime, bool $queue): string
    {
        $lead = $this->leader($host, $this->zones($host));
        $title = (string) preg_replace('/\.(mp3|flac|m4a|mp4|aac|ogg|oga|opus|wav)$/i', '', $title);
        $x = fn (string $s) => htmlspecialchars((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $s), ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE);
        $didl = '<DIDL-Lite xmlns="urn:schemas-upnp-org:metadata-1-0/DIDL-Lite/" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:upnp="urn:schemas-upnp-org:metadata-1-0/upnp/"><item id="-1" parentID="-1" restricted="1"><dc:title>'.$x($title)
            .'</dc:title><upnp:class>object.item.audioItem.musicTrack</upnp:class><res protocolInfo="http-get:*:'.$x($mime).':*">'.$x($url).'</res></item></DIDL-Lite>';
        [$said, $body] = $this->call($lead['host'], $name, 'AVTransport', 'AddURIToQueue', ['EnqueuedURI' => $url, 'EnqueuedURIMetaData' => $didl, 'DesiredFirstTrackNumberEnqueued' => '0', 'EnqueueAsNext' => '0']);
        if ($said === '') {
            Cache::put(self::songKey($url), $title, now()->addDay());
        }
        if ($said !== '' || $queue) {
            return $said;
        }
        $place = (string) (int) self::tag($body, 'FirstTrackNumberEnqueued');
        foreach ([['SetAVTransportURI', ['CurrentURI' => 'x-rincon-queue:'.$lead['id'].'#0', 'CurrentURIMetaData' => '']], ['Seek', ['Unit' => 'TRACK_NR', 'Target' => $place]], ['Play', ['Speed' => '1']]] as [$action, $args]) {
            [$said] = $this->call($lead['host'], $name, 'AVTransport', $action, $args);
            if ($said !== '') {
                return $said;
            }
        }

        return '';
    }

    // ── Calls ────────────────────────────────────────────────────────────────────────────────

    /**
     * The speakers of the house that this speaker knows, with the leader of each one.
     *
     * @return list<array{id: string, host: string, name: string, hidden: bool, leader: string, members: int}>
     */
    private function zones(string $host, bool $fresh = false): array
    {
        $key = 'sonos:zones:'.$host;
        if (! $fresh && is_array($kept = Cache::get($key))) {
            return $kept;
        }
        [$said, $body] = $this->call($host, '', 'ZoneGroupTopology', 'GetZoneGroupState', null);
        $xml = $said === '' ? @simplexml_load_string((string) self::tag($body, 'ZoneGroupState'), \SimpleXMLElement::class, LIBXML_NONET) : false;
        $out = [];
        foreach ($xml ? ($xml->xpath('//ZoneGroup') ?: []) : [] as $group) {
            $rows = [];
            foreach ($group->ZoneGroupMember as $m) {
                $rows[] = ['id' => (string) $m['UUID'], 'host' => (string) parse_url((string) $m['Location'], PHP_URL_HOST), 'name' => (string) $m['ZoneName'], 'hidden' => (string) $m['Invisible'] === '1', 'leader' => (string) $group['Coordinator']];
            }
            $members = count(array_filter($rows, fn ($r) => ! $r['hidden']));
            foreach ($rows as $r) {
                if (preg_match('/^RINCON_[A-Z0-9]+$/', $r['id'])) {
                    $out[] = $r + ['members' => max(1, $members)];
                }
            }
        }
        Cache::put($key, $out, self::GROUP_SECONDS);

        return $out;
    }

    /** @return array{id: string, host: string, members: int} the speaker that leads the group of this one; itself when it plays alone */
    private function leader(string $host, array $zones): array
    {
        $me = collect($zones)->firstWhere('host', $host);
        $lead = $me ? collect($zones)->firstWhere('id', $me['leader']) : null;
        $lead ??= $me;

        return ['id' => $lead['id'] ?? '', 'host' => $lead['host'] ?? $host, 'members' => $me['members'] ?? 1];
    }

    /** @return array{0: string, 1: string} the sentence of a fault (empty when it was done) and the answer */
    private function call(string $host, string $name, string $service, string $action, ?array $args): array
    {
        [$url, $head, $body] = self::envelope($host, $service, $action, $args);
        try {
            $r = Http::connectTimeout(2)->timeout(5)->withHeaders($head)->withBody($body, 'text/xml; charset="utf-8"')->post($url);
        } catch (\Throwable) {
            return [__('The :name did not answer.', ['name' => $name]), ''];
        }

        return [$r->successful() ? '' : __('The :name refused that.', ['name' => $name]), $r->body()];
    }

    /** @return array{0: string, 1: array<string, string>, 2: string} address, headers and body. $args null sends no InstanceID. */
    private static function envelope(string $host, string $service, string $action, ?array $args): array
    {
        $type = 'urn:schemas-upnp-org:service:'.$service.':1';
        $in = '';
        foreach ($args === null ? [] : ['InstanceID' => '0'] + $args as $k => $v) {
            $in .= "<$k>".htmlspecialchars((string) $v, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE)."</$k>";
        }

        return ['http://'.$host.':'.self::PORT.self::PATHS[$service], ['SOAPACTION' => '"'.$type.'#'.$action.'"'],
            '<?xml version="1.0" encoding="utf-8"?><s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" s:encodingStyle="http://schemas.xmlsoap.org/soap/encoding/"><s:Body><u:'.$action.' xmlns:u="'.$type.'">'.$in.'</u:'.$action.'></s:Body></s:Envelope>'];
    }

    /** The text of one element, with its marks read. */
    private static function tag(string $xml, string $tag): ?string
    {
        return preg_match('#<'.preg_quote($tag, '#').'(?:\s[^>]*)?>(.*?)</'.preg_quote($tag, '#').'>#su', $xml, $m) ? html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8') : null;
    }
}
