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
 * The manage-domain guide (resources/flows/manage-domain.json, wave Q): the acts of the same page that the
 * first guide left to the page. Each is spoken as well, so a person does them by voice.
 *
 *   domain.mine         (read) the domains the person may change
 *   domain.boxes        (read) for "host": the trusted boxes that do not host the domain yet. For "stop": the boxes that host it.
 *   domain.host         lets a trusted box host a proved domain (DomainAssets::grantBox)
 *   domain.unhost       ends that right of one box (DomainAssets::revokeBox)
 *   domain.alias        sets or clears the short name of a holder (AddressBook::setAlias)
 *   domain.remove       removes a domain with its certificates, its boxes and its addresses (DomainAssets::remove)
 *   domain.after        (read) where the domain stands now
 *
 * Practice: the sample record is found and no certificate service is asked (sample()). No lookup leaves the box.
 * In the manage-domain guide practice offers one sample domain and one sample box. Hosting and removing write
 * files on a real box, so in practice they answer with a sample answer after the same checks of the values.
 */
final class DomainGuide
{
    public const PAGE = '/settings/domains';

    /** The one domain and the one box of a practice run of the manage-domain guide. */
    public const SAMPLE_ID = 'sample-domain';

    public const SAMPLE_NAME = 'sample-domain.example';

    public const SAMPLE_BOX = 'sample-box';

    /** The sample box that hosts the sample domain already, so the practice run can stop it. */
    public const SAMPLE_HOST = 'sample-box-two';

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
            'domain.mine' => $this->mineList($holder),
            'domain.boxes' => $this->boxes($holder, (array) ($payload['answers'] ?? [])),
            'domain.host' => $this->host($holder, $payload),
            'domain.unhost' => $this->unhost($holder, $payload),
            'domain.alias' => $this->alias($holder, $payload),
            'domain.remove' => $this->remove($holder, $payload),
            'domain.after' => $this->after($holder, (array) ($payload['answers'] ?? [])),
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

        $now = $this->mine($holder, $answers);
        if (self::issued($now)) {
            return ['status' => 'accepted', 'words' => __('The certificate is on this box. The box renews it by itself.')];
        }
        // The request waits. The person hears why, in words they can act on.
        if (! Rehearsal::open() && app(\App\Services\Credentials\Domains\CertificateServiceSettings::class)->state()['authority'] === 'off') {
            return ['status' => 'accepted', 'waits' => 'service', 'words' => __('The request is saved. This box has no certificate service yet. The owner of the box sets one in the guide Certificates of this box. Then ask again.')];
        }
        $note = trim((string) (((array) ($now['certificates'] ?? []))[0]['note'] ?? ''));

        return ['status' => 'accepted', 'waits' => 'answer', 'words' => $note !== '' ? $note : __('The request is saved. The certificate comes when the certificate service answers.')];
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

    /** The domains the person may change, at most twenty. */
    private function mineList(FlowHolder $holder): array
    {
        $items = [];
        foreach ($this->managed($holder) as $d) {
            $items[] = ['id' => (string) $d['id'], 'name' => (string) $d['name'], 'keep' => ['state' => (string) $d['state']],
                'line' => ['key' => $d['state'] === 'verified' ? 'md_domain_proved' : 'md_domain_open', 'args' => ['name' => (string) $d['name']]]];
        }

        return ['status' => 'read', 'items' => array_slice($items, 0, 20), 'lines' => $items === [] ? [['key' => 'md_no_domain']] : []];
    }

    private function boxes(FlowHolder $holder, array $answers): array
    {
        $row = $this->byId($holder, (string) ($answers['domain']['id'] ?? ''));
        if ($row === null) {
            return ['status' => 'read', 'items' => [], 'lines' => [['key' => 'md_no_domain']]];
        }
        $stop = ($answers['job']['value'] ?? null) === 'stop';
        $hosts = array_column((array) $row['boxes'], 'name', 'server_id');
        $rows = [];
        if ($stop) {
            foreach ($hosts as $id => $name) {
                $rows[] = ['server_id' => (string) $id, 'name' => (string) ($name ?? __('A box'))];
            }
        } else {
            $all = Rehearsal::open() ? [['server_id' => self::SAMPLE_BOX, 'name' => __('Sample box')]] : $this->domains->boxes();
            $rows = array_values(array_filter($all, fn ($b) => ! array_key_exists((string) $b['server_id'], $hosts)));
        }
        $items = [];
        foreach (array_slice($rows, 0, 20) as $b) {
            $items[] = ['id' => (string) $b['server_id'], 'name' => (string) $b['name'], 'line' => ['key' => 'md_box_item', 'args' => ['name' => (string) $b['name']]]];
        }
        $none = $stop ? 'md_boxes_none_stop' : ($row['state'] === 'verified' ? 'md_boxes_none_host' : 'md_not_proved');

        return ['status' => 'read', 'items' => $items, 'lines' => $items === [] || (! $stop && $row['state'] !== 'verified') ? [['key' => $none, 'args' => ['name' => (string) $row['name']]]] : []];
    }

    private function host(FlowHolder $holder, array $p): array
    {
        [$row, $box] = [$this->byId($holder, (string) ($p['domain_id'] ?? '')), (string) ($p['box'] ?? '')];
        if ($row === null) {
            return ['status' => 'refused', 'reason' => __('This domain is not yours.')];
        }
        if ($box === '') {
            return ['status' => 'refused', 'reason' => __('Choose the box that hosts the domain.')];
        }
        $error = $row['id'] === self::SAMPLE_ID ? ($box === self::SAMPLE_BOX ? null : __('That box is not a trusted box of this box.'))
            : $this->domains->grantBox($holder->user, (string) $row['id'], $box);

        return $error !== null ? ['status' => 'refused', 'reason' => $error]
            : ['status' => 'accepted', 'words' => __('That box may now host :name. It gets its own certificate when it next checks. The private key of this box stays here.', ['name' => (string) $row['name']])];
    }

    private function unhost(FlowHolder $holder, array $p): array
    {
        [$row, $box] = [$this->byId($holder, (string) ($p['domain_id'] ?? '')), strtolower((string) ($p['box'] ?? ''))];
        if ($row === null) {
            return ['status' => 'refused', 'reason' => __('This domain is not yours.')];
        }
        $grant = null;
        foreach ((array) $row['boxes'] as $b) {
            if ((string) $b['server_id'] === $box) {
                $grant = (string) $b['id'];
            }
        }
        if ($grant === null) {
            return ['status' => 'refused', 'reason' => __('That box no longer hosts this domain.')];
        }
        $error = $row['id'] === self::SAMPLE_ID ? null : $this->domains->revokeBox($holder->user, (string) $row['id'], $grant);

        return $error !== null ? ['status' => 'refused', 'reason' => $error]
            : ['status' => 'accepted', 'words' => __('That box no longer hosts :name. It removes its certificate for the name when it next checks.', ['name' => (string) $row['name']])];
    }

    private function alias(FlowHolder $holder, array $p): array
    {
        $alias = trim((string) ($p['alias'] ?? ''));
        $error = app(\App\Services\Address\AddressBook::class)->setAlias($holder->user, (string) ($p['owner_type'] ?? ''), (string) ($p['owner_id'] ?? ''), $alias === '' ? null : $alias);

        return $error !== null ? ['status' => 'refused', 'reason' => $error]
            : ['status' => 'accepted', 'words' => $alias === '' ? __('The short name is cleared.') : __('The short name is saved.')];
    }

    private function remove(FlowHolder $holder, array $p): array
    {
        $row = $this->byId($holder, (string) ($p['domain_id'] ?? ''));
        if ($row === null) {
            return ['status' => 'refused', 'reason' => __('This domain is not yours.')];
        }
        $error = $row['id'] === self::SAMPLE_ID ? null : $this->domains->remove($holder->user, (string) $row['id']);

        return $error !== null ? ['status' => 'refused', 'reason' => $error]
            : ['status' => 'accepted', 'words' => __('The domain :name is removed from this box, with its certificates. Your records at the DNS page stay until you remove them there.', ['name' => (string) $row['name']])];
    }

    private function after(FlowHolder $holder, array $answers): array
    {
        $id = (string) ($answers['domain']['id'] ?? '');
        if ($id === '') {
            return ['status' => 'read', 'lines' => [['key' => 'md_after_alias']]];
        }
        $row = $this->byId($holder, $id);
        if ($row === null || (($answers['remove']['status'] ?? null) === 'accepted')) {
            return ['status' => 'read', 'lines' => [['key' => 'md_after_gone']]];
        }
        $n = count((array) $row['boxes']);
        if ($row['id'] === self::SAMPLE_ID) {
            $n += (($answers['host']['status'] ?? null) === 'accepted' ? 1 : 0) - (($answers['stop']['status'] ?? null) === 'accepted' ? 1 : 0);
        }

        return ['status' => 'read', 'lines' => [['key' => $n === 0 ? 'md_after_here' : 'md_after_boxes', 'args' => ['name' => (string) $row['name'], 'n' => $n]]]];
    }

    /** @return list<array<string, mixed>> the domains the person acts for. Practice: the one sample domain. */
    private function managed(FlowHolder $holder): array
    {
        if (Rehearsal::open()) {
            return [['id' => self::SAMPLE_ID, 'name' => self::SAMPLE_NAME, 'state' => 'verified', 'can_manage' => true, 'certificates' => [],
                'boxes' => [['id' => 'sample-right', 'server_id' => self::SAMPLE_HOST, 'name' => __('Second sample box'), 'expires_at' => null]]]];
        }

        return array_values(array_filter($this->domains->list($holder->user), fn ($d) => $d['can_manage']));
    }

    private function byId(FlowHolder $holder, string $id): ?array
    {
        foreach ($id === '' ? [] : $this->managed($holder) as $d) {
            if ((string) $d['id'] === $id) {
                return $d;
            }
        }

        return null;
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
