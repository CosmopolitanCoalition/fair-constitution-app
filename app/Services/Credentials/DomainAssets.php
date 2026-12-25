<?php

namespace App\Services\Credentials;

use App\Models\User;
use App\Services\Credentials\Domains\AcmeDelegation;
use App\Services\Credentials\Domains\CertificateIssuer;
use App\Services\Credentials\Domains\DnsTxtLookup;
use App\Services\Credentials\Domains\NoAcmeIssuer;
use App\Services\Credentials\Domains\SystemDnsTxtLookup;
use App\Services\Node\ReachDocument;
use App\Support\AddressText;
use App\Support\CredentialVault;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0498 - own domains and their certificates, kept as owned credentials (operator ruling 2026-12-12).
 *
 * A domain is a credential of type "domain". Its owner is a person, a household, an organization
 * or the community of this node. The owner proves the domain by publishing one TXT record. A
 * grant in credential_grants lets a chosen box host the domain. The grantee is the box, and the
 * one use is "host". A certificate is a credential of type "certificate" for one domain. Its
 * private key is the sealed secret. No method of this class returns that key.
 *
 * A certificate request goes to the CertificateIssuer bound in the container. With none bound the
 * node has no ACME service: the request is recorded with the state "needs_acme" and no outside
 * call is made. The DNS check goes to the DnsTxtLookup bound in the container, or to the resolver
 * of this machine.
 *
 * Certificates by challenge delegation (wave O): the holder publishes one more record, a CNAME
 * that hands the certificate challenge to a zone of the mesh (AcmeDelegation). The issuer then
 * gets a certificate with a key made on this box. renewDue() asks again before a certificate
 * ends. When the verification record is removed, the domain is no longer verified, its
 * certificates are revoked, and the box stops serving it (DomainHosting).
 */
class DomainAssets
{
    /** The one use a box is granted on a domain. */
    public const HOST_USE = 'host';

    /** The grantee type of a box in credential_grants. The id is the box id of a trusted peer. */
    public const BOX_GRANTEE = 'node';

    /** The TXT record that proves a domain: this label before the domain, and this text before the code. */
    public const VERIFY_LABEL = '_cga-verify';

    public const VERIFY_PREFIX = 'cga-domain-verify=';

    /** A date this many days ahead, or nearer, is flagged "soon". */
    public const SOON_DAYS = 30;

    /** The note on a listed domain that another holder proved first. */
    private const TAKEN_NOTE = 'Another owner has already verified this domain on this box.';

    /** The most boxes one domain is granted to. */
    private const MAX_BOXES = 20;

    /** A certificate in this state is no longer used: the verification record of its domain was removed. */
    public const REVOKED = 'revoked';

    /** The most certificates one scheduled run asks for again. */
    private const MAX_RENEW = 20;

    /** The most certificates kept for one domain. */
    private const MAX_CERTIFICATES = 10;

    /** The most stored items one account holds. The credentials page uses the same limit. */
    private const MAX_ROWS = 100;

    private const CHUNK = 200;

    private ?bool $ready = null;

    public function __construct(
        private readonly AssetOwners $owners,
        private readonly CredentialAccess $access,
        private readonly ReachDocument $reach,
    ) {}

    public function ready(): bool
    {
        return $this->ready ??= Schema::hasTable('credential_assets') && Schema::hasTable('user_secrets') && Schema::hasTable('credential_grants');
    }

    /** A domain name in its stored form, or null when the text is not a domain a holder can own. */
    public function cleanDomain(?string $text): ?string
    {
        $domain = AddressText::chain($text);
        if ($domain === null || ! str_contains($domain, '.')) {
            return null;
        }
        $labels = explode('.', $domain);
        $last = end($labels);
        if (ctype_digit($last)) {
            return null;
        }
        // A name inside the mesh tree is a place, not an own domain.
        foreach ((array) config('cga.reach.mesh_roots', []) as $root) {
            $root = strtolower(trim((string) $root, '.'));
            if ($root !== '' && ($domain === $root || str_ends_with($domain, '.'.$root))) {
                return null;
            }
        }
        $tree = $this->reach->treeName();
        if ($tree !== null) {
            $places = explode('.', $tree);
            if ($last === end($places)) {
                return null;
            }
        }

        return $domain;
    }

    /** The holders this person can add a domain for. */
    public function owners(User $by): array
    {
        return $this->owners->managed($by);
    }

    /**
     * The trusted boxes a domain can be granted to.
     *
     * @return list<array{server_id: string, name: string}>
     */
    public function boxes(): array
    {
        $out = [];
        foreach ($this->reach->pinnedPeers() as $id => $peer) {
            if ($peer['trusted']) {
                $out[] = ['server_id' => (string) $id, 'name' => $peer['name'] ?? ((string) parse_url($peer['url'], PHP_URL_HOST) ?: __('Box'))];
            }
        }

        return $out;
    }

    /** Adds a domain for a holder. The domain is not verified yet. Returns a message when refused. */
    public function add(User $by, string $ownerType, string $ownerId, string $name, ?string $renewsAt = null): ?string
    {
        if (! $this->ready()) {
            return __('This box is not ready for domains yet.');
        }
        if (! $this->owners->manages($by, $ownerType, $ownerId)) {
            return __('You cannot add a domain for that owner.');
        }
        $domain = $this->cleanDomain($name);
        if ($domain === null) {
            return __('Enter a domain name you own, for example example.org.');
        }
        $renews = $this->date($renewsAt);
        if ($renews === null && trim((string) $renewsAt) !== '') {
            return __('Enter the renewal date as a date.');
        }
        // A domain that a holder has proved is taken. A name nobody has proved yet stays open, so a
        // person who only lists a name does not keep its real owner out.
        if (DB::table('credential_assets')->where('domain_key', $domain)->exists()) {
            return __('That domain is already listed on this box.');
        }
        $listed = DB::table('credential_assets as a')->join('user_secrets as s', 's.id', '=', 'a.credential_id')
            ->where('a.asset_type', 'domain')->where('a.domain', $domain)->where('s.owner_type', $ownerType)->where('s.owner_id', $ownerId)->exists();
        if ($listed) {
            return __('That domain is already on the list of this owner.');
        }
        $uid = (string) $by->id;
        if (DB::table('user_secrets')->where('user_id', $uid)->count() >= self::MAX_ROWS) {
            return __('You hold too many stored items. Remove one first.');
        }

        $id = (string) Str::uuid();
        $token = bin2hex(random_bytes(20));
        try {
            DB::transaction(function () use ($id, $uid, $ownerType, $ownerId, $domain, $token, $renews) {
                DB::table('user_secrets')->insert(CredentialVault::seal($ownerType, $ownerId, $id, $token) + [
                    'id' => $id, 'user_id' => $uid, 'name' => $this->rowName('Domain', $domain, $id), 'provider' => 'domain',
                    'owner_type' => $ownerType, 'owner_id' => $ownerId, 'kind' => CredentialAccess::ASSET_KIND,
                    'credential_type' => 'domain', 'details' => json_encode(['domain' => $domain]),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                DB::table('credential_assets')->insert([
                    // domain_key is set when the domain is proved. It holds the name for one holder.
                    'credential_id' => $id, 'asset_type' => 'domain', 'domain' => $domain, 'domain_key' => null,
                    'state' => 'unverified', 'verify_token' => $token, 'renews_at' => $renews,
                    'flag' => $this->flagFor($renews), 'flagged_at' => $this->flagFor($renews) === null ? null : now(),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            });
        } catch (QueryException) {
            return __('That domain is already listed on this box.');
        }
        $this->access->log((object) ['id' => $id], $uid, 'add', 'ok', null, 'domain');

        return null;
    }

    /** Changes the renewal date the holder keeps for a domain. An empty text clears it. */
    public function setRenewal(User $by, string $id, ?string $renewsAt): ?string
    {
        $row = $this->managedRow($by, $id, 'domain');
        if ($row === null) {
            return __('This domain is not yours.');
        }
        $renews = $this->date($renewsAt);
        if ($renews === null && trim((string) $renewsAt) !== '') {
            return __('Enter the renewal date as a date.');
        }
        $flag = $this->flagFor($renews);
        DB::table('credential_assets')->where('credential_id', $row->credential_id)->update([
            'renews_at' => $renews, 'flag' => $flag, 'flagged_at' => $flag === null ? null : now(), 'updated_at' => now(),
        ]);

        return null;
    }

    /**
     * The TXT record the holder publishes to prove the domain.
     *
     * @return array{type: string, host: string, value: string}
     */
    public function record(object $row): array
    {
        return ['type' => 'TXT', 'host' => self::VERIFY_LABEL.'.'.$row->domain, 'value' => self::VERIFY_PREFIX.$row->verify_token];
    }

    /**
     * Looks the TXT record up once and saves the result.
     *
     * @return array{ok: bool, result: string, message: string} result is verified, missing, taken, no_answer or refused
     */
    public function verify(User $by, string $id): array
    {
        $row = $this->managedRow($by, $id, 'domain');
        if ($row === null) {
            return ['ok' => false, 'result' => 'refused', 'message' => __('This domain is not yours.')];
        }
        $found = $this->check($row);
        $this->access->log((object) ['id' => $row->credential_id], (string) $by->id, 'verify', 'ok', null, $found ?? 'no answer');

        return match ($found) {
            'verified' => ['ok' => true, 'result' => 'verified', 'message' => __('The domain is verified.')],
            'taken' => ['ok' => false, 'result' => 'taken', 'message' => __(self::TAKEN_NOTE)],
            null => ['ok' => false, 'result' => 'no_answer', 'message' => __('The lookup got no answer. Try again in a few minutes.')],
            default => ['ok' => false, 'result' => 'missing', 'message' => __('The record was not found. A new record can take some time to appear. Try again later.')],
        };
    }

    /** Lets a trusted box host a verified domain. An earlier grant to the same box is replaced. */
    public function grantBox(User $by, string $id, string $serverId, ?int $days = null): ?string
    {
        $row = $this->managedRow($by, $id, 'domain');
        if ($row === null) {
            return __('This domain is not yours.');
        }
        if ($row->state !== 'verified') {
            return __('Check the domain first. Only a verified domain can be hosted.');
        }
        $serverId = strtolower(trim($serverId));
        if (! in_array($serverId, array_column($this->boxes(), 'server_id'), true)) {
            return __('That box is not a trusted box of this box.');
        }
        $where = ['credential_id' => $row->credential_id, 'grantee_type' => self::BOX_GRANTEE, 'grantee_id' => $serverId];
        $active = DB::table('credential_grants')->where('credential_id', $row->credential_id)->where('grantee_type', self::BOX_GRANTEE)->whereNull('revoked_at');
        if ((clone $active)->count() >= self::MAX_BOXES && ! (clone $active)->where('grantee_id', $serverId)->exists()) {
            return __('This domain is granted to too many boxes. Remove one first.');
        }

        $grantId = (string) Str::uuid();
        DB::transaction(function () use ($where, $grantId, $days, $by) {
            DB::table('credential_grants')->where($where)->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);
            DB::table('credential_grants')->insert($where + [
                'id' => $grantId, 'uses' => json_encode([self::HOST_USE]),
                'expires_at' => $days === null ? null : now()->addDays(max(1, min(3650, $days))),
                'granted_by' => (string) $by->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
        $this->access->log((object) ['id' => $row->credential_id], (string) $by->id, 'grant', 'ok', $grantId, self::BOX_GRANTEE);

        return null;
    }

    /** Ends the grant of a domain to one box. */
    public function revokeBox(User $by, string $id, string $grantId): ?string
    {
        $row = $this->managedRow($by, $id, 'domain');
        if ($row === null) {
            return __('This domain is not yours.');
        }
        $changed = Str::isUuid($grantId) ? DB::table('credential_grants')->where('id', $grantId)->where('credential_id', $row->credential_id)
            ->where('grantee_type', self::BOX_GRANTEE)->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]) : 0;
        if ($changed !== 1) {
            return __('That box no longer hosts this domain.');
        }
        $this->access->log((object) ['id' => $row->credential_id], (string) $by->id, 'revoke', 'ok', $grantId, self::BOX_GRANTEE);

        return null;
    }

    /** Removes a domain, its certificates, its grants and the addresses under it. */
    public function remove(User $by, string $id): ?string
    {
        $row = $this->managedRow($by, $id, 'domain');
        if ($row === null) {
            return __('This domain is not yours.');
        }
        $certificates = DB::table('credential_assets')->where('asset_type', 'certificate')->where('domain_credential_id', $row->credential_id)
            ->limit(self::CHUNK)->pluck('credential_id')->all();
        // The addresses under the name belong to the holder that proved it. A list entry that was
        // never proved, or that another holder has since replaced, takes no address with it.
        $holdsZone = $row->state === 'verified' || $this->lastHolder($row);
        DB::transaction(function () use ($row, $certificates, $holdsZone) {
            $ids = array_merge($certificates, [$row->credential_id]);
            DB::table('credential_grants')->whereIn('credential_id', $ids)->delete();
            DB::table('credential_assets')->whereIn('credential_id', $ids)->delete();
            DB::table('user_secrets')->whereIn('id', $ids)->where('kind', CredentialAccess::ASSET_KIND)->delete();
            if ($holdsZone && Schema::hasTable('addresses')) {
                DB::table('addresses')->where('zone_kind', 'domain')->where('zone', $row->domain)->delete();
            }
        });
        $this->access->log((object) ['id' => $row->credential_id], (string) $by->id, 'delete', 'ok', null, 'domain');
        app(DomainHosting::class)->syncServedQuietly();

        return null;
    }

    /**
     * Asks the issuer for a certificate for a verified domain and records the answer. With no
     * ACME service the request is saved with the state "needs_acme". One waiting request is kept
     * for a domain.
     */
    public function requestCertificate(User $by, string $domainId): ?string
    {
        $row = $this->managedRow($by, $domainId, 'domain');
        if ($row === null) {
            return __('This domain is not yours.');
        }
        if ($row->state !== 'verified') {
            return __('Check the domain first. A certificate is issued for a verified domain only.');
        }
        $waiting = DB::table('credential_assets')->where('asset_type', 'certificate')->where('domain_credential_id', $row->credential_id)
            ->where('state', CertificateIssuer::NEEDS_ACME)->limit(self::MAX_CERTIFICATES)->pluck('credential_id')->all();

        $answer = $this->ask((string) $row->domain);
        if ($answer['state'] !== CertificateIssuer::ISSUED && $waiting !== []) {
            // The request still waits. The newest reason is shown.
            DB::table('credential_assets')->whereIn('credential_id', $waiting)->update(['note' => $answer['note'], 'updated_at' => now()]);

            return null;
        }
        if ($answer['state'] === CertificateIssuer::ISSUED) {
            // The waiting request is answered. The certificate takes its place.
            $this->dropCertificates($waiting);
        }
        $error = $this->storeCertificate((string) $by->id, $row, $answer['state'], $answer['certificate'], $answer['private_key'], $answer['expires_at'], $answer['issuer'], $answer['note']);
        if ($error === null && $answer['state'] === CertificateIssuer::ISSUED) {
            app(DomainHosting::class)->syncServedQuietly();
        }

        return $error;
    }

    /**
     * The scheduled renewal. Each issued certificate of a verified domain that ends within the
     * renewal days is asked for again, with a new key made on this box. The new certificate
     * replaces the old one. A certificate that cannot be renewed stays, with the reason in its
     * note. At most MAX_RENEW certificates are asked for in one run. A box with no certificate
     * service asks for nothing.
     *
     * @return array{due: int, renewed: int, failed: int}
     */
    public function renewDue(): array
    {
        $out = ['due' => 0, 'renewed' => 0, 'failed' => 0];
        if (! $this->ready() || $this->issuer() instanceof NoAcmeIssuer) {
            return $out;
        }
        $limit = now()->addDays(max(1, (int) config('cga.own_domains.acme.renew_days', self::SOON_DAYS)));
        $due = DB::table('credential_assets as c')
            ->join('credential_assets as d', 'd.credential_id', '=', 'c.domain_credential_id')
            ->join('user_secrets as s', 's.id', '=', 'd.credential_id')
            ->join('user_secrets as cs', 'cs.id', '=', 'c.credential_id')
            ->where('c.asset_type', 'certificate')->where('c.state', CertificateIssuer::ISSUED)->where('c.expires_at', '<=', $limit)
            ->where('d.asset_type', 'domain')->where('d.state', 'verified')
            ->orderBy('c.expires_at')->limit(self::MAX_RENEW)
            ->get(['c.credential_id as certificate_id', 'c.expires_at', 'cs.user_id as holder_user_id', 'd.credential_id', 'd.domain', 's.owner_type', 's.owner_id']);
        foreach ($due as $row) {
            // A newer certificate of the same domain already covers the time ahead.
            $covered = DB::table('credential_assets')->where('asset_type', 'certificate')->where('domain_credential_id', $row->credential_id)
                ->where('state', CertificateIssuer::ISSUED)->where('expires_at', '>', $limit)->exists();
            if ($covered) {
                continue;
            }
            $out['due']++;
            $answer = $this->ask((string) $row->domain);
            if ($answer['state'] !== CertificateIssuer::ISSUED) {
                $out['failed']++;
                DB::table('credential_assets')->where('credential_id', $row->certificate_id)
                    ->update(['note' => mb_substr(__('Renewal did not succeed.').' '.($answer['note'] ?? ''), 0, 200), 'updated_at' => now()]);

                continue;
            }
            // Both steps or none: a fault while the new one is stored keeps the old certificate.
            $error = DB::transaction(function () use ($row, $answer) {
                $this->dropCertificates([(string) $row->certificate_id]);

                return $this->storeCertificate((string) $row->holder_user_id, $row, CertificateIssuer::ISSUED, $answer['certificate'], $answer['private_key'], $answer['expires_at'], $answer['issuer'], __('Renewed by this box.'));
            });
            $out[$error === null ? 'renewed' : 'failed']++;
        }
        if ($out['renewed'] > 0) {
            app(DomainHosting::class)->syncServedQuietly();
        }

        return $out;
    }

    /**
     * The records the holder publishes for a domain: the verification record, and the CNAME record
     * of the challenge delegation when this box has a challenge zone.
     *
     * @return list<array{type: string, host: string, value: string, purpose: string}>
     */
    public function records(object $row): array
    {
        $out = [$this->record($row) + ['purpose' => 'verify']];
        $cname = app(AcmeDelegation::class)->record((string) $row->domain);
        if ($cname !== null) {
            $out[] = $cname + ['purpose' => 'certificate'];
        }

        return $out;
    }

    /**
     * One request to the issuer, in a fixed shape.
     *
     * @return array{state: string, certificate: ?string, private_key: ?string, expires_at: ?Carbon, issuer: ?string, note: ?string}
     */
    public function ask(string $domain): array
    {
        try {
            $answer = $this->issuer()->request($domain);
        } catch (\Throwable) {
            $answer = ['state' => CertificateIssuer::NEEDS_ACME, 'note' => __('The certificate service did not answer. The request is saved.')];
        }
        $expires = $this->date($answer['expires_at'] ?? null);
        $issued = ($answer['state'] ?? null) === CertificateIssuer::ISSUED && $expires !== null
            && is_string($answer['certificate'] ?? null) && $answer['certificate'] !== ''
            && is_string($answer['private_key'] ?? null) && $answer['private_key'] !== '';

        return [
            'state' => $issued ? CertificateIssuer::ISSUED : CertificateIssuer::NEEDS_ACME,
            'certificate' => $issued ? $answer['certificate'] : null, 'private_key' => $issued ? $answer['private_key'] : null,
            'expires_at' => $issued ? $expires : null,
            'issuer' => is_string($answer['issuer'] ?? null) ? $answer['issuer'] : null, 'note' => is_string($answer['note'] ?? null) ? $answer['note'] : null,
        ];
    }

    /** Removes certificate rows with their sealed keys. */
    private function dropCertificates(array $ids): void
    {
        if ($ids === []) {
            return;
        }
        DB::transaction(function () use ($ids) {
            DB::table('credential_grants')->whereIn('credential_id', $ids)->delete();
            DB::table('credential_assets')->whereIn('credential_id', $ids)->where('asset_type', 'certificate')->delete();
            DB::table('user_secrets')->whereIn('id', $ids)->where('kind', CredentialAccess::ASSET_KIND)->delete();
        });
    }

    /**
     * Keeps a certificate the holder already has. The certificate must name the domain and the
     * private key must match it. The key is sealed and is not shown again.
     */
    public function importCertificate(User $by, string $domainId, string $certificate, string $privateKey): ?string
    {
        $row = $this->managedRow($by, $domainId, 'domain');
        if ($row === null) {
            return __('This domain is not yours.');
        }
        if (! function_exists('openssl_x509_read')) {
            return __('This box cannot read certificates.');
        }
        $certificate = trim(str_replace(["\r\n", "\r"], "\n", $certificate))."\n";
        $privateKey = trim(str_replace(["\r\n", "\r"], "\n", $privateKey))."\n";
        $x509 = @openssl_x509_read($certificate);
        $info = $x509 === false ? false : @openssl_x509_parse($x509);
        if ($x509 === false || ! is_array($info) || empty($info['validTo_time_t'])) {
            return __('That text is not a certificate.');
        }
        if (! $this->covers($info, (string) $row->domain)) {
            return __('That certificate is for another domain.');
        }
        if (@openssl_x509_check_private_key($x509, $privateKey) !== true) {
            return __('The private key does not match the certificate.');
        }
        $issuer = $info['issuer']['O'] ?? $info['issuer']['CN'] ?? null;

        $error = $this->storeCertificate((string) $by->id, $row, CertificateIssuer::ISSUED, $certificate, $privateKey,
            Carbon::createFromTimestamp((int) $info['validTo_time_t']), is_string($issuer) ? $issuer : null, null);
        if ($error === null) {
            app(DomainHosting::class)->syncServedQuietly();
        }

        return $error;
    }

    /** Removes one certificate or one waiting request. */
    public function removeCertificate(User $by, string $id): ?string
    {
        $row = $this->managedRow($by, $id, 'certificate');
        if ($row === null) {
            return __('This certificate is not yours.');
        }
        DB::transaction(function () use ($row) {
            DB::table('credential_grants')->where('credential_id', $row->credential_id)->delete();
            DB::table('credential_assets')->where('credential_id', $row->credential_id)->delete();
            DB::table('user_secrets')->where('id', $row->credential_id)->where('kind', CredentialAccess::ASSET_KIND)->delete();
        });
        $this->access->log((object) ['id' => $row->credential_id], (string) $by->id, 'delete', 'ok', null, 'certificate');
        app(DomainHosting::class)->syncServedQuietly();

        return null;
    }

    /**
     * The domains this person can see, with their boxes and certificates. A member of a household
     * or an organization reads its domains. Only the person who acts for the holder changes them,
     * and only that person sees the verification record. No private key is in this list.
     *
     * @return list<array<string, mixed>>
     */
    public function list(User $by): array
    {
        if (! $this->ready()) {
            return [];
        }
        $rows = $this->visible($by);
        $ids = $rows->pluck('credential_id')->all();
        $certificates = $ids === [] ? collect() : DB::table('credential_assets')->where('asset_type', 'certificate')
            ->whereIn('domain_credential_id', $ids)->orderByDesc('created_at')->limit(self::CHUNK * 5)
            ->get(['credential_id', 'domain_credential_id', 'state', 'expires_at', 'flag', 'issuer', 'note', 'created_at'])->groupBy('domain_credential_id');
        $grants = $ids === [] ? collect() : DB::table('credential_grants')->whereIn('credential_id', $ids)->where('grantee_type', self::BOX_GRANTEE)
            ->whereNull('revoked_at')->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderBy('created_at')->get(['id', 'credential_id', 'grantee_id', 'expires_at'])->groupBy('credential_id');
        $boxNames = array_column($this->boxes(), 'name', 'server_id');

        return $rows->map(function ($r) use ($by, $certificates, $grants, $boxNames) {
            $manages = $this->owners->manages($by, (string) $r->owner_type, (string) $r->owner_id);

            return [
                'id' => (string) $r->credential_id,
                'name' => (string) $r->domain,
                'owner' => ['type' => (string) $r->owner_type, 'label' => $this->owners->label((string) $r->owner_type, (string) $r->owner_id)],
                'can_manage' => $manages,
                'state' => (string) $r->state,
                'record' => $manages ? $this->record($r) : null,
                // The CNAME record of the challenge delegation, when this box has a challenge zone.
                'delegation' => $manages ? app(AcmeDelegation::class)->record((string) $r->domain) : null,
                'checked_at' => $this->iso($r->checked_at),
                'verified_at' => $this->iso($r->verified_at),
                'renews_at' => $this->iso($r->renews_at),
                'flag' => $r->flag,
                'note' => $r->note,
                'boxes' => collect($grants->get($r->credential_id, []))->map(fn ($g) => [
                    'id' => (string) $g->id, 'server_id' => (string) $g->grantee_id,
                    'name' => $boxNames[(string) $g->grantee_id] ?? null, 'expires_at' => $this->iso($g->expires_at),
                ])->values()->all(),
                'certificates' => collect($certificates->get($r->credential_id, []))->map(fn ($c) => [
                    'id' => (string) $c->credential_id, 'state' => (string) $c->state, 'expires_at' => $this->iso($c->expires_at),
                    'flag' => $c->flag, 'issuer' => $c->issuer, 'note' => $c->note,
                ])->values()->all(),
            ];
        })->values()->all();
    }

    /**
     * The verified domains this person can hold an address under.
     *
     * @return list<array{domain: string, owner_type: string, owner_id: string, can_manage: bool}>
     */
    public function zonesFor(User $by): array
    {
        if (! $this->ready()) {
            return [];
        }

        return $this->visible($by)->where('state', 'verified')->map(fn ($r) => [
            'domain' => (string) $r->domain, 'owner_type' => (string) $r->owner_type, 'owner_id' => (string) $r->owner_id,
            'can_manage' => $this->owners->manages($by, (string) $r->owner_type, (string) $r->owner_id),
        ])->values()->all();
    }

    /** The verified domain of this name on this node, with its owner, or null. */
    public function verified(string $domain): ?object
    {
        if (! $this->ready()) {
            return null;
        }

        return DB::table('credential_assets as a')->join('user_secrets as s', 's.id', '=', 'a.credential_id')
            ->where('a.domain_key', $domain)->where('a.asset_type', 'domain')->where('a.state', 'verified')
            ->first(['a.credential_id', 'a.domain', 'a.state', 's.owner_type', 's.owner_id']);
    }

    /**
     * The trusted boxes a verified domain is granted to. This box holds the domain, so the caller
     * lists it first.
     *
     * @return list<array{server_id: string, name: string|null, url: string, addresses: list<array{transport: string, url: string}>, datastores: list<string>}>
     */
    public function hostBoxes(string $credentialId): array
    {
        $granted = DB::table('credential_grants')->where('credential_id', $credentialId)->where('grantee_type', self::BOX_GRANTEE)
            ->whereNull('revoked_at')->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderBy('created_at')->limit(self::MAX_BOXES)->pluck('grantee_id')->map(fn ($v) => (string) $v)->all();
        if ($granted === []) {
            return [];
        }
        $peers = $this->reach->pinnedPeers();
        $out = [];
        foreach ($granted as $id) {
            $peer = $peers[$id] ?? null;
            if ($peer !== null && $peer['trusted']) {
                $out[] = ['server_id' => $id, 'name' => $peer['name'], 'url' => $peer['url'], 'addresses' => $peer['addresses'], 'datastores' => $peer['datastores']];
            }
        }

        return $out;
    }

    /**
     * The scheduled check. It reads every domain and certificate in small batches and marks the
     * ones that end soon or have ended. Then it looks up the record of the verified domains that
     * were checked longest ago, at most $recheck of them. A domain whose record is gone is no
     * longer verified. A lookup with no answer changes nothing.
     *
     * @return array{read: int, soon: int, expired: int, rechecked: int, lapsed: int}
     */
    public function sweep(int $recheck = 25): array
    {
        $out = ['read' => 0, 'soon' => 0, 'expired' => 0, 'rechecked' => 0, 'lapsed' => 0];
        if (! $this->ready()) {
            return $out;
        }

        $after = null;
        do {
            $rows = DB::table('credential_assets')->when($after !== null, fn ($q) => $q->where('credential_id', '>', $after))
                ->orderBy('credential_id')->limit(self::CHUNK)->get(['credential_id', 'asset_type', 'renews_at', 'expires_at', 'flag']);
            foreach ($rows as $row) {
                $flag = $this->flagFor($row->asset_type === 'certificate' ? $row->expires_at : $row->renews_at);
                if ($flag !== null) {
                    $out[$flag]++;
                }
                if ($flag !== $row->flag) {
                    DB::table('credential_assets')->where('credential_id', $row->credential_id)
                        ->update(['flag' => $flag, 'flagged_at' => $flag === null ? null : now(), 'updated_at' => now()]);
                }
                $after = (string) $row->credential_id;
            }
            $out['read'] += $rows->count();
        } while ($rows->count() === self::CHUNK);

        if ($recheck > 0) {
            $due = DB::table('credential_assets')->where('asset_type', 'domain')->where('state', 'verified')
                ->where(fn ($q) => $q->whereNull('checked_at')->orWhere('checked_at', '<', now()->subDay()))
                ->orderBy('checked_at')->limit(min($recheck, self::CHUNK))->get();
            foreach ($due as $row) {
                $found = $this->check($row);
                $out['rechecked']++;
                if ($found === 'missing') {
                    $out['lapsed']++;
                }
            }
        }

        return $out;
    }

    /**
     * One lookup of a domain's record, saved on the row. "verified": the record is there and this
     * holder holds the name. "missing": the resolver answered and the record is not there.
     * "taken": the record is there, and another holder proved the same name first. Null: the
     * resolver gave no answer, so nothing changes.
     */
    private function check(object $row): ?string
    {
        $record = $this->record($row);
        try {
            $values = $this->dns()->txt($record['host']);
        } catch (\Throwable) {
            $values = null;
        }
        if ($values === null) {
            return null;
        }

        $found = false;
        foreach ($values as $value) {
            if (is_string($value) && hash_equals($record['value'], trim($value, " \t\n\r\""))) {
                $found = true;
            }
        }
        $assets = fn () => DB::table('credential_assets')->where('credential_id', $row->credential_id);
        if (! $found) {
            // The name is free again for a holder that can prove it.
            $assets()->update(['state' => 'unverified', 'domain_key' => null, 'checked_at' => now(), 'note' => __('The verification record was not found at the last check.'), 'updated_at' => now()]);
            if ($row->state === 'verified') {
                // The record is removed: the certificates of the domain are revoked and the box stops serving it.
                DB::table('credential_assets')->where('asset_type', 'certificate')->where('domain_credential_id', $row->credential_id)
                    ->where('state', CertificateIssuer::ISSUED)
                    ->update(['state' => self::REVOKED, 'note' => __('Revoked: the verification record of the domain was removed.'), 'updated_at' => now()]);
                app(DomainHosting::class)->syncServedQuietly();
            }

            return 'missing';
        }

        $was = $row->state === 'verified';
        try {
            $taken = ! $was && DB::table('credential_assets')->where('domain_key', $row->domain)->where('credential_id', '!=', $row->credential_id)->exists();
            if (! $taken) {
                // Addresses left under the name by an earlier holder do not pass to this one.
                $clear = ! $was && ! $this->lastHolder($row) && Schema::hasTable('addresses');
                DB::transaction(function () use ($row, $was, $clear, $assets) {
                    if ($clear) {
                        DB::table('addresses')->where('zone_kind', 'domain')->where('zone', $row->domain)->delete();
                    }
                    $assets()->update([
                        'state' => 'verified', 'domain_key' => $row->domain, 'verified_at' => $was && $row->verified_at ? $row->verified_at : now(),
                        'checked_at' => now(), 'note' => null, 'updated_at' => now(),
                    ]);
                });
            }
        } catch (QueryException) {
            // The unique index on domain_key refused: another holder proved the name a moment ago.
            $taken = true;
        }
        if ($taken) {
            $assets()->update(['checked_at' => now(), 'note' => __(self::TAKEN_NOTE), 'updated_at' => now()]);

            return 'taken';
        }

        return 'verified';
    }

    /** Was this list entry the last one to prove its domain? Addresses under the name are its holder's. */
    private function lastHolder(object $row): bool
    {
        if (empty($row->verified_at)) {
            return false;
        }

        return ! DB::table('credential_assets')->where('asset_type', 'domain')->where('domain', $row->domain)
            ->where('credential_id', '!=', $row->credential_id)->where('verified_at', '>', $row->verified_at)->exists();
    }

    private function storeCertificate(string $uid, object $domain, string $state, ?string $certificate, ?string $privateKey, ?Carbon $expires, ?string $issuer, ?string $note): ?string
    {
        if (DB::table('credential_assets')->where('asset_type', 'certificate')->where('domain_credential_id', $domain->credential_id)->count() >= self::MAX_CERTIFICATES) {
            return __('This domain has too many certificates. Remove an old one first.');
        }
        if (DB::table('user_secrets')->where('user_id', $uid)->count() >= self::MAX_ROWS) {
            return __('You hold too many stored items. Remove one first.');
        }

        $id = (string) Str::uuid();
        $flag = $this->flagFor($expires);
        DB::transaction(function () use ($id, $uid, $domain, $state, $certificate, $privateKey, $expires, $issuer, $note, $flag) {
            // A waiting request has no key yet. A short filler is sealed in its place.
            DB::table('user_secrets')->insert(CredentialVault::seal((string) $domain->owner_type, (string) $domain->owner_id, $id, $privateKey ?? 'no key yet') + [
                'id' => $id, 'user_id' => $uid, 'name' => $this->rowName('Certificate', (string) $domain->domain, $id), 'provider' => 'certificate',
                'owner_type' => $domain->owner_type, 'owner_id' => $domain->owner_id, 'kind' => CredentialAccess::ASSET_KIND,
                'credential_type' => 'certificate', 'details' => json_encode(['domain' => $domain->domain]), 'expires_at' => $expires,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('credential_assets')->insert([
                'credential_id' => $id, 'asset_type' => 'certificate', 'domain' => $domain->domain, 'domain_credential_id' => $domain->credential_id,
                'state' => $state, 'expires_at' => $expires, 'flag' => $flag, 'flagged_at' => $flag === null ? null : now(),
                'certificate_pem' => $certificate, 'issuer' => $issuer === null ? null : mb_substr($issuer, 0, 160),
                'note' => $note === null ? null : mb_substr($note, 0, 200), 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
        $this->access->log((object) ['id' => $id], $uid, 'add', 'ok', null, 'certificate '.$state);

        return null;
    }

    /** Does the certificate name this domain, or a wildcard one label above it? */
    private function covers(array $info, string $domain): bool
    {
        $names = [];
        if (is_string($info['subject']['CN'] ?? null)) {
            $names[] = $info['subject']['CN'];
        }
        foreach (explode(',', (string) ($info['extensions']['subjectAltName'] ?? '')) as $entry) {
            $entry = trim($entry);
            if (str_starts_with($entry, 'DNS:')) {
                $names[] = substr($entry, 4);
            }
        }
        $parent = str_contains($domain, '.') ? substr($domain, strpos($domain, '.') + 1) : '';
        foreach ($names as $name) {
            $name = strtolower(trim($name));
            if ($name === $domain || $name === '*.'.$domain || ($parent !== '' && $name === '*.'.$parent)) {
                return true;
            }
        }

        return false;
    }

    /** The domain or certificate row with its owner, when this person acts for the owner. */
    private function managedRow(User $by, string $id, string $type): ?object
    {
        if (! $this->ready() || ! Str::isUuid($id)) {
            return null;
        }
        $row = DB::table('credential_assets as a')->join('user_secrets as s', 's.id', '=', 'a.credential_id')
            ->where('a.credential_id', $id)->where('a.asset_type', $type)
            ->first(['a.credential_id', 'a.asset_type', 'a.domain', 'a.domain_credential_id', 'a.state', 'a.verify_token', 'a.verified_at', 's.owner_type', 's.owner_id']);

        return $row !== null && $this->owners->manages($by, (string) $row->owner_type, (string) $row->owner_id) ? $row : null;
    }

    /** The domain rows of the person, of the households and organizations they belong to, and of this community. */
    private function visible(User $by): Collection
    {
        $member = $this->owners->memberships($by);
        $sets = [
            'user' => [(string) $by->id],
            'household' => $member['household'],
            'organization' => $member['organization'],
            'community' => $this->owners->communityId() === '' ? [] : [$this->owners->communityId()],
        ];

        return DB::table('credential_assets as a')->join('user_secrets as s', 's.id', '=', 'a.credential_id')
            ->where('a.asset_type', 'domain')
            ->where(function ($q) use ($sets) {
                foreach ($sets as $type => $ids) {
                    if ($ids !== []) {
                        $q->orWhere(fn ($w) => $w->where('s.owner_type', $type)->whereIn('s.owner_id', array_values($ids)));
                    }
                }
            })
            ->orderBy('a.domain')->limit(self::CHUNK)
            ->get(['a.credential_id', 'a.domain', 'a.state', 'a.verify_token', 'a.verified_at', 'a.checked_at', 'a.renews_at', 'a.flag', 'a.note', 's.owner_type', 's.owner_id']);
    }

    /** "soon" within SOON_DAYS, "expired" after the date, null with no date or a date far ahead. */
    private function flagFor(mixed $date): ?string
    {
        $date = $this->date($date);
        if ($date === null) {
            return null;
        }
        if ($date->lessThanOrEqualTo(now())) {
            return 'expired';
        }

        return $date->lessThanOrEqualTo(now()->addDays(self::SOON_DAYS)) ? 'soon' : null;
    }

    private function date(mixed $value): ?Carbon
    {
        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value);
        }
        if (! is_string($value) || trim($value) === '' || strlen($value) > 40) {
            return null;
        }
        try {
            return Carbon::parse(trim($value));
        } catch (\Throwable) {
            return null;
        }
    }

    /** A stored date as an ISO text for the page, or null. */
    private function iso(mixed $value): ?string
    {
        return $this->date($value)?->toIso8601String();
    }

    /** The name of the credential row. It is unique for the account because it ends with part of the id. */
    private function rowName(string $kind, string $domain, string $id): string
    {
        return mb_substr($kind.' '.$domain, 0, 70).' '.substr($id, 0, 8);
    }

    private function dns(): DnsTxtLookup
    {
        return app()->bound(DnsTxtLookup::class) ? app(DnsTxtLookup::class) : new SystemDnsTxtLookup;
    }

    private function issuer(): CertificateIssuer
    {
        return app()->bound(CertificateIssuer::class) ? app(CertificateIssuer::class) : new NoAcmeIssuer;
    }
}
