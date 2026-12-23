<?php

namespace App\Services\Messages\Translation;

use App\Services\Integrations\Integrations;
use App\Services\Matrix\Translation\TranslationProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane translate-button (W-0694). Which engine translates one message for one reader.
 *
 * The engines, in the order they are tried:
 *   node         the translation engine of this node (the bound TranslationProvider). The offline
 *                stub that only marks the text is not a translation, so it does not count.
 *   own_key      the reader's own "Assistant model" connection. Public text only.
 *   self_hosted  the reader's own "Local model" connection.
 *
 * The privacy rule: the text of a private room or a direct conversation never goes to an outside
 * or cloud service. For private text the node engine counts only when it is not a cloud engine, the
 * reader's key connection is never used, and the local model counts only when its address is on the
 * node or the home network. A name is judged by its form only, never by a DNS answer.
 *
 * Only the reader's own connections are read. A key that a household or an organization owns opens
 * through CredentialAccess (inside Integrations::load), so it is used only when its owner granted it.
 */
class MessageTranslateEngines
{
    /** The name of the offline stub provider. It marks the text and translates nothing. */
    public const STUB = 'local-stub';

    public const NOT_FOR_PRIVATE = 'Translation is not available for private messages on this box. Private messages are translated only by a translation engine on this box or by your own local model, and neither is set up. They are never sent to an outside service.';

    public const NO_CONNECTION = 'Translation needs a model. Add your own "Assistant model" or "Local model" under Connections, then try again.';

    public function __construct(
        private readonly TranslationProvider $provider,
        private readonly Integrations $integrations,
    ) {}

    /**
     * The engine for this reader, or the sentence that says why there is none.
     * With $open false nothing is opened: only the saved settings are read (for the status of a page).
     *
     * @return array{engine?: array{kind: string, id: string, shared: bool, llm?: array<string, string>}, refusal?: string}
     */
    public function pick(string $userId, bool $private, bool $open): array
    {
        if ($this->nodeReady() && ! ($private && $this->provider->isCloud())) {
            return ['engine' => ['kind' => 'node', 'id' => 'node:'.mb_substr($this->provider->name(), 0, 60), 'shared' => true]];
        }
        if (! $private) {
            $own = $open ? $this->openModel($userId, 'model', true) : $this->savedModel($userId, 'model', true);
            if ($own !== null) {
                return ['engine' => ['kind' => 'model', 'id' => 'own_key', 'shared' => false, 'llm' => $own]];
            }
        }
        $local = $open ? $this->openModel($userId, 'local_model', false) : $this->savedModel($userId, 'local_model', false);
        if ($local !== null && (! $private || self::onNode((string) $local['endpoint']))) {
            return ['engine' => ['kind' => 'model', 'id' => 'self_hosted', 'shared' => false, 'llm' => $local]];
        }

        return ['refusal' => $private ? __(self::NOT_FOR_PRIVATE) : __(self::NO_CONNECTION)];
    }

    /** True when the node has a real translation engine. */
    public function nodeReady(): bool
    {
        return $this->provider->name() !== self::STUB;
    }

    /** The node engine itself, for the gate. */
    public function provider(): TranslationProvider
    {
        return $this->provider;
    }

    /**
     * True when an address is on this node or the home network: a loopback or private IP address,
     * "localhost", a name with one label (a service on the node), or a name under a local-only zone.
     */
    public static function onNode(string $url): bool
    {
        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));
        if ($host === '') {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            // An IPv4 address written inside IPv6 (::ffff:a.b.c.d) is judged as the IPv4 address.
            // PHP counts the whole mapped range as reserved, which would pass a public address.
            $bin = @inet_pton($host);
            if (is_string($bin) && strlen($bin) === 16 && str_starts_with($bin, str_repeat("\0", 10)."\xff\xff")) {
                $host = (string) inet_ntop(substr($bin, 12));
            }
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            // A private or reserved address is not on the public internet.
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        }
        if ($host === 'localhost' || ! str_contains($host, '.')) {
            return true;
        }
        foreach (['.localhost', '.local', '.lan', '.home.arpa', '.internal'] as $zone) {
            if (str_ends_with($host, $zone)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A connection of the reader opened for use, or null. A key connection needs its key.
     *
     * @return array{endpoint: string, model: string, key: string}|null
     */
    private function openModel(string $userId, string $provider, bool $needsKey): ?array
    {
        $c = $this->integrations->load($userId, $provider);
        if (! $c || empty($c['config']['endpoint']) || empty($c['config']['model']) || ($needsKey && empty($c['secret']))) {
            return null;
        }

        return ['endpoint' => (string) $c['config']['endpoint'], 'model' => (string) $c['config']['model'], 'key' => (string) ($c['secret'] ?? '')];
    }

    /**
     * What the saved row of a connection says, without opening its key.
     *
     * @return array{endpoint: string, model: string, key: string}|null
     */
    private function savedModel(string $userId, string $provider, bool $needsKey): ?array
    {
        if (! Schema::hasTable('user_integrations')) {
            return null;
        }
        $row = DB::table('user_integrations')->where('user_id', $userId)->where('provider', $provider)->first(['config', 'secret_id', 'enabled']);
        if (! $row || ! $row->enabled || ($needsKey && $row->secret_id === null)) {
            return null;
        }
        $config = json_decode((string) $row->config, true) ?: [];
        if (empty($config['endpoint']) || empty($config['model'])) {
            return null;
        }

        return ['endpoint' => (string) $config['endpoint'], 'model' => (string) $config['model'], 'key' => ''];
    }
}
