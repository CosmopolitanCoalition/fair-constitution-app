<?php

namespace App\Services\Devices\Discovery;

use App\Services\Integrations\Integrations;

/**
 * Setup flow wave V2, lane connect (W-0781, design S7.2): 'Look for Home Assistant and devices on
 * my home network?' and 'Add a device by address'.
 *
 * scan()    asks the probe (DeviceProbe; NetworkProbe on a box, a fake in the tests), turns each
 *           answer into a card of a known recipe with the address filled in, and puts Home
 *           Assistant first. Answers that match no recipe are left out. Nothing is saved.
 * manual()  the path that always works: a typed address and a kind of device give the same card,
 *           with no network look at all.
 * The card holds only the recipe id, a name and the filled fields. The person saves it on the
 * connected services form, so the person who saved it owns it.
 */
class DeviceDiscovery
{
    /** How long one look may take, in seconds. */
    public const SECONDS = 3.0;

    /** The kinds of device a typed address may be, in the order the page lists them. */
    public const KINDS = ['home_assistant', 'hue', 'shelly', 'tasmota', 'wled', 'lg_webos', 'roku', 'sonos', 'kodi', 'musiccast', 'denon', 'upnp_renderer'];

    /** mDNS service type => recipe. */
    private const BY_SERVICE = [
        '_home-assistant._tcp' => 'home_assistant', '_hue._tcp' => 'hue', '_wled._tcp' => 'wled', '_shelly._tcp' => 'shelly',
        '_sonos._tcp' => 'sonos', '_xbmc-jsonrpc-h._tcp' => 'kodi',
    ];

    /** Words of an SSDP answer => recipe. The first match wins. */
    private const BY_SERVER = [
        'roku' => 'roku', 'sonos' => 'sonos', 'webos' => 'lg_webos', 'musiccast' => 'musiccast', 'yamaha' => 'musiccast',
        'denon' => 'denon', 'marantz' => 'denon', 'ipbridge' => 'hue', 'kodi' => 'kodi', 'mediarenderer' => 'upnp_renderer',
    ];

    private readonly DeviceProbe $probe;

    /** A test binds DeviceProbe to a fake. With no binding the box looks at its network. */
    public function __construct(?DeviceProbe $probe = null)
    {
        $this->probe = $probe ?? new NetworkProbe;
    }

    /** @return array{looked: bool, found: list<array<string, mixed>>} */
    public function scan(): array
    {
        $answers = rescue(fn () => $this->probe->look(self::SECONDS), [], false);
        $cards = [];
        foreach ((array) $answers as $answer) {
            $card = is_array($answer) ? $this->card($answer) : null;
            if ($card === null) {
                continue;
            }
            $key = $card['kind'].'|'.$card['address'];
            // One card per device. A later answer adds a port the first one lacked.
            if (isset($cards[$key])) {
                $cards[$key]['port'] ??= $card['port'];

                continue;
            }
            $cards[$key] = $card;
        }
        $found = array_values($cards);
        usort($found, fn ($a, $b) => [$a['kind'] !== 'home_assistant', array_search($a['kind'], self::KINDS, true), $a['address']]
            <=> [$b['kind'] !== 'home_assistant', array_search($b['kind'], self::KINDS, true), $b['address']]);

        return ['looked' => true, 'found' => array_map(fn ($c) => $this->fill($c), $found)];
    }

    /**
     * A card for a typed address. Gives null with the reason when the address or the kind is not
     * accepted.
     *
     * @return array{card: ?array<string, mixed>, error: ?string}
     */
    public function manual(string $address, string $kind): array
    {
        if (! in_array($kind, self::KINDS, true)) {
            return ['card' => null, 'error' => __('Choose the kind of device.')];
        }
        $address = trim($address);
        $port = null;
        if (preg_match('#^https?://#i', $address)) {
            $host = (string) parse_url($address, PHP_URL_HOST);
            $port = parse_url($address, PHP_URL_PORT);
            $address = $host;
        } elseif (preg_match('/^(.+):(\d{1,5})$/', $address, $m) && ! str_contains($m[1], ':')) {
            $address = $m[1];
            $port = (int) $m[2];
        }
        if (! self::addressShape($address) || ($port !== null && ($port < 1 || $port > 65535))) {
            return ['card' => null, 'error' => __('Type the address of the device on your home network, for example 192.168.1.50.')];
        }

        return ['card' => $this->fill(['kind' => $kind, 'address' => $address, 'port' => $port, 'name' => null, 'source' => 'typed']), 'error' => null];
    }

    /** True for an IPv4 address or a host name. A web address with a path is not one. */
    public static function addressShape(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return true;
        }

        return strlen($address) <= 253 && (bool) preg_match('/^(?=.{1,253}$)([A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?)(\.[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*$/', $address);
    }

    /** The recipe an answer belongs to, or null. */
    private function card(array $answer): ?array
    {
        $address = trim((string) ($answer['address'] ?? ''));
        if ($address === '' || ! self::addressShape($address)) {
            return null;
        }
        $kind = null;
        $source = (string) ($answer['source'] ?? '');
        if ($source === 'mdns') {
            $kind = self::BY_SERVICE[(string) ($answer['service'] ?? '')] ?? null;
        } elseif ($source === 'ssdp') {
            $words = strtolower((string) ($answer['server'] ?? ''));
            foreach (self::BY_SERVER as $word => $recipe) {
                if (str_contains($words, $word)) {
                    $kind = $recipe;
                    break;
                }
            }
        } elseif ($source === 'port' && (int) ($answer['port'] ?? 0) === 8123) {
            $kind = 'home_assistant';
        }
        if ($kind === null) {
            return null;
        }
        $port = isset($answer['port']) && is_numeric($answer['port']) ? (int) $answer['port'] : null;
        $name = isset($answer['name']) && is_string($answer['name']) ? mb_substr($answer['name'], 0, 80) : null;

        return ['kind' => $kind, 'address' => $address, 'port' => $port, 'name' => $name, 'source' => $source];
    }

    /** Adds the service name and the filled form fields of the recipe. */
    private function fill(array $card): array
    {
        $provider = Integrations::provider($card['kind']);
        $fields = [];
        $keys = array_column((array) ($provider['fields'] ?? []), 'key');
        if (in_array('base_url', $keys, true)) {
            $fields['base_url'] = 'http://'.$card['address'].':'.($card['port'] ?? 8123);
        }
        if (in_array('host', $keys, true)) {
            $fields['host'] = $card['address'];
        }
        if (in_array('port', $keys, true) && $card['port'] !== null) {
            $fields['port'] = (string) $card['port'];
        }

        return $card + ['service' => (string) ($provider['name'] ?? $card['kind']), 'fields' => $fields, 'setup_href' => '/connections/services/'.$card['kind'].'/setup'];
    }
}
