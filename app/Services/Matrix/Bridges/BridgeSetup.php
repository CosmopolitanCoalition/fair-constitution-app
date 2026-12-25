<?php

namespace App\Services\Matrix\Bridges;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * W-1118 - what `php artisan matrix:setup --bridge=<service>` makes for the bridges of a box.
 *
 *   registrations  docker/matrix/conf.d/bridges/<service>.yaml for each bridge, and puppet.yaml. The chat
 *                  server (Synapse) reads them through docker/matrix/conf.d/40-bridges.yaml. All of them are
 *                  written at once, so the start of a second bridge does not stop the chats.
 *   config         storage/app/bridge-<service>/config.yaml, the settings of one bridge. The bridge adds
 *                  its own defaults to the file when it starts.
 *   database       one database and one database user per bridge. The user owns that database and has no
 *                  right in any other one.
 *
 * Every secret is a line of .env. A line that is there is kept. The files are made from those lines
 * each time, so the two sides of a pair always agree. No secret is printed, and none is in git.
 *
 * The files are JSON. JSON is valid YAML, and it needs no YAML writer.
 *
 * What the settings say:
 *   - a room of a bridge stays on this box (m.federate is false), so it goes to no other box of the mesh;
 *   - each person has rooms of their own, also when two people of the box are in the same outside group;
 *   - only people of this box may use a bridge, and nobody is its administrator;
 *   - the rooms are not end-to-end encrypted on this box, because the box shows them on its pages;
 *   - a bridge writes no message text to its log.
 */
class BridgeSetup
{
    /** The folder of the registrations, under docker/matrix/conf.d. The chat server sees it as /data/conf.d/bridges. */
    public const FOLDER = 'bridges';

    public const LIST_FILE = '40-bridges.yaml';

    private const HISTORY = 50; // messages of each chat that come in at the first link

    /** The .env name of one secret of one bridge. @param 'AS_TOKEN'|'HS_TOKEN'|'API_SECRET'|'DB_PASSWORD' $kind */
    public static function env(string $id, string $kind): string
    {
        return 'MATRIX_BRIDGE_'.strtoupper($id).'_'.$kind;
    }

    /**
     * Every secret of the bridges, by .env name: the value of .env, else a new one.
     *
     * @param  array<string, string>  $env  the lines of .env
     * @return array<string, string>
     */
    public function secrets(array $env, bool $rotate = false): array
    {
        $out = [];
        foreach ([...array_keys(BridgeCatalog::SERVICES), BridgeCatalog::PUPPET] as $id) {
            foreach ($id === BridgeCatalog::PUPPET ? ['AS_TOKEN', 'HS_TOKEN'] : ['AS_TOKEN', 'HS_TOKEN', 'API_SECRET', 'DB_PASSWORD'] as $kind) {
                $name = self::env($id, $kind);
                $held = trim((string) ($env[$name] ?? ''));
                $out[$name] = ! $rotate && preg_match('/^[A-Za-z0-9_]{32,}$/', $held) === 1 ? $held : bin2hex(random_bytes(32));
            }
        }

        return $out;
    }

    /**
     * The registration of one bridge, in the form the bridge itself would write it.
     *
     * @param  array<string, string>  $secrets
     * @return array<string, mixed>
     */
    public function registration(string $id, array $secrets, string $domain): array
    {
        $s = BridgeCatalog::SERVICES[$id];
        $host = preg_quote($domain);

        return [
            'id' => $id,
            'url' => self::address($id),
            'as_token' => $secrets[self::env($id, 'AS_TOKEN')],
            'hs_token' => $secrets[self::env($id, 'HS_TOKEN')],
            'sender_localpart' => 'cga-bridge-'.$id,
            'rate_limited' => false,
            'namespaces' => [
                'users' => [
                    ['regex' => '^@'.preg_quote($s['bot']).':'.$host.'$', 'exclusive' => true],
                    ['regex' => '^@'.preg_quote($s['prefix']).'.*:'.$host.'$', 'exclusive' => true],
                ],
                'aliases' => [], 'rooms' => [],
            ],
            'de.sorunome.msc2409.push_ephemeral' => true,
            'receive_ephemeral' => true,
        ];
    }

    /**
     * The shared registration that lets a bridge write as the person. It covers the people of this box
     * (@u-...) and no other name. It has no address, so the chat server sends nothing to it.
     *
     * @param  array<string, string>  $secrets
     * @return array<string, mixed>
     */
    public function puppet(array $secrets, string $domain): array
    {
        return [
            'id' => 'cga-bridge-puppet',
            'url' => null,
            'as_token' => $secrets[self::env(BridgeCatalog::PUPPET, 'AS_TOKEN')],
            'hs_token' => $secrets[self::env(BridgeCatalog::PUPPET, 'HS_TOKEN')],
            'sender_localpart' => 'cga-bridge-puppet',
            'rate_limited' => false,
            'namespaces' => ['users' => [['regex' => '^@u-.*:'.preg_quote($domain).'$', 'exclusive' => false]], 'aliases' => [], 'rooms' => []],
        ];
    }

    /**
     * Writes the registrations and the list of them, each file only when its text changes: the host
     * step starts the chat server again when a file is newer than the chat server.
     *
     * @param  array<string, string>  $secrets
     * @return bool true when a file changed
     */
    public function writeRegistrations(array $secrets, string $domain, string $confDir): bool
    {
        $files = [];
        foreach (array_keys(BridgeCatalog::SERVICES) as $id) {
            $files[$id] = $this->registration($id, $secrets, $domain);
        }
        $files[BridgeCatalog::PUPPET] = $this->puppet($secrets, $domain);

        $changed = false;
        foreach ($files as $name => $data) {
            $changed = self::put($confDir.'/'.self::FOLDER.'/'.$name.'.yaml', self::json($data)) || $changed;
        }
        // The list is written last. It replaces the list of 30-appservice.yaml, so it names that registration too.
        $list = ['/data/appservice-registration.yaml', ...array_map(fn ($name) => '/data/conf.d/'.self::FOLDER.'/'.$name.'.yaml', array_keys($files))];

        return self::put($confDir.'/'.self::LIST_FILE, self::json(['app_service_config_files' => $list])) || $changed;
    }

    /**
     * The settings of one bridge. What is not here keeps the default of its makers.
     *
     * @param  array<string, string>  $secrets
     * @param  array{number: int, hash: string}|null  $telegram  the two values of the app at my.telegram.org
     * @return array<string, mixed>
     */
    public function config(string $id, array $secrets, string $domain, ?array $telegram = null): array
    {
        $s = BridgeCatalog::SERVICES[$id];
        $database = ['type' => 'postgres', 'uri' => $this->databaseUri($id, $secrets[self::env($id, 'DB_PASSWORD')]), 'max_open_conns' => 4, 'max_idle_conns' => 1];
        $homeserver = ['address' => rtrim((string) config('matrix.synapse_url', 'http://matrix:8008'), '/'), 'domain' => $domain, 'software' => 'standard'];
        $appservice = [
            'address' => self::address($id), 'hostname' => '0.0.0.0', 'port' => $s['port'], 'id' => $id,
            'bot' => ['username' => $s['bot'], 'displayname' => $s['name'], 'avatar' => ''],
            'ephemeral_events' => true,
            'as_token' => $secrets[self::env($id, 'AS_TOKEN')], 'hs_token' => $secrets[self::env($id, 'HS_TOKEN')],
        ];
        $puppet = [$domain => 'as_token:'.$secrets[self::env(BridgeCatalog::PUPPET, 'AS_TOKEN')]];
        $provisioning = ['shared_secret' => $secrets[self::env($id, 'API_SECRET')], 'debug_endpoints' => false];
        $permissions = [$domain => 'user'];
        $logging = ['min_level' => 'info', 'writers' => [['type' => 'stdout', 'format' => 'json']]];

        if ($s['api'] === 'v1') {
            // The Discord bridge has the older layout: the parts below stand under "bridge" and "appservice".
            return [
                'homeserver' => $homeserver,
                'appservice' => $appservice + ['database' => $database],
                'bridge' => [
                    'username_template' => $s['prefix'].'{{.}}',
                    'private_chat_portal_meta' => 'always',
                    'message_status_events' => true, 'message_error_notices' => false, 'delivery_receipts' => false,
                    'restricted_rooms' => false, 'federate_rooms' => false, 'sync_direct_chat_list' => false,
                    'double_puppet_allow_discovery' => false, 'login_shared_secret_map' => $puppet,
                    'backfill' => ['forward_limits' => ['initial' => ['dm' => self::HISTORY, 'channel' => self::HISTORY, 'thread' => 0], 'missed' => ['dm' => 200, 'channel' => 200, 'thread' => 0]]],
                    'encryption' => ['allow' => false, 'default' => false],
                    'provisioning' => ['prefix' => '/_matrix/provision'] + $provisioning,
                    'permissions' => $permissions,
                ],
                'logging' => $logging,
            ];
        }

        return [
            'network' => match ($id) {
                // A status post is not a chat, so it makes no room.
                'whatsapp' => ['enable_status_broadcast' => false, 'history_sync' => ['max_initial_conversations' => self::HISTORY]],
                'telegram' => ['api_id' => (int) ($telegram['number'] ?? 0), 'api_hash' => (string) ($telegram['hash'] ?? '')],
                default => ['sync_contacts_on_startup' => true],
            },
            'bridge' => [
                'personal_filtering_spaces' => false, 'private_chat_portal_meta' => true,
                'split_portals' => true,
                'relay' => ['enabled' => false],
                'permissions' => $permissions,
            ],
            'database' => $database,
            'homeserver' => $homeserver,
            'appservice' => $appservice + ['username_template' => $s['prefix'].'{{.}}'],
            // A message that did not go out comes back as a status event, never as a text in the chat.
            'matrix' => ['message_status_events' => true, 'message_error_notices' => false, 'delivery_receipts' => false, 'federate_rooms' => false],
            'provisioning' => $provisioning + ['allow_matrix_auth' => false],
            'backfill' => ['enabled' => true, 'max_initial_messages' => self::HISTORY, 'max_catchup_messages' => 500],
            'double_puppet' => ['servers' => (object) [], 'allow_discovery' => false, 'secrets' => $puppet],
            'encryption' => ['allow' => false, 'default' => false, 'require' => false],
            'logging' => $logging,
        ];
    }

    /**
     * Writes the settings and the registration of one bridge into its own folder. The bridge adds to its
     * settings file, so the file is written each time. The stamp docker/matrix/conf.d/bridges/<service>.stamp
     * changes only when these settings change: the host step starts a bridge again that is older than it.
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $registration
     */
    public function writeConfig(string $id, array $config, array $registration, string $confDir): bool
    {
        $dir = self::dir($id);
        // The start script of the container looks for this file. Without it the bridge makes tokens of its own.
        self::put($dir.'/registration.yaml', self::json($registration), true);
        self::put($dir.'/config.yaml', self::json($config), true);

        return self::put($confDir.'/'.self::FOLDER.'/'.$id.'.stamp', hash('sha256', self::json([$config, $registration]))."\n");
    }

    /** The folder of one bridge on the box. It is the /data folder of the container. */
    public static function dir(string $id): string
    {
        return rtrim((string) (config('matrix.bridges.data_path') ?: storage_path('app')), '/').'/bridge-'.$id;
    }

    /** Where the bridge answers inside the box network. */
    public static function address(string $id): string
    {
        return 'http://'.BridgeCatalog::SERVICES[$id]['service'].':'.BridgeCatalog::SERVICES[$id]['port'];
    }

    private function databaseUri(string $id, string $password): string
    {
        $c = (array) config('database.connections.'.config('database.default'));
        $pg = ($c['driver'] ?? '') === 'pgsql';
        $name = BridgeCatalog::SERVICES[$id]['database'];

        return 'postgres://'.$name.':'.$password.'@'.($pg && is_string($c['host'] ?? null) ? $c['host'] : 'postgres').':'.($pg ? (int) ($c['port'] ?? 5432) : 5432).'/'.$name.'?sslmode=disable';
    }

    /**
     * Makes the database and the database user of one bridge, or gives the user the password of .env again.
     * Returns false on a box whose own database is not PostgreSQL (a test).
     */
    public function database(string $id, string $password): bool
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'pgsql') {
            return false;
        }
        $pdo = $connection->getPdo();
        $name = BridgeCatalog::SERVICES[$id]['database'];
        $has = function (string $sql) use ($pdo, $name): bool {
            $q = $pdo->prepare($sql);
            $q->execute([$name]);

            return $q->fetchColumn() !== false;
        };
        // PDO and not DB::statement: a statement that holds a password must not reach a query log of the app.
        foreach ($this->databaseStatements($name, $password, $has('SELECT 1 FROM pg_roles WHERE rolname = ?'), $has('SELECT 1 FROM pg_database WHERE datname = ?')) as $sql) {
            try {
                $pdo->exec($sql);
            } catch (\PDOException $e) {
                // The text of the error can repeat the statement, so only its code goes on.
                throw new RuntimeException(__('The database of the bridge could not be made (database code :code).', ['code' => $e->getCode()]));
            }
        }

        return true;
    }

    /** @return list<string> the statements, in order. Each is safe on a database in use: nothing of another database is read or locked. */
    public function databaseStatements(string $name, string $password, bool $hasUser, bool $hasDatabase): array
    {
        if (preg_match('/^bridge_[a-z]{3,20}$/', $name) !== 1 || preg_match('/^[A-Za-z0-9_]{32,}$/', $password) !== 1) {
            throw new RuntimeException(__('The name or the password of the bridge database has an unexpected form.'));
        }

        return array_values(array_filter([
            // The password is not written to the log of the database.
            "SET log_statement = 'none'", 'SET log_min_duration_statement = -1', 'SET log_min_error_statement = panic',
            ($hasUser ? 'ALTER' : 'CREATE')." ROLE $name WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION CONNECTION LIMIT 10 PASSWORD '$password'",
            'RESET log_statement', 'RESET log_min_duration_statement', 'RESET log_min_error_statement',
            $hasDatabase ? null : "CREATE DATABASE $name WITH OWNER $name ENCODING 'UTF8' LC_COLLATE 'C' LC_CTYPE 'C' TEMPLATE template0",
            "REVOKE ALL ON DATABASE $name FROM PUBLIC",
        ]));
    }

    private static function json(array $data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    }

    /** Writes a file that only its owner reads. With $always false, an equal file is left alone, with its age. */
    private static function put(string $path, string $text, bool $always = false): bool
    {
        if (! $always && is_file($path) && file_get_contents($path) === $text) {
            return false;
        }
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new RuntimeException(__('The folder :dir could not be made.', ['dir' => $dir]));
        }
        if (! is_file($path)) {
            @touch($path);
        }
        @chmod($path, 0600);
        if (@file_put_contents($path, $text) === false) {
            throw new RuntimeException(__('The file :path could not be written.', ['path' => $path]));
        }

        return true;
    }
}
