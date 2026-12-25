<?php

namespace App\Services\Flows\Box;

use App\Services\Credentials\DomainAssets;
use App\Services\Credentials\Domains\CertificateServiceSettings;
use App\Services\Federation\BrokerCredentialService;
use App\Services\Federation\CertGrantLedger;
use App\Services\Federation\CertGrantStore;
use App\Services\Federation\DnsKeyIntake;
use App\Services\Federation\MeshCertRequests;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Node\TlsSites;
use App\Support\ReaderLanguage;

/**
 * W-0498, W-0824: the services of the box-certificates guide (resources/flows/box-certificates.json).
 * The owner of a box sets its certificate service, stores the DNS key of a domain, gives another box
 * the right to a name, asks for the certificate of this box's own name, and renews. Each act is the
 * act of the page Names and certificates or of a console command, with the owner right (BoxOwner).
 *
 *   cert.state    (read) the service, the DNS key, the names with a certificate, the rights received
 *   cert.service  saves the certificate service: none, test or real, the contact address, the zone
 *   cert.console  (read) the page of the DNS provider where the key is made, and the help document
 *   cert.key      stores the DNS key of a domain. The key is a sealed value of the step: it goes to
 *                 the store of the box, never into the run or an answer.
 *   cert.boxes    (read) the trusted boxes a right can go to
 *   cert.grant    signs the right of one box to one name and sends it to that box (mesh:cert-grant)
 *   cert.request  asks for the certificate of one name of this box and installs it (mesh:request-cert)
 *   cert.renew    renews the certificates of this box that end soon (mesh:renew-certs)
 *
 * How the code gives names (the row text of W-0824 says each box holds its own key): one box holds
 * the DNS key of the domain. Each other box holds a signed right to one name and its own
 * certificate key. This guide follows the code.
 *
 * Practice: the service choice is written inside the rehearsal and rolled back. The key store, the
 * grant record and the certificate folder are files, so practice writes none of them and asks no
 * box and no provider: those acts answer with a sample answer.
 */
final class CertificateGuide
{
    public const PAGE = '/operator/dns';

    public const SAMPLE_BOX = 'sample-box';

    /** The page of the DNS provider where a person makes a key. */
    public const CONSOLE = 'https://dash.cloudflare.com/profile/api-tokens';

    public function __construct(private readonly CertificateServiceSettings $service) {}

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        $owner = BoxOwner::is($holder);
        if ($id === 'cert.state') {
            return $this->state($owner);
        }
        if (! $owner) {
            return in_array($id, ['cert.boxes', 'cert.console'], true)
                ? ['status' => 'read', 'items' => [], 'records' => [], 'lines' => [['key' => 'bc_owner_only']]]
                : ['status' => 'refused', 'reason' => __('Only the owner of this box changes its certificates.')];
        }

        return match ($id) {
            'cert.service' => $this->saveService($payload),
            'cert.console' => ['status' => 'read', 'service' => 'cloudflare', 'console' => self::CONSOLE, 'help' => SetupHelp::href('cloudflare'), 'video' => SetupHelp::video('cloudflare'),
                'records' => [], 'lines' => [['key' => 'bc_key_rights']]],
            'cert.key' => $this->key($payload),
            'cert.boxes' => $this->boxes(),
            'cert.grant' => $this->grant($payload),
            'cert.request' => $this->request($payload),
            'cert.renew' => $this->renew(),
        };
    }

    private function state(bool $owner): array
    {
        $s = $this->service->state();
        $lines = $owner ? [] : [['key' => 'bc_owner_only']];
        $lines[] = ['key' => 'bc_service_'.$s['authority'], 'args' => ['zone' => $s['zone'], 'email' => $owner ? $s['email'] : '']];
        if ($s['authority'] !== 'off') {
            $lines[] = $s['key'] ? ['key' => 'bc_key_kept', 'args' => ['domain' => (string) $s['key_domain']]] : ['key' => 'bc_key_missing', 'args' => ['zone' => $s['zone']]];
        }
        if ($owner && ! Rehearsal::open()) {
            $names = array_values(array_unique(array_map(fn ($p) => (string) $p['name'], array_filter(app(TlsSites::class)->pairs(), fn ($p) => $p['source'] === 'mesh'))));
            $lines[] = $names === [] ? ['key' => 'bc_names_none'] : ['key' => 'bc_names', 'args' => ['names' => ReaderLanguage::list(array_slice($names, 0, 10))]];
            $rights = array_slice(app(CertGrantStore::class)->fqdns(), 0, 10);
            if ($rights !== []) {
                $lines[] = ['key' => 'bc_rights', 'args' => ['names' => ReaderLanguage::list($rights)]];
            }
        }

        return ['status' => 'read', 'may_act' => $owner, 'offer_practice' => ! $owner, 'lines' => $lines];
    }

    private function saveService(array $p): array
    {
        $authority = (string) ($p['authority'] ?? '');
        $error = $this->service->save($authority, (string) ($p['email'] ?? ''), (string) ($p['zone'] ?? ''));
        if ($error !== null) {
            return ['status' => 'refused', 'reason' => $error];
        }
        if (! Rehearsal::open()) {
            $this->service->overlay();
        }

        return ['status' => 'accepted', 'words' => match ($authority) {
            'off' => __('Saved. This box asks no certificate authority.'),
            'real' => __('Saved. This box asks the real certificate authority.'),
            default => __('Saved. This box asks the test service. A browser shows a warning for a test certificate.'),
        }];
    }

    private function key(array $p): array
    {
        $domain = strtolower(trim((string) ($p['domain'] ?? ''), " \t\n\r."));
        if (Rehearsal::open()) {
            return trim((string) ($p['token'] ?? '')) === '' || $domain === ''
                ? ['status' => 'refused', 'reason' => __('Give the domain and paste the key.')]
                : ['status' => 'accepted', 'words' => __('Practice: no key is stored. A real run stores the key sealed on this box.')];
        }
        $error = app(DnsKeyIntake::class)->store($domain, (string) ($p['token'] ?? ''));

        return $error !== null ? ['status' => 'refused', 'reason' => $error]
            : ['status' => 'accepted', 'words' => __('The DNS key of :domain is stored sealed on this box. Nobody sees it again.', ['domain' => $domain])];
    }

    private function boxes(): array
    {
        $rows = Rehearsal::open() ? [['server_id' => self::SAMPLE_BOX, 'name' => __('Sample box')]] : app(DomainAssets::class)->boxes();
        $items = [];
        foreach (array_slice($rows, 0, 20) as $b) {
            $items[] = ['id' => (string) $b['server_id'], 'name' => (string) $b['name'], 'line' => ['key' => 'bc_box_item', 'args' => ['name' => (string) $b['name']]]];
        }

        return ['status' => 'read', 'items' => $items, 'lines' => $items === [] ? [['key' => 'bc_boxes_none']] : []];
    }

    private function grant(array $p): array
    {
        [$domain, $label, $fqdn] = $this->name($p);
        if ($fqdn === null) {
            return ['status' => 'refused', 'reason' => __('Give the domain and the first part of the name, for example example.org and home.')];
        }
        $box = (string) ($p['box'] ?? '');
        if ($box === '') {
            return ['status' => 'refused', 'reason' => __('Choose the box that gets the name.')];
        }
        if (Rehearsal::open()) {
            return ['status' => 'accepted', 'words' => __('Practice: the sample box now has the right to the name :name. Nothing was sent.', ['name' => $fqdn])];
        }
        $said = app(CertGrantLedger::class)->deliver($domain, $label, $box);

        return $said !== null ? ['status' => 'refused', 'reason' => $said]
            : ['status' => 'accepted', 'words' => __('That box now holds the right to the name :name. It asks for its certificate by itself, or with this guide on that box.', ['name' => $fqdn])];
    }

    private function request(array $p): array
    {
        [$domain, $label, $fqdn] = $this->name($p);
        if ($fqdn === null) {
            return ['status' => 'refused', 'reason' => __('Give the domain and the first part of the name, for example example.org and home.')];
        }
        $target = trim((string) ($p['target'] ?? ''));
        if ($target !== '' && filter_var($target, FILTER_VALIDATE_IP) === false) {
            return ['status' => 'refused', 'reason' => __('Give the address of this box as numbers, for example 192.0.2.10, or leave it empty.')];
        }
        if (Rehearsal::open()) {
            return ['status' => 'accepted', 'words' => __('Practice: a sample certificate for :name is in place. Nothing was asked.', ['name' => $fqdn])];
        }
        // A box that holds the DNS key of the domain writes the record itself. Another box asks the box that holds the key.
        $local = app(BrokerCredentialService::class)->has($domain);
        // With no service chosen the broker runs its offline stub: it would write the DNS record and install a certificate that no browser trusts.
        if ($local && $this->service->state()['authority'] === 'off' && config('cga.broker.acme.provider') !== 'lego') {
            return ['status' => 'refused', 'reason' => __('This box has no certificate service. The owner of the box sets one in the guide Certificates of this box.')];
        }
        $r = app(MeshCertRequests::class)->request($domain, $label, ['target' => $target === '' ? null : $target, 'local' => $local]);

        return $r['ok'] ? ['status' => 'accepted', 'words' => __('The certificate for :name is on this box. The box renews it by itself.', ['name' => $fqdn])]
            : ['status' => 'refused', 'reason' => (string) $r['message']];
    }

    private function renew(): array
    {
        if (Rehearsal::open()) {
            return ['status' => 'accepted', 'words' => __('Practice: no certificate of the sample box ends soon.')];
        }
        $r = app(MeshCertRequests::class)->renewDue();
        if ($r['failed'] > 0) {
            return ['status' => 'refused', 'reason' => trans_choice('{1} :failed of :due certificate was not renewed. The old certificate stays in use. The box tries again each night.|[2,*] :failed of :due certificates were not renewed. The old certificates stay in use. The box tries again each night.', (int) $r['due'], ['failed' => $r['failed'], 'due' => $r['due']])];
        }

        return ['status' => 'accepted', 'words' => $r['due'] === 0
            ? __('No certificate of this box ends soon. The box checks each night.')
            : trans_choice('{1} :n certificate was renewed.|[2,*] :n certificates were renewed.', (int) $r['renewed'], ['n' => $r['renewed']])];
    }

    /** @return array{0: string, 1: string, 2: ?string} the domain, the label and the full name, or null when one part is not a name */
    private function name(array $p): array
    {
        $domain = strtolower(trim((string) ($p['domain'] ?? ''), " \t\n\r."));
        $label = strtolower(trim((string) ($p['label'] ?? ''), " \t\n\r."));
        $ok = preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/', $domain) === 1
            && preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $label) === 1 && TlsSites::isName($label.'.'.$domain);

        return [$domain, $label, $ok ? $label.'.'.$domain : null];
    }
}
