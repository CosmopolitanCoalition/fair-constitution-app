<?php

namespace App\Console\Commands;

use App\Services\Matrix\Bridges\BoxBridges;
use App\Services\Matrix\Bridges\BridgeCatalog;
use App\Services\Matrix\Bridges\BridgeSetup;
use App\Support\ReaderLanguage;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * matrix:setup — generate the matched secret bundle that wires the CGA appservice, MAS (the game-upstream
 * OIDC delegation, K3-C), Synapse, and LiveKit for a REAL deployment (the dev stack ships matching
 * dev-default secrets, like the repo's APP_KEY). One run produces every secret that must AGREE across the
 * config files, writes the game-side vars to .env, renders the gitignored MAS config (config.generated.yaml,
 * which deploy.sh swaps in), and prints the values the operator places in the sibling YAML files.
 *
 * SECURITY: every new value here is freshly random; nothing is committed (config.generated.yaml is gitignored,
 * .env is gitignored). The OIDC client secret is the game↔MAS shared secret; the MAS↔Synapse secret stays
 * the matrix.secret ↔ 20-mas.yaml pair; none of these ever federate.
 *
 * KEEP BY DEFAULT (setup flow W-0771). A box made by get-started.sh already holds a rendered set
 * (scripts/ops/seed_node_config.py writes the five config files and the shared values in .env). A
 * new secret there would break what already runs: MAS records are encrypted with its key, and the
 * provider id is part of the address MAS sends a person back to. So each value is read first, from
 * .env, then from the files, and only a missing value, or a public development value of the
 * repository, is made new. --rotate makes every value new, as the command did before.
 *
 * W-1118, the bridges to outside chats: --bridge=whatsapp (signal, telegram, discord; it may stand more
 * than once) also makes the registrations of the bridges for the chat server, and the settings, the
 * database and the database user of the named bridge (App\Services\Matrix\Bridges\BridgeSetup). The
 * secrets of the bridges are lines of .env and are kept. --rotate-bridges makes them new and leaves the
 * other secrets alone; it covers every bridge that is set up on the box. Without --bridge nothing of the bridges is written.
 */
class MatrixSetupCommand extends Command
{
    protected $signature = 'matrix:setup
        {--issuer= : the GAME public base URL (the OIDC issuer); defaults to APP_URL}
        {--mas-issuer= : MAS public base URL; defaults to matrix.mas.issuer}
        {--server-name= : the Matrix server_name; defaults to matrix.server_name}
        {--env-path= : .env path to update (default: base_path/.env)}
        {--mas-config-path= : MAS config output (default: docker/matrix/mas/config.generated.yaml)}
        {--registration-path= : appservice registration.yaml (default: docker/matrix/appservice/registration.yaml)}
        {--mas-synapse-conf-path= : Synapse MAS-delegation conf (default: docker/matrix/conf.d/20-mas.yaml)}
        {--livekit-config-path= : LiveKit config (default: docker/livekit/livekit.yaml)}
        {--print-only : show the bundle + sibling-file values, write nothing}
        {--rotate : make every secret new, even one the box already has}
        {--bridge=* : also set up the bridge to an outside chat service: whatsapp, signal, telegram or discord}
        {--conf-path= : the conf.d folder of the chat server (default: docker/matrix/conf.d)}
        {--rotate-bridges : with --bridge, make the secrets of the bridges new}';

    protected $description = 'Generate the matched appservice/MAS/Synapse/LiveKit secret bundle for a deployment (K3-C)';

    public function handle(): int
    {
        $issuer = rtrim((string) ($this->option('issuer') ?: config('matrix.oidc.issuer')), '/');
        $masIssuer = rtrim((string) ($this->option('mas-issuer') ?: config('matrix.mas.issuer')), '/');
        $serverName = (string) ($this->option('server-name') ?: config('matrix.server_name'));

        $bridges = array_values(array_unique(array_map('strval', (array) $this->option('bridge'))));
        foreach ($bridges as $id) {
            if (! isset(BridgeCatalog::SERVICES[$id])) {
                return $this->refuse(__('There is no bridge of that name. The bridges are: :names.', ['names' => ReaderLanguage::list(array_keys(BridgeCatalog::SERVICES))]));
            }
            if (($problem = app(BoxBridges::class)->missing($id)) !== null) {
                return $this->refuse($problem);
            }
        }

        $envPath = (string) ($this->option('env-path') ?: base_path('.env'));
        $masPath = (string) ($this->option('mas-config-path') ?: self::masOutputPath());
        $existing = $this->option('rotate') ? [] : $this->existingValues($envPath, $masPath);
        $b = $this->generateBundle($issuer, $masIssuer, $existing);

        if ($this->option('print-only')) {
            $this->report($b, $issuer, $masIssuer, $serverName, dryRun: true);

            return self::SUCCESS;
        }

        $this->upsertEnv($envPath, [
            'MATRIX_AS_TOKEN' => $b['as_token'],
            'MATRIX_HS_TOKEN' => $b['hs_token'],
            'LIVEKIT_API_KEY' => $b['livekit_key'],
            'LIVEKIT_API_SECRET' => $b['livekit_secret'],
            'OIDC_MAS_CLIENT_ID' => $b['client_id'],
            'OIDC_MAS_CLIENT_SECRET' => $b['oidc_client_secret'],
            'OIDC_MAS_REDIRECT_URIS' => $b['redirect_uri'],
            // The names seed_node_config.py reads, so a later render of a missing file stays matched.
            'MATRIX_MAS_SYNAPSE_SECRET' => $b['mas_synapse_secret'],
            'MATRIX_MAS_ENCRYPTION' => $b['mas_encryption'],
        ]);

        $this->writeFile($masPath, $this->renderMasConfig($b, $issuer, $masIssuer, $serverName));

        // Sync the SAME secrets into the sibling config files Synapse + LiveKit read directly.
        // Without this the appservice as_token, the Synapse<->MAS secret, and the LiveKit
        // key/secret stay on their committed dev values while .env + the MAS config carry the
        // fresh ones — a silent desync that breaks the appservice handshake, MAS login, and
        // voice-token minting. This is the "in sync across all the config files" the operator
        // runbook (docs/operator/matrix.md) documents.
        $this->applySiblingConfigs($b);
        if ($bridges !== []) {
            try {
                $this->setUpBridges($bridges, $envPath, $serverName);
            } catch (RuntimeException $e) {
                return $this->refuse($e->getMessage());
            }
        }

        $this->report($b, $issuer, $masIssuer, $serverName, dryRun: false);
        $this->info("[OK] wrote {$envPath} (game vars) and {$masPath} (MAS config), and synced the sibling config files.");

        return self::SUCCESS;
    }

    /** The reason goes to the error output: the host step reads only that one, because the other output names secrets. */
    private function refuse(string $reason): int
    {
        $this->getOutput()->getErrorStyle()->writeln($reason);

        return self::FAILURE;
    }

    /**
     * W-1118: the registrations of every bridge, then the settings and the database of the named ones.
     * No value is printed.
     *
     * @param  list<string>  $bridges
     */
    private function setUpBridges(array $bridges, string $envPath, string $serverName): void
    {
        $setup = app(BridgeSetup::class);
        $conf = rtrim((string) ($this->option('conf-path') ?: config('matrix.bridges.conf_path') ?: base_path('docker/matrix/conf.d')), '/');
        $rotate = (bool) ($this->option('rotate') || $this->option('rotate-bridges'));
        if ($rotate) {
            // New secrets reach every bridge that is set up on this box, not only the named one.
            $bridges = array_values(array_unique([...$bridges, ...array_filter(array_keys(BridgeCatalog::SERVICES), fn ($id) => is_file(BridgeSetup::dir($id).'/config.yaml'))]));
        }
        $secrets = $setup->secrets($this->readEnv($envPath), $rotate);
        $this->upsertEnv($envPath, $secrets);
        $setup->writeRegistrations($secrets, $serverName, $conf);
        foreach ($bridges as $id) {
            $setup->database($id, $secrets[BridgeSetup::env($id, 'DB_PASSWORD')]);
            $setup->writeConfig($id, $setup->config($id, $secrets, $serverName, $id === 'telegram' ? app(BoxBridges::class)->telegramApp() : null),
                $setup->registration($id, $secrets, $serverName), $conf);
            $this->info("[OK] the bridge $id is set up: its registration, its settings and its database.");
        }
    }

    /**
     * Setup flow wave V2 (W-0771): the MAS config this command writes when --mas-config-path is not
     * given. The config key matrix.setup.mas_output_path sets it (a test points it at a temp folder).
     */
    public static function masOutputPath(): string
    {
        return (string) (config('matrix.setup.mas_output_path') ?: base_path('docker/matrix/mas/config.generated.yaml'));
    }

    /**
     * The MAS config that runs (mounted into the mas container). Its secrets are kept when the
     * written config does not exist yet. The config key matrix.setup.mas_running_path sets it.
     */
    public static function masRunningPath(): string
    {
        return (string) (config('matrix.setup.mas_running_path') ?: base_path('docker/matrix/mas/config.yaml'));
    }

    /**
     * The bundle: each value from $existing when it is there, else a new one.
     *
     * @param  array<string,string>  $existing
     * @return array<string,string>
     */
    private function generateBundle(string $issuer, string $masIssuer, array $existing = []): array
    {
        $ulid = $existing['provider_ulid'] ?? strtoupper((string) Str::ulid());
        $livekit = isset($existing['livekit_key'], $existing['livekit_secret'])
            ? [$existing['livekit_key'], $existing['livekit_secret']]
            : ['cga_'.bin2hex(random_bytes(6)), bin2hex(random_bytes(24))];

        return [
            'as_token' => $existing['as_token'] ?? 'cga_as_'.bin2hex(random_bytes(32)),
            'hs_token' => $existing['hs_token'] ?? 'cga_hs_'.bin2hex(random_bytes(32)),
            'mas_synapse_secret' => $existing['mas_synapse_secret'] ?? bin2hex(random_bytes(16)),
            'livekit_key' => $livekit[0],
            'livekit_secret' => $livekit[1],
            'client_id' => $existing['client_id'] ?? 'mas-upstream',
            'oidc_client_secret' => $existing['oidc_client_secret'] ?? bin2hex(random_bytes(32)),
            'provider_ulid' => $ulid,
            'redirect_uri' => $masIssuer.'/upstream/callback/'.$ulid,
            'mas_encryption' => $existing['mas_encryption'] ?? bin2hex(random_bytes(32)),
            'mas_rsa_pem' => $existing['mas_rsa_pem'] ?? $this->pem(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]),
            'mas_ec_pem' => $existing['mas_ec_pem'] ?? $this->pem(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']),
        ];
    }

    /**
     * The values this box already holds: .env first, then the config files. A value that is a public
     * development value of the repository, or a template word, does not count.
     *
     * @return array<string,string>
     */
    private function existingValues(string $envPath, string $masPath): array
    {
        $env = $this->readEnv($envPath);
        $reg = $this->readFile((string) ($this->option('registration-path') ?: base_path('docker/matrix/appservice/registration.yaml')));
        $synapseMas = $this->readFile((string) ($this->option('mas-synapse-conf-path') ?: base_path('docker/matrix/conf.d/20-mas.yaml')));
        $livekitConf = $this->readFile((string) ($this->option('livekit-config-path') ?: base_path('docker/livekit/livekit.yaml')));
        // The MAS config that runs (config.yaml), or the one this command wrote before.
        $mas = '';
        foreach ([$masPath, self::masRunningPath()] as $path) {
            $mas = $this->readFile($path);
            if ($mas !== '') {
                break;
            }
        }

        $out = [];
        $pick = function (string $key, int $minLength, ?string ...$candidates) use (&$out): void {
            foreach ($candidates as $value) {
                if ($this->usable($value, $minLength)) {
                    $out[$key] = (string) $value;

                    return;
                }
            }
        };
        $pick('as_token', 16, $env['MATRIX_AS_TOKEN'] ?? null, $this->match('/^as_token:\h*(\S+)\h*$/m', $reg));
        $pick('hs_token', 16, $env['MATRIX_HS_TOKEN'] ?? null, $this->match('/^hs_token:\h*(\S+)\h*$/m', $reg));
        $pick('mas_synapse_secret', 16, $env['MATRIX_MAS_SYNAPSE_SECRET'] ?? null, $this->match('/^\h*secret:\h*(\S+)\h*$/m', $synapseMas),
            $this->match('/^matrix:\s*\n(?:\h+.*\n)*?\h+secret:\h*(\S+)/m', $mas));
        $pick('oidc_client_secret', 16, $env['OIDC_MAS_CLIENT_SECRET'] ?? null, $this->match('/^\h*client_secret:\h*(\S+)\h*$/m', $mas));
        $pick('mas_encryption', 16, $env['MATRIX_MAS_ENCRYPTION'] ?? null, $this->match('/^\h*encryption:\h*(\S+)\h*$/m', $mas));
        $pick('client_id', 1, $env['OIDC_MAS_CLIENT_ID'] ?? null);

        // The LiveKit pair counts only as a pair.
        $lkKey = $env['LIVEKIT_API_KEY'] ?? null;
        $lkSecret = $env['LIVEKIT_API_SECRET'] ?? null;
        if (! $this->usable($lkKey, 1) || ! $this->usable($lkSecret)) {
            $lkKey = $this->match('/^keys:[^\n]*\n\h+([^\s:]+):\h*\S+/m', $livekitConf);
            $lkSecret = $this->match('/^keys:[^\n]*\n\h+[^\s:]+:\h*(\S+)/m', $livekitConf);
        }
        if ($this->usable($lkKey, 1) && $this->usable($lkSecret)) {
            $out['livekit_key'] = (string) $lkKey;
            $out['livekit_secret'] = (string) $lkSecret;
        }

        // The provider id: the one MAS runs with, else the one in the address the game sends back to.
        $ulid = $this->match('/^\h*-\h*id:\h*([0-9A-HJKMNP-TV-Z]{26})\h*$/m', $mas)
            ?? $this->match('#/upstream/callback/([0-9A-HJKMNP-TV-Z]{26})$#', (string) ($env['OIDC_MAS_REDIRECT_URIS'] ?? ''));
        if ($ulid !== null) {
            $out['provider_ulid'] = $ulid;
        }

        // The MAS signing keys: one RSA key and one EC key, both or none.
        preg_match_all('/-----BEGIN (RSA |EC )?PRIVATE KEY-----.*?-----END \1?PRIVATE KEY-----/s', $mas, $pems);
        $rsa = null;
        $ec = null;
        foreach ($pems[0] ?? [] as $block) {
            $pem = implode("\n", array_map('trim', preg_split('/\r?\n/', $block) ?: []))."\n";
            $key = @openssl_pkey_get_private($pem);
            if ($key === false) {
                continue;
            }
            $type = openssl_pkey_get_details($key)['type'] ?? null;
            if ($type === OPENSSL_KEYTYPE_RSA && $rsa === null) {
                $rsa = $pem;
            } elseif ($type === OPENSSL_KEYTYPE_EC && $ec === null) {
                $ec = $pem;
            }
        }
        if ($rsa !== null && $ec !== null) {
            $out['mas_rsa_pem'] = $rsa;
            $out['mas_ec_pem'] = $ec;
        }

        return $out;
    }

    /** The public development values of the repository (scripts/deploy/check_public_matrix.py refuses the same). */
    private const DEV_VALUES = ['devkey', 'secret', 'changeme', 'null', 'jrMzG1lUJWsj8PsQRzBwU2WScSbinZ4p',
        'a04f624dc7888b3eee4b3a3b1f2701bfbec4dbd7ceb5b2f0a2e957476bc3df85'];

    /**
     * A value counts when it is set, is no template word, is no public development value of the
     * repository, and is long enough for a secret (16 characters, the length the public check needs).
     */
    private function usable(?string $value, int $minLength = 16): bool
    {
        if ($value === null) {
            return false;
        }
        $value = trim($value);

        return strlen($value) >= max(1, $minLength) && ! str_contains($value, '{{') && ! str_starts_with($value, 'cga_dev_')
            && ! str_starts_with($value, '#') && ! in_array($value, self::DEV_VALUES, true);
    }

    private function match(string $pattern, string $text): ?string
    {
        return preg_match($pattern, $text, $m) === 1 ? trim($m[1], " \t\"'") : null;
    }

    private function readFile(string $path): string
    {
        return is_file($path) ? (string) file_get_contents($path) : '';
    }

    /** @return array<string,string> KEY => value of a .env file; a comment after the value is dropped */
    private function readEnv(string $path): array
    {
        $out = [];
        foreach (preg_split('/\r?\n/', $this->readFile($path)) ?: [] as $line) {
            if (preg_match('/^\h*([A-Z0-9_]+)=(.*)$/', $line, $m) !== 1) {
                continue;
            }
            $value = trim($m[2]);
            if ($value !== '' && ($value[0] === '"' || $value[0] === "'")) {
                $value = trim($value, $value[0]);
            } else {
                $value = trim((string) preg_replace('/\s+#.*$/', '', $value));
            }
            $out[$m[1]] = $value;
        }

        return $out;
    }

    /** @param array<string,string> $b */
    private function renderMasConfig(array $b, string $issuer, string $masIssuer, string $serverName): string
    {
        $rsa = $this->indentPem($b['mas_rsa_pem']);
        $ec = $this->indentPem($b['mas_ec_pem']);
        $db = (string) env('MATRIX_MAS_DB_URI', 'postgresql://'.env('DB_USERNAME', 'fc_user').':'.rawurlencode((string) env('DB_PASSWORD')).'@postgres:5432/matrix_auth');

        // A real deployment has ONE public HTTPS issuer reachable both by the browser and by MAS, so
        // discovery_mode: oidc (vs the dev stack's split-horizon `disabled` in config.yaml).
        return <<<YAML
        # GENERATED by `php artisan matrix:setup` — do NOT edit by hand, do NOT commit (gitignored).
        # MAS (Matrix Authentication Service) for a CGA deployment: the GAME is the upstream OIDC provider
        # (K3-C), the homeserver never sees a password, only the pseudonym crosses to Matrix.
        http:
          listeners:
          - name: web
            resources:
            - name: discovery
            - name: human
            - name: oauth
            - name: compat
            - name: graphql
            - name: assets
            binds:
            - address: '[::]:8080'
          - name: internal
            resources:
            - name: health
            binds:
            - host: localhost
              port: 8081
          public_base: {$masIssuer}/
          issuer: {$masIssuer}/
        database:
          uri: {$db}
        email:
          from: '"Authentication Service" <root@localhost>'
          reply_to: '"Authentication Service" <root@localhost>'
          transport: blackhole
        secrets:
          encryption: {$b['mas_encryption']}
          keys:
          - key: |
        {$rsa}
          - key: |
        {$ec}
        passwords:
          enabled: false
        matrix:
          kind: synapse
          homeserver: {$serverName}
          secret: {$b['mas_synapse_secret']}
          endpoint: http://matrix:8008/
        upstream_oauth2:
          providers:
          - id: {$b['provider_ulid']}
            human_name: Cosmopolitan Governance App
            issuer: {$issuer}
            client_id: {$b['client_id']}
            client_secret: {$b['oidc_client_secret']}
            token_endpoint_auth_method: client_secret_post
            scope: "openid profile"
            discovery_mode: oidc
            pkce_method: always
            claims_imports:
              subject:
                template: "{{ user.sub }}"
              localpart:
                action: require
                template: "{{ user.preferred_username }}"
              displayname:
                action: suggest
                template: "{{ user.preferred_username }}"
        YAML;
    }

    /** @param array<string,string> $b */
    private function report(array $b, string $issuer, string $masIssuer, string $serverName, bool $dryRun): void
    {
        $this->line('');
        $this->info('Matched secret bundle '.($dryRun ? '(print-only — nothing written)' : 'generated'));
        $this->line("  OIDC issuer (game)   : {$issuer}");
        $this->line("  MAS issuer           : {$masIssuer}");
        $this->line("  provider id (ULID)   : {$b['provider_ulid']}");
        $this->line("  MAS upstream redirect: {$b['redirect_uri']}");
        $this->line('');
        if ($dryRun) {
            $this->comment('These would be written into the sibling config files (run without --print-only to apply):');
        } else {
            $this->comment('Synced into the sibling config files (Synapse + LiveKit read these directly):');
        }
        $this->line("  docker/matrix/appservice/registration.yaml  as_token: {$b['as_token']}");
        $this->line("  docker/matrix/appservice/registration.yaml  hs_token: {$b['hs_token']}");
        $this->line("  docker/matrix/conf.d/20-mas.yaml             secret  : {$b['mas_synapse_secret']}  (== MAS matrix.secret)");
        $this->line("  docker/livekit/livekit.yaml                  key/sec : {$b['livekit_key']} / {$b['livekit_secret']}");
    }

    /**
     * Write the regenerated secrets into the sibling config files Synapse and LiveKit read directly,
     * so every side of each handshake carries the SAME value. Targeted per-line replacements (never a
     * YAML rewrite): the appservice as_token/hs_token, the Synapse<->MAS shared secret, and the
     * LiveKit key/secret pair. A no-match is reported LOUDLY — a silent skip is the desync this exists
     * to prevent.
     *
     * @param array<string,string> $b
     */
    private function applySiblingConfigs(array $b): void
    {
        $reg = (string) ($this->option('registration-path') ?: base_path('docker/matrix/appservice/registration.yaml'));
        $this->rewriteLine($reg, '/^as_token:.*$/m', 'as_token: '.$b['as_token'], 'appservice as_token');
        $this->rewriteLine($reg, '/^hs_token:.*$/m', 'hs_token: '.$b['hs_token'], 'appservice hs_token');

        // 20-mas.yaml carries exactly one `secret:` (the Synapse<->MAS shared secret); keep its indent.
        $mas = (string) ($this->option('mas-synapse-conf-path') ?: base_path('docker/matrix/conf.d/20-mas.yaml'));
        $this->rewriteLine($mas, '/^(\h*)secret:.*$/m', '${1}secret: '.$b['mas_synapse_secret'], 'Synapse<->MAS secret');

        // livekit.yaml `keys:` holds ONE api_key: api_secret mapping — both the key name and the value
        // change, so rebuild the whole two-line block (2-space indent, matching the committed file).
        $lk = (string) ($this->option('livekit-config-path') ?: base_path('docker/livekit/livekit.yaml'));
        $this->rewriteLine($lk, '/^keys:[^\n]*\n\h+\S+:.*$/m', "keys:\n  ".$b['livekit_key'].': '.$b['livekit_secret'], 'LiveKit key/secret');
    }

    /** Replace exactly one line matching $pattern in $path with $replacement; warn loudly on no match. */
    private function rewriteLine(string $path, string $pattern, string $replacement, string $label): void
    {
        if (! is_file($path)) {
            $this->warn("  ! {$label}: {$path} not found — NOT synced. Wire it by hand before exposing the box.");

            return;
        }
        $orig = (string) file_get_contents($path);
        $count = 0;
        $new = (string) preg_replace($pattern, $replacement, $orig, 1, $count);
        if ($count < 1) {
            $this->warn("  ! {$label}: no matching line in {$path} — NOT synced (the handshake will desync). Check the file by hand.");

            return;
        }
        $this->writeFile($path, $new);
        $this->line('  [OK] '.$label.' synced -> '.str_replace(base_path().DIRECTORY_SEPARATOR, '', $path));
    }

    private function pem(array $opts): string
    {
        $res = openssl_pkey_new($opts);
        if ($res === false) {
            throw new RuntimeException('openssl key generation failed (ext-openssl required).');
        }
        openssl_pkey_export($res, $pem);

        return (string) $pem;
    }

    /** Indent each PEM line by 6 spaces for the YAML block scalar under `key: |`. */
    private function indentPem(string $pem): string
    {
        $lines = preg_split('/\r?\n/', trim($pem)) ?: [];

        return implode("\n", array_map(fn (string $l) => '      '.$l, $lines));
    }

    /** @param array<string,string> $kv */
    private function upsertEnv(string $path, array $kv): void
    {
        $contents = is_file($path) ? (string) file_get_contents($path) : '';
        foreach ($kv as $key => $value) {
            $line = $key.'='.$this->envValue($value);
            $pattern = '/^'.preg_quote($key, '/').'=.*$/m';
            if (preg_match($pattern, $contents)) {
                $contents = (string) preg_replace($pattern, $line, $contents);
            } else {
                $contents = rtrim($contents, "\n")."\n".$line."\n";
            }
        }
        $this->writeFile($path, $contents);
    }

    private function envValue(string $value): string
    {
        // Quote anything that isn't a bare token (URLs carry ://, lists carry commas).
        return preg_match('/^[A-Za-z0-9_]+$/', $value) ? $value : '"'.$value.'"';
    }

    private function writeFile(string $path, string $contents): void
    {
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new RuntimeException("Could not create directory {$dir}.");
        }
        if (file_put_contents($path, $contents) === false) {
            throw new RuntimeException("Could not write {$path}.");
        }
    }
}
