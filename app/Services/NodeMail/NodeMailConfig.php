<?php

namespace App\Services\NodeMail;

use App\Services\Credentials\Domains\CertificateIssuer;
use App\Support\CredentialVault;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane node-mail (W-0501): the configuration of the mail container, made from the domain data of
 * this node, and the shared secret the container sends with each call to the app.
 *
 * The files are written to storage/app/mail. The container reads them at start and again when they
 * change (docker/mail/entrypoint.sh):
 *
 *   domains       the mail domains of this node, one on each line. Mail for any other domain is refused.
 *   own_senders   the same domains as an access list. A client inside the box may send only from them.
 *   settings.env  the host name, the size limit and the address of the app inside the box network.
 *   inbound.secret  the shared secret, made once.
 *
 *   relay.env, relay.sasl  the mail provider outgoing mail is handed to, and its sign-in, when one is
 *                   chosen. Without them the server delivers to each other mail server itself.
 *
 *   tls.crt, tls.key  the certificate of the mail host, when the domain has an issued one (DomainAssets).
 *                   Without one the container makes its own certificate.
 *
 *   path.env, path_*, path.crt, path.key  the box that carries the mail of this one, or the boxes this one
 *                   carries mail for (MailPath). Without them there is no path.
 *
 * Recipients are not listed in a file. The container asks the app for each recipient while the
 * sender is still connected (NodeMailInbox::check), so a new address works at once.
 */
class NodeMailConfig
{
    public function __construct(
        private readonly NodeMailDomains $domains,
        private readonly NodeMailSettings $settings,
        private readonly MailPath $paths,
    ) {}

    public function dir(): string
    {
        return storage_path((string) config('nodemail.dir', 'app/mail'));
    }

    /** The shared secret: the one in the .env file, or the one in the secret file. Empty when neither is set. */
    public function secret(): string
    {
        $env = trim((string) config('nodemail.inbound_secret', ''));
        if ($env !== '') {
            return $env;
        }
        $file = $this->dir().DIRECTORY_SEPARATOR.'inbound.secret';

        return is_file($file) ? trim((string) @file_get_contents($file)) : '';
    }

    /**
     * The files, by name. The secret file is not in this list.
     *
     * @return array<string, string>
     */
    public function files(): array
    {
        $domains = $this->domains->all();
        $host = $this->domains->mailHost() ?? 'localhost';
        $settings = [
            'MAIL_HOSTNAME='.$host,
            'MESSAGE_SIZE_LIMIT='.($this->settings->limit('max_message_kb') * 1024),
            'APP_URL='.rtrim((string) config('nodemail.app_url', 'http://nginx'), '/'),
            'MAIL_ENABLED='.($this->settings->enabled() ? '1' : '0'),
        ];

        return [
            'domains' => implode("\n", $domains)."\n",
            'own_senders' => implode("\n", array_map(fn ($d) => $d.' OK', $domains))."\n",
            'settings.env' => implode("\n", $settings)."\n",
        ];
    }

    /**
     * Writes the files that changed, and the secret when there is none. Returns the names written.
     *
     * @return list<string>
     */
    public function write(): array
    {
        $dir = $this->dir();
        if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
            throw new \RuntimeException(__('The folder could not be made: :dir', ['dir' => $dir]));
        }
        $written = [];
        foreach ($this->files() as $name => $text) {
            $path = $dir.DIRECTORY_SEPARATOR.$name;
            if (is_file($path) && (string) @file_get_contents($path) === $text) {
                continue;
            }
            if (@file_put_contents($path, $text) === false) {
                throw new \RuntimeException(__('The file could not be written: :path', ['path' => $path]));
            }
            $written[] = $name;
        }
        $secretFile = $dir.DIRECTORY_SEPARATOR.'inbound.secret';
        if (trim((string) config('nodemail.inbound_secret', '')) === '' && ! is_file($secretFile)) {
            if (@file_put_contents($secretFile, Str::random(48)."\n") === false) {
                throw new \RuntimeException(__('The file could not be written: :secret_file', ['secret_file' => $secretFile]));
            }
            @chmod($secretFile, 0640);
            $written[] = 'inbound.secret';
        }

        // path.env comes last, so the container never reads it without the files it needs.
        return array_merge($written, $this->writeRelay($dir), $this->writeCertificate($dir), $this->writeKept($dir, array_reverse($this->paths->files(), true)));
    }

    /**
     * W-0501: the issued certificate that names the mail host and lasts longest, with its key. Null when
     * the node holds none.
     *
     * @return array{certificate: string, key: string}|null
     */
    public function certificate(): ?array
    {
        $host = $this->domains->mailHost();
        if ($host === null || ! Schema::hasTable('credential_assets') || ! function_exists('openssl_x509_parse')) {
            return null;
        }
        // The certificate is kept under the mail host itself or under one of the names above it.
        $labels = explode('.', $host);
        $names = array_map(fn ($i) => implode('.', array_slice($labels, $i)), range(0, max(0, count($labels) - 2)));
        $rows = DB::table('credential_assets')->where('asset_type', 'certificate')->where('state', CertificateIssuer::ISSUED)->whereIn('domain', $names)
            ->where('expires_at', '>', now())->whereNotNull('certificate_pem')->orderByDesc('expires_at')->limit(20)->get(['credential_id', 'certificate_pem']);
        foreach ($rows as $row) {
            if (! self::names((string) $row->certificate_pem, $host)) {
                continue;
            }
            $secret = DB::table('user_secrets')->where('id', $row->credential_id)->first();
            $key = $secret ? CredentialVault::open($secret) : null;
            if ($key !== null && @openssl_x509_check_private_key((string) $row->certificate_pem, $key) === true) {
                return ['certificate' => trim((string) $row->certificate_pem)."\n", 'key' => trim($key)."\n"];
            }
        }

        return null;
    }

    /** Does the certificate name this host, or a wildcard one label above it? */
    private static function names(string $pem, string $host): bool
    {
        $info = @openssl_x509_parse($pem);
        if (! is_array($info)) {
            return false;
        }
        $wild = '*.'.substr($host, (int) strpos($host, '.') + 1);
        $has = array_map(fn ($e) => strtolower(trim(str_replace('DNS:', '', $e))), explode(',', (string) ($info['extensions']['subjectAltName'] ?? '')));
        $cn = $info['subject']['CN'] ?? null;
        if (is_string($cn)) {
            $has[] = strtolower($cn);
        }

        return in_array($host, $has, true) || in_array($wild, $has, true);
    }

    /** @return list<string> */
    private function writeCertificate(string $dir): array
    {
        $held = $this->certificate();

        // The key comes first, so the container never sees a new certificate without its key.
        return $this->writeKept($dir, ['tls.key' => $held['key'] ?? null, 'tls.crt' => $held['certificate'] ?? null]);
    }

    /** @return list<string> W-0501: the two files of the mail provider for outgoing mail. The sign-in comes first. */
    private function writeRelay(string $dir): array
    {
        $relay = $this->settings->enabled() ? $this->settings->relay() : null;
        $next = $relay === null ? null : '['.$relay['host'].']:'.$relay['port'];

        return $this->writeKept($dir, [
            'relay.sasl' => $relay === null ? null : $next.' '.$relay['user'].':'.$relay['password']."\n",
            'relay.env' => $relay === null ? null : "RELAY_HOST='".$next."'\nRELAY_WRAP=".($relay['port'] === 465 ? 'yes' : 'no')."\n",
        ]);
    }

    /**
     * Writes files that hold a private part, readable by the box only. A file with no text is removed.
     *
     * @param  array<string, string|null>  $files
     * @return list<string>
     */
    private function writeKept(string $dir, array $files): array
    {
        $written = [];
        foreach ($files as $name => $text) {
            $path = $dir.DIRECTORY_SEPARATOR.$name;
            if ($text === null) {
                if (is_file($path) && @unlink($path)) {
                    $written[] = $name.' (removed)';
                }

                continue;
            }
            if (is_file($path) && (string) @file_get_contents($path) === $text) {
                continue;
            }
            if (! is_file($path)) {
                @touch($path);
            }
            @chmod($path, 0640);
            if (@file_put_contents($path, $text) === false) {
                throw new \RuntimeException(__('The file could not be written: :path', ['path' => $path]));
            }
            $written[] = $name;
        }

        return $written;
    }
}
