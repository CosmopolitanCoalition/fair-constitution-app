<?php

namespace App\Services\Credentials\Domains;

use App\Models\InstanceSettings;
use App\Services\Federation\BrokerCredentialService;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * W-0498, W-0824 - the certificate service of this box, set by the owner of the box on a page or
 * in a guide. Before this class the four values were settings of the machine only.
 *
 * The owner chooses one of three:
 *   off   the box asks no certificate authority. A request is saved and waits.
 *   test  the box asks the test service of the certificate authority. A browser shows a warning
 *         for such a certificate. The real limit of the authority is not used.
 *   real  the box asks the real certificate authority.
 * With test or real the owner gives a contact address for the authority and the zone in which
 * the box answers certificate challenges (AcmeDelegation).
 *
 * The values are kept in the settings row of the box (instance_settings.infra_overrides, key
 * "certificate_service"). overlay() puts them over the configuration at the start of each request,
 * so every reader of cga.own_domains.acme and cga.broker.acme sees them with no change. A box with
 * no saved choice keeps the values of the machine settings. No key is kept here: the DNS key of
 * the zone stays in the store of BrokerCredentialService.
 */
class CertificateServiceSettings
{
    public const KEY = 'certificate_service';

    public const CHOICES = ['off', 'test', 'real'];

    /** The real address of the certificate authority. The test address is LegoCertificateIssuer::STAGING. */
    public const REAL = 'https://acme-v02.api.letsencrypt.org/directory';

    public function ready(): bool
    {
        return Schema::hasTable('instance_settings') && Schema::hasColumn('instance_settings', 'infra_overrides');
    }

    /**
     * The saved choice, or null when the owner has not chosen on this box.
     *
     * @param  array<string,mixed>|null  $stored  the stored overrides when the caller has read them already
     */
    public function saved(?array $stored = null): ?array
    {
        try {
            $all = $stored ?? InstanceSettings::current()->infra_overrides;
        } catch (Throwable) {
            return null;
        }
        $row = is_array($all) ? ($all[self::KEY] ?? null) : null;
        if (! is_array($row) || ! in_array($row['authority'] ?? null, self::CHOICES, true)) {
            return null;
        }

        return ['authority' => (string) $row['authority'], 'email' => (string) ($row['email'] ?? ''), 'zone' => (string) ($row['zone'] ?? '')];
    }

    /**
     * What the page and the guide show. It holds no key: only whether the box holds one for the zone.
     *
     * @return array{ready: bool, authority: string, email: string, zone: string, from: string, key: bool, key_domain: ?string}
     */
    public function state(): array
    {
        $saved = $this->saved();
        $acme = (array) config('cga.own_domains.acme', []);
        $provider = (string) ($acme['provider'] ?? 'none');
        $server = trim((string) ($acme['server'] ?? ''));
        $authority = $saved['authority'] ?? ($provider !== 'lego' ? 'off' : ($server === '' || $server === LegoCertificateIssuer::STAGING ? 'test' : 'real'));
        $zone = $saved['zone'] ?? strtolower(trim((string) ($acme['delegate_zone'] ?? ''), " \t\n\r."));
        $keyDomain = $zone === '' ? null : $this->keyDomain($zone);

        return [
            'ready' => $this->ready(),
            'authority' => $authority,
            'email' => $saved['email'] ?? trim((string) ($acme['email'] ?? '')),
            'zone' => $zone,
            // page: the owner chose here. machine: the values come from the settings of the machine. none: nothing is set.
            'from' => $saved !== null ? 'page' : ($provider === 'lego' ? 'machine' : 'none'),
            'key' => $keyDomain !== null,
            'key_domain' => $keyDomain,
        ];
    }

    /** Saves the choice of the owner. Returns a message when refused. */
    public function save(string $authority, ?string $email, ?string $zone): ?string
    {
        if (! $this->ready()) {
            return __('This box cannot store the certificate service yet. Run the database update first.');
        }
        if (! in_array($authority, self::CHOICES, true)) {
            return __('Choose the test service, the real service, or no service.');
        }
        $email = trim((string) $email);
        $zone = strtolower(trim((string) $zone, " \t\n\r."));
        if ($authority !== 'off') {
            if ($email === '' || strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                return __('Give a contact address for the certificate authority, for example admin@example.org.');
            }
            if (strlen($zone) > 253 || preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/', $zone) !== 1) {
                return __('Give the zone for certificate challenges as a domain name, for example example.org.');
            }
        }
        $settings = InstanceSettings::current();
        $all = is_array($settings->infra_overrides) ? $settings->infra_overrides : [];
        $all[self::KEY] = ['authority' => $authority, 'email' => $authority === 'off' ? '' : $email, 'zone' => $authority === 'off' ? '' : $zone];
        $settings->infra_overrides = $all;
        $settings->save();

        return null;
    }

    /** Removes the choice. The box uses the settings of the machine again. */
    public function clear(): void
    {
        if (! $this->ready()) {
            return;
        }
        $settings = InstanceSettings::current();
        $all = is_array($settings->infra_overrides) ? $settings->infra_overrides : [];
        unset($all[self::KEY]);
        $settings->infra_overrides = $all === [] ? null : $all;
        $settings->save();
    }

    /** Puts the saved choice over the configuration. A box with no choice, or with no database yet, changes nothing. */
    public function overlay(?array $stored = null): void
    {
        $saved = $this->saved($stored);
        if ($saved === null) {
            return;
        }
        if ($saved['authority'] === 'off') {
            // Both readers: a machine setting for the box's own name must not go on asking an authority.
            config(['cga.own_domains.acme.provider' => 'none', 'cga.broker.acme.provider' => 'none']);

            return;
        }
        $real = $saved['authority'] === 'real';
        config([
            'cga.own_domains.acme.provider' => 'lego',
            'cga.own_domains.acme.email' => $saved['email'],
            'cga.own_domains.acme.delegate_zone' => $saved['zone'],
            'cga.own_domains.acme.server' => $real ? self::REAL : '',
            // The certificate of the box's own name in the mesh comes from the same service.
            'cga.broker.acme.provider' => 'lego',
            'cga.broker.acme.email' => $saved['email'],
            'cga.broker.acme.staging' => ! $real,
        ]);
    }

    /** The stored DNS key that covers the zone: the key of the zone itself or of a domain above it. Only its domain name. */
    private function keyDomain(string $zone): ?string
    {
        $best = null;
        try {
            foreach (app(BrokerCredentialService::class)->domains() as $domain) {
                $domain = strtolower((string) $domain);
                if (($zone === $domain || str_ends_with($zone, '.'.$domain)) && ($best === null || strlen($domain) > strlen($best))) {
                    $best = $domain;
                }
            }
        } catch (Throwable) {
            return null;
        }

        return $best;
    }
}
