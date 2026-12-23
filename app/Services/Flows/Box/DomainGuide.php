<?php

namespace App\Services\Flows\Box;

use App\Services\Credentials\DomainAssets;
use App\Services\Credentials\Domains\CertificateIssuer;
use App\Services\Credentials\Domains\DnsTxtLookup;
use App\Services\Credentials\Domains\NoAcmeIssuer;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Node\PublicAccess;
use App\Services\Reach\NetworkCheck;

/**
 * W-0498, operator order 2026-12-23: the services of the own-domain guide (resources/flows/own-domain.json).
 * Each write is the act of the page Addresses and domains (DomainAssets), with the same owner right.
 *
 *   domain.owners       (read) who the person may add a domain for
 *   domain.add          puts the name on the list of that owner. A name that is on it already counts as done.
 *   domain.records      (read) the exact records to make at the DNS page of the domain
 *   domain.check        looks the first record up once
 *   domain.certificate  asks for the certificate of a proved domain
 *   domain.next         (read) what the box does next: certificate, site, mail
 *
 * Practice: the sample record is found and no certificate service is asked (sample()). No lookup leaves the box.
 */
final class DomainGuide
{
    public const PAGE = '/settings/domains';

    public function __construct(private readonly DomainAssets $domains) {}

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        return match ($id) {
            'domain.owners' => $this->owners($holder),
            'domain.add' => $this->add($holder, $payload),
            'domain.records' => $this->records($holder, (array) ($payload['answers'] ?? [])),
            'domain.check' => $this->check($holder, $payload),
            'domain.certificate' => $this->certificate($holder, $payload),
            'domain.next' => $this->next($holder, (array) ($payload['answers'] ?? [])),
        };
    }

    private function owners(FlowHolder $holder): array
    {
        $items = [];
        foreach ($this->domains->ready() ? $this->domains->owners($holder->user) : [] as $o) {
            $items[] = ['id' => (string) $o['id'], 'name' => (string) $o['label'], 'keep' => ['type' => (string) $o['type']],
                'line' => ['key' => $o['type'] === 'user' ? 'dm_owner_me' : 'dm_owner_item', 'args' => ['name' => (string) $o['label']]]];
        }

        return ['status' => 'read', 'items' => $items, 'lines' => $items === [] ? [['key' => 'dm_not_ready']] : []];
    }

    private function add(FlowHolder $holder, array $p): array
    {
        [$type, $owner, $name] = [(string) ($p['owner_type'] ?? ''), (string) ($p['owner_id'] ?? ''), (string) ($p['name'] ?? '')];
        $domain = $this->domains->cleanDomain($name);
        if ($this->row($holder, $type, $domain) === null) {
            $error = $this->domains->add($holder->user, $type, $owner, $name);
            if ($error !== null) {
                return ['status' => 'refused', 'reason' => $error];
            }
        }

        return ['status' => 'accepted', 'words' => __('The domain :name is on your list. The next step proves that it is yours.', ['name' => $domain])];
    }

    private function records(FlowHolder $holder, array $answers): array
    {
        $row = $this->mine($holder, $answers);
        if ($row === null) {
            return ['status' => 'read', 'records' => [], 'lines' => [['key' => 'dm_no_domain']]];
        }
        $name = (string) $row['name'];
        // A DNS page that adds the domain by itself takes the first part only. It is known for a name of two parts.
        $short = fn (string $host): ?string => substr_count($name, '.') === 1 && str_ends_with($host, '.'.$name) ? substr($host, 0, -strlen('.'.$name)) : ($host === $name ? '@' : null);
        $out = [];
        foreach (array_filter(['proof' => $row['record'], 'certificate' => $row['delegation']]) as $about => $r) {
            $out[] = ['about' => $about, 'type' => (string) ($r['type'] ?? 'CNAME'), 'host' => (string) $r['host'], 'value' => (string) $r['value'], 'short' => $short((string) $r['host'])];
        }
        [$web, $line] = $this->web($name);
        if ($web !== null) {
            $out[] = $web + ['about' => 'site', 'host' => $name, 'short' => $short($name)];
        }

        return ['status' => 'read', 'domain' => $name, 'proved' => $row['state'] === 'verified', 'records' => $out, 'lines' => [$line]];
    }

    private function check(FlowHolder $holder, array $p): array
    {
        $row = $this->mine($holder, ['owner' => ['type' => $p['owner_type'] ?? ''], 'name' => ['name' => $p['name'] ?? '']]);
        if ($row === null) {
            return ['status' => 'refused', 'reason' => __('Put the domain on your list first.')];
        }
        $r = $this->sample($row, fn () => $this->domains->verify($holder->user, (string) $row['id']));

        return $r['ok'] ? ['status' => 'accepted', 'words' => __('The record is there. The domain is yours on this box.')] : ['status' => 'refused', 'reason' => (string) $r['message']];
    }

    private function certificate(FlowHolder $holder, array $p): array
    {
        $answers = ['owner' => ['type' => $p['owner_type'] ?? ''], 'name' => ['name' => $p['name'] ?? '']];
        $row = $this->mine($holder, $answers);
        if ($row === null) {
            return ['status' => 'refused', 'reason' => __('Put the domain on your list first.')];
        }
        $error = $this->sample($row, fn () => $this->domains->requestCertificate($holder->user, (string) $row['id']));
        if ($error !== null) {
            return ['status' => 'refused', 'reason' => $error];
        }

        return ['status' => 'accepted', 'words' => self::issued($this->mine($holder, $answers))
            ? __('The certificate is on this box. The box renews it by itself.')
            : __('The request is saved. The certificate comes when the certificate service answers.')];
    }

    /** What happens next, one line for each part: certificate, site, mail. */
    private function next(FlowHolder $holder, array $answers): array
    {
        $row = $this->mine($holder, $answers);
        if ($row === null) {
            return ['status' => 'read', 'lines' => [['key' => 'dm_no_domain']]];
        }
        $args = ['domain' => (string) $row['name']];

        return ['status' => 'read', 'lines' => $row['state'] !== 'verified'
            ? [['key' => 'dm_next_wait', 'args' => $args]]
            : [['key' => self::issued($row) ? 'dm_next_cert_on' : 'dm_next_cert_wait', 'args' => $args], ['key' => 'dm_next_site', 'args' => $args], ['key' => 'dm_next_mail', 'args' => $args]]];
    }

    /**
     * The web address of the domain. A tunnel makes its own record. A box with an address of its own
     * needs one A record. Without a way in, the reach guide comes first.
     *
     * @return array{0: ?array<string, string>, 1: array{key: string, args?: array<string, string>}}
     */
    private function web(string $name): array
    {
        $access = app(PublicAccess::class)->row();
        if (($access->method ?? null) === 'tunnel') {
            return [null, ['key' => 'dm_web_tunnel', 'args' => ['domain' => $name]]];
        }
        if (($access->method ?? null) === 'address') {
            $ip = filter_var((string) $access->public_host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ?: $this->publicIp();

            return $ip === null ? [null, ['key' => 'dm_web_own', 'args' => ['domain' => $name]]] : [['type' => 'A', 'value' => $ip], ['key' => 'dm_web_record']];
        }

        return [null, ['key' => 'dm_web_none']];
    }

    /** The public address of the home, as the newest network check saw it. */
    private function publicIp(): ?string
    {
        foreach ((array) (app(NetworkCheck::class)->latest()['checks'] ?? []) as $r) {
            if (($r['reason'] ?? null) === 'public_found' && filter_var($r['params']['address'] ?? null, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                return (string) $r['params']['address'];
            }
        }

        return null;
    }

    private function mine(FlowHolder $holder, array $answers): ?array
    {
        return $this->row($holder, (string) ($answers['owner']['type'] ?? ''), $this->domains->cleanDomain((string) ($answers['name']['name'] ?? '')));
    }

    private function row(FlowHolder $holder, string $ownerType, ?string $domain): ?array
    {
        foreach ($domain === null ? [] : $this->domains->list($holder->user) as $d) {
            if ($d['name'] === $domain && $d['can_manage'] && $d['owner']['type'] === $ownerType) {
                return $d;
            }
        }

        return null;
    }

    private static function issued(?array $row): bool
    {
        return array_filter((array) ($row['certificates'] ?? []), fn ($c) => $c['state'] === CertificateIssuer::ISSUED) !== [];
    }

    /** Practice: the sample record answers the lookup and no certificate service is asked. A real run asks for real. */
    private function sample(array $row, \Closure $act): mixed
    {
        if (! Rehearsal::open()) {
            return $act();
        }
        $value = (string) ($row['record']['value'] ?? '');
        $fakes = [CertificateIssuer::class => new NoAcmeIssuer, DnsTxtLookup::class => new class($value) implements DnsTxtLookup
        {
            public function __construct(private readonly string $value) {}

            public function txt(string $host): ?array
            {
                return [$this->value];
            }
        }];
        $before = array_map(fn () => null, $fakes);
        foreach ($fakes as $abstract => $fake) {
            $before[$abstract] = app()->getBindings()[$abstract] ?? null;
            app()->instance($abstract, $fake);
        }
        try {
            return $act();
        } finally {
            foreach ($before as $abstract => $binding) {
                app()->offsetUnset($abstract);
                if ($binding !== null) {
                    app()->bind($abstract, $binding['concrete'], $binding['shared']);
                }
            }
        }
    }
}
