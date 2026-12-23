<?php

namespace App\Services\Monitoring;

use App\Services\Integrations\Integrations;

/**
 * Work row W-0849: one network device the box watches by itself over SNMP: a router, a switch, an
 * access point, a printer or another box. The connection holds the address of the device and its
 * community word (the read password of SNMP). The box only reads.
 */
class SnmpDevice
{
    /** The one device of a connection, and the front of the ids of its ports. */
    public const SELF = 'device';

    private const DESCR = '1.3.6.1.2.1.1.1.0';

    private const NAME = '1.3.6.1.2.1.1.5.0';

    private const SERVICES = '1.3.6.1.2.1.1.7.0';

    private const FORWARDING = '1.3.6.1.2.1.4.1.0';

    private const PORT = '1.3.6.1.2.1.2.2.1.';

    private const PORT_NAME = '1.3.6.1.2.1.31.1.1.1.1';

    /** The port type of a loopback, which is no real port. */
    private const LOOPBACK = 24;

    /** The reader of a saved connection, or a plain sentence when its address cannot be used. */
    public static function client(array $config, ?string $secret): SnmpClient|string
    {
        $host = trim((string) ($config['host'] ?? ''));
        $port = trim((string) ($config['port'] ?? '')) ?: '161';
        $plain = trim($host, '[]');
        if (! preg_match('/^[A-Za-z0-9]([A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$/', $host) && ! filter_var($plain, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return __('The address is not allowed.');
        }
        $url = 'http://'.(str_contains($plain, ':') ? "[$plain]" : $plain);
        if (! ctype_digit($port) || (int) $port < 1 || (int) $port > 65535 || ! Integrations::safeUrl($url)) {
            return __('The address is not allowed.');
        }

        return new SnmpClient($plain, (int) $port, trim((string) $secret) ?: 'public', max(0.1, (float) config('monitoring.snmp_timeout', 2)), max(1, (int) config('monitoring.snmp_tries', 3)));
    }

    /**
     * What the device says of itself and of its ports, in the shape NetworkState writes.
     *
     * "complete" is false when the device answered and then fell silent while its ports were read.
     *
     * @return array{items: list<array{id: string, name: string, model: ?string, mac: ?string, online: bool, kind: string, uplink: ?string}>, complete: bool}
     *
     * @throws SnmpSilent when it gives no answer
     */
    public static function read(SnmpClient $snmp, string $fallback): array
    {
        $said = $snmp->get([self::DESCR, self::NAME, self::SERVICES, self::FORWARDING]);
        $name = self::text($said[self::NAME] ?? '', 100) ?: $fallback;
        $layers = (int) ($said[self::SERVICES] ?? 0);
        $kind = ($layers & 4) !== 0 && (int) ($said[self::FORWARDING] ?? 0) === 1 ? 'gateway' : (($layers & 2) !== 0 ? 'switch' : 'other');
        $out = [['id' => self::SELF, 'name' => $name, 'model' => self::text($said[self::DESCR] ?? '', 60) ?: null, 'mac' => null, 'online' => true, 'kind' => $kind, 'uplink' => null]];
        $most = max(1, (int) config('monitoring.snmp_ports', 128));
        try {
            $wanted = $snmp->column(self::PORT.'7', $most);
            $state = $snmp->column(self::PORT.'8', $most);
            $types = $snmp->column(self::PORT.'3', $most);
            $macs = $snmp->column(self::PORT.'6', $most);
            $names = $snmp->column(self::PORT_NAME, $most) + $snmp->column(self::PORT.'2', $most);
        } catch (SnmpSilent) {
            return ['items' => $out, 'complete' => false];
        }
        foreach ($state as $n => $up) {
            // A port the owner turned off is no fault, and a loopback is no port.
            if ((int) ($wanted[$n] ?? 1) !== 1 || (int) ($types[$n] ?? 0) === self::LOOPBACK) {
                continue;
            }
            $mac = (string) ($macs[$n] ?? '');
            $out[] = ['id' => self::SELF.':port:'.$n, 'name' => mb_substr((self::text($names[$n] ?? '', 60) ?: (string) $n).' on '.$name, 0, 120), 'model' => null,
                'mac' => strlen($mac) === 6 ? implode(':', str_split(bin2hex($mac), 2)) : null, 'online' => (int) $up === 1, 'kind' => 'port', 'uplink' => self::SELF];
        }

        return ['items' => $out, 'complete' => true];
    }

    /** One test read. @return array{ok: bool, message: string} */
    public static function check(array $config, ?string $secret): array
    {
        $snmp = self::client($config, $secret);
        if (is_string($snmp)) {
            return ['ok' => false, 'message' => $snmp];
        }
        try {
            $said = $snmp->get([self::NAME, self::DESCR]);
        } catch (SnmpSilent) {
            return ['ok' => false, 'message' => self::silent()];
        }
        $name = self::text($said[self::NAME] ?? '', 100);

        return ['ok' => true, 'message' => $name !== '' ? __('Connected. The device is named :name.', ['name' => $name]) : __('Connected.')];
    }

    public static function silent(): string
    {
        return __('The device did not answer. Check its address, that SNMP is on in it, and the community word.');
    }

    private static function text(int|string $value, int $most): string
    {
        return mb_substr(trim((string) preg_replace('/[^\P{C}]+/u', ' ', mb_scrub((string) $value, 'UTF-8'))), 0, $most);
    }
}
