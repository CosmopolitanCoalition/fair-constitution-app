<?php

namespace App\Services\Federation;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * W-0824 - takes the DNS key of one domain from a guide step and puts it into the store of this
 * box (BrokerCredentialService). The person gives the domain and the key. The zone id is not a
 * secret and is not asked: the box asks the provider for the zone of that exact name with the key.
 * A key that the provider does not accept for the domain is not stored.
 *
 * The key is never returned, never logged and never part of a message.
 */
class DnsKeyIntake
{
    private const API = 'https://api.cloudflare.com/client/v4';

    public function __construct(private readonly BrokerCredentialService $credentials) {}

    /** Stores the key. Returns a message when refused. */
    public function store(string $domain, string $token): ?string
    {
        $domain = strtolower(trim($domain, " \t\n\r."));
        if (strlen($domain) > 253 || preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/', $domain) !== 1) {
            return __('Give the domain as a name, for example example.org.');
        }
        // The same limit as the page: one word, at most 512 characters.
        if ($token === '' || strlen($token) > 512 || preg_match('/\s/', $token) === 1) {
            return __('The key is one word of at most 512 characters. Paste it again.');
        }
        try {
            $r = Http::withToken($token)->acceptJson()->timeout(20)->get(self::API.'/zones', ['name' => $domain, 'per_page' => 1]);
        } catch (Throwable) {
            return __('The DNS provider did not answer. Nothing is stored. Try again in a few minutes.');
        }
        $zone = $r->successful() ? $r->json('result.0') : null;
        $id = is_array($zone) && strtolower((string) ($zone['name'] ?? '')) === $domain ? (string) ($zone['id'] ?? '') : '';
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) !== 1) {
            return __('The DNS provider shows no zone named :domain to this key. Nothing is stored.', ['domain' => $domain]);
        }
        if (! in_array('#dns_records:edit', array_map('strval', (array) ($zone['permissions'] ?? [])), true)) {
            return __('This key may not change the DNS records of :domain. Nothing is stored. Make a key with the right to edit DNS.', ['domain' => $domain]);
        }
        $this->credentials->setCredential($domain, $id, $token);

        return null;
    }
}
