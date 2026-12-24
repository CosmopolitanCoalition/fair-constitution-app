<?php

namespace App\Services\Node;

use App\Services\Federation\BrokerCredentialService;
use App\Services\Federation\CloudflareZone;
use App\Services\Federation\NodeRecords;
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
            $name = 'statecraft-'.Str::slug(str_replace('.', '-', $host));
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
            $route = CloudflareZone::call($key, 'PUT', $tunnels.'/'.$id.'/configurations', ['config' => ['ingress' => [
                ['hostname' => $host, 'service' => PublicAccess::SERVICE_URL],
                ['service' => 'http_status:404'],
            ]]]);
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
        // The free certificate of the provider covers the domain and one label before it.
        if (substr_count($host, '.') - substr_count((string) $zone['name'], '.') > 1) {
            $words .= ' '.__('The name has more than one part before :domain. The free certificate of the provider does not cover such a name. A shorter name works.', ['domain' => (string) $zone['name']]);
        }

        return ['ok' => true, 'words' => $words];
    }
}
