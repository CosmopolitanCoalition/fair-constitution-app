<?php

namespace App\Services\Node;

use App\Services\Federation\BrokerCredentialService;
use App\Services\Federation\CloudflareZone;
use App\Services\Federation\NodeRecords;
use App\Services\Signing\SigningProgram;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * W-0539 - makes the tunnel of this box at the provider, so no person opens the provider's page.
 *
 * The box uses the DNS key it keeps for the domain, or a key the owner pastes one time (that one is not
 * stored). With the key it finds the account of the domain, makes a tunnel or takes the one this box
 * made before, sends the name to the web server of this box, writes the DNS record of the name, and
 * hands the tunnel token to PublicAccess, which seals it and starts the tunnel.
 *
 * The key and the token are never in an answer. A record that a person made is not changed.
 */
class TunnelMaker
{
    public function __construct(private readonly BrokerCredentialService $credentials, private readonly PublicAccess $access) {}

    /** The domain whose stored key covers this name, or null. */
    public function keyFor(string $host): ?string
    {
        $best = null;
        foreach ($this->credentials->domains() as $domain) {
            if (NodeRecords::under($host, $domain) && strlen($domain) > strlen((string) $best)) {
                $best = $domain;
            }
        }

        return $best;
    }

    /** @return list<string> the domains this box keeps a DNS key for */
    public function domains(): array
    {
        return $this->credentials->domains();
    }

    /**
     * Makes the tunnel and starts it. `words` says what was done, or why not.
     *
     * @return array{ok: bool, words: string}
     */
    public function make(string $userId, string $host, string $key = ''): array
    {
        $no = fn (string $words) => ['ok' => false, 'words' => $words];
        $host = (string) PublicAccess::host($host);
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $no(__('Give the address as a name, for example home.example.org.'));
        }
        if (! $this->access->ready()) {
            return $no(__('This box cannot store the address yet. Run the database update first.'));
        }
        $key = trim($key);
        if (strlen($key) > 512 || preg_match('/\s/', $key) === 1) {
            return $no(__('The key is one word of at most 512 characters. Paste it again.'));
        }
        if ($key === '') {
            $domain = $this->keyFor($host);
            $key = (string) ($domain === null ? '' : $this->credentials->tokenFor($domain));
        }
        if ($key === '') {
            return $no(__('This box keeps no key for the domain of that name. Paste a key, or store one in the guide Certificates of this box.'));
        }

        try {
            $zone = CloudflareZone::nearest($host, $key);
            if ($zone === null) {
                return $no(__('This key shows no domain that holds the name :name.', ['name' => $host]));
            }
            $account = (string) ($zone['account']['id'] ?? '');
            if (preg_match('/^[A-Za-z0-9]{1,64}$/', $account) !== 1) {
                return $no(__('This key does not show the account of the domain. Make a key with the right to edit tunnels.'));
            }
            $tunnels = "/accounts/{$account}/cfd_tunnel";
            $name = self::tunnelName($host);
            $found = CloudflareZone::call($key, 'GET', $tunnels, ['name' => $name, 'is_deleted' => 'false', 'per_page' => 1]);
            if (in_array($found->status(), [401, 403], true)) {
                return $no(__('This key may not make tunnels. At the provider, give the key the right "Cloudflare Tunnel: Edit" for the account, and try again.'));
            }
            $id = (string) ($found->json('result.0.id') ?? '');
            if ($id === '') {
                $made = CloudflareZone::call($key, 'POST', $tunnels, ['name' => $name, 'config_src' => 'cloudflare']);
                if (in_array($made->status(), [401, 403], true)) {
                    return $no(__('This key may not make tunnels. At the provider, give the key the right "Cloudflare Tunnel: Edit" for the account, and try again.'));
                }
                $id = (string) ($made->json('result.id') ?? '');
            }
            if (preg_match('/^[A-Za-z0-9-]{8,64}$/', $id) !== 1) {
                return $no(__('The provider did not make the tunnel. Try again in a few minutes.'));
            }
            $route = CloudflareZone::call($key, 'PUT', $tunnels.'/'.$id.'/configurations', ['config' => ['ingress' => self::ingress([$host, app(SigningProgram::class)->address()])]]);
            if (! CloudflareZone::ok($route)) {
                return $no(__('The tunnel is made, and the provider did not take its address. Try again in a few minutes.'));
            }
            $record = CloudflareZone::put((string) $zone['id'], $key, ['type' => 'CNAME', 'host' => $host, 'value' => $id.'.cfargotunnel.com'], true);
            if ($record === 'conflict') {
                return $no(__('Another record stands on the name :name. Remove it at the DNS page, or choose another name.', ['name' => $host]));
            }
            if ($record === 'refused') {
                return $no(__('The key may not change the DNS record of :name. Make a key with the right to edit DNS.', ['name' => $host]));
            }
            $answer = CloudflareZone::call($key, 'GET', $tunnels.'/'.$id.'/token');
            $token = CloudflareZone::ok($answer) && is_string($answer->json('result')) ? $answer->json('result') : '';
        } catch (Throwable) {
            return $no(__('The provider did not answer. Try again in a few minutes.'));
        }
        if (! is_string(PublicAccess::token($token))) {
            return $no(__('The provider gave no token for the tunnel. Try again in a few minutes.'));
        }
        try {
            $this->access->save($userId, ['method' => 'tunnel', 'host' => $host, 'token' => $token]);
        } catch (ValidationException $e) {
            return $no((string) collect($e->errors())->flatten()->first());
        }
        $words = __('The tunnel for :name is made. The box starts it now. This can take a minute.', ['name' => $host]);

        return ['ok' => true, 'words' => $words.self::certificateNote($host, (string) $zone['name'])];
    }

    /**
     * Row W-1115: adds one more name to the tunnel this box made, with its DNS record. The names the tunnel
     * already has stay. A tunnel a person made at the provider is not changed: the words say what to type there.
     *
     * @return array{ok: bool, words: string}
     */
    public function addName(string $host): array
    {
        $no = fn (string $words) => ['ok' => false, 'words' => $words];
        $host = (string) PublicAccess::host($host);
        $own = $this->access->ready() ? $this->access->state(false) : ['host' => null, 'method' => null];
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $no(__('Save the name first.'));
        }
        if ($own['host'] === null || $own['method'] !== 'tunnel') {
            return $no(__('This box has no tunnel. Make one on the page Reach this box from outside, or send the name to this box in your DNS page.'));
        }
        $domain = $this->keyFor($host);
        $key = (string) ($domain === null ? '' : $this->credentials->tokenFor($domain));
        if ($key === '') {
            return $no(__('This box keeps no key for the domain of that name. Open your tunnel at the provider and add the name there. The service is :service.', ['service' => PublicAccess::SERVICE_URL]));
        }
        try {
            $zone = CloudflareZone::nearest($host, $key);
            $account = (string) ($zone['account']['id'] ?? '');
            if ($zone === null || preg_match('/^[A-Za-z0-9]{1,64}$/', $account) !== 1) {
                return $no(__('This key shows no domain that holds the name :name.', ['name' => $host]));
            }
            $tunnels = "/accounts/{$account}/cfd_tunnel";
            $found = CloudflareZone::call($key, 'GET', $tunnels, ['name' => self::tunnelName((string) $own['host']), 'is_deleted' => 'false', 'per_page' => 1]);
            $id = (string) ($found->json('result.0.id') ?? '');
            if (preg_match('/^[A-Za-z0-9-]{8,64}$/', $id) !== 1) {
                return $no(__('This box did not make its tunnel itself. Open your tunnel at the provider and add the name there. The service is :service.', ['service' => PublicAccess::SERVICE_URL]));
            }
            $now = CloudflareZone::call($key, 'GET', $tunnels.'/'.$id.'/configurations');
            if (! CloudflareZone::ok($now)) {
                return $no(__('The provider did not answer. Try again in a few minutes.'));
            }
            $have = array_values(array_filter((array) ($now->json('result.config.ingress') ?? []), fn ($rule) => is_array($rule) && ! empty($rule['hostname']) && $rule['hostname'] !== $host));
            $config = (array) ($now->json('result.config') ?? []);
            $config['ingress'] = [...($have === [] ? array_slice(self::ingress([(string) $own['host']]), 0, 1) : $have), ...self::ingress([$host])];
            if (! CloudflareZone::ok(CloudflareZone::call($key, 'PUT', $tunnels.'/'.$id.'/configurations', ['config' => $config]))) {
                return $no(__('The provider did not take the name. Try again in a few minutes.'));
            }
            $record = CloudflareZone::put((string) $zone['id'], $key, ['type' => 'CNAME', 'host' => $host, 'value' => $id.'.cfargotunnel.com'], true);
        } catch (Throwable) {
            return $no(__('The provider did not answer. Try again in a few minutes.'));
        }
        if ($record === 'conflict') {
            return $no(__('Another record stands on the name :name. Remove it at the DNS page, or choose another name.', ['name' => $host]));
        }
        if ($record === 'refused') {
            return $no(__('The key may not change the DNS record of :name. Make a key with the right to edit DNS.', ['name' => $host]));
        }

        return ['ok' => true, 'words' => __('The tunnel carries :name now.', ['name' => $host]).self::certificateNote($host, (string) $zone['name'])];
    }

    /** The name of the tunnel this box makes for a host name. */
    private static function tunnelName(string $host): string
    {
        return 'statecraft-'.Str::slug(str_replace('.', '-', $host));
    }

    /** The rules of the tunnel: each name goes to the web server of this box, every other name to "not found". */
    private static function ingress(array $hosts): array
    {
        return [...array_map(fn ($h) => ['hostname' => $h, 'service' => PublicAccess::SERVICE_URL], array_values(array_unique(array_filter($hosts)))), ['service' => 'http_status:404']];
    }

    /** The free certificate of the provider covers the domain and one label before it. */
    private static function certificateNote(string $host, string $domain): string
    {
        return substr_count($host, '.') - substr_count($domain, '.') > 1
            ? ' '.__('The name has more than one part before :domain. The free certificate of the provider does not cover such a name. A shorter name works.', ['domain' => $domain]) : '';
    }
}
