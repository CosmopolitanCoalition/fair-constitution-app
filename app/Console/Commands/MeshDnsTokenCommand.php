<?php

namespace App\Console\Commands;

use App\Services\Federation\BrokerCredentialService;
use App\Support\SecretInput;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * W-0824 - puts the DNS key of one domain into the store of this box (the store the page
 * /operator/dns shows and the certificate issuer reads), without a page. The key comes on standard
 * input by a pipe, for example from the machine that holds it:
 *
 *   ssh other-machine 'the command that prints the key and nothing else' \
 *     | docker compose exec -T app php artisan mesh:dns-token example.org
 *
 * The key is never printed, never logged and never an argument. With --check the command asks the
 * provider what the stored key may do and prints only names: the zone, the permission names, and
 * whether the key may list tunnels. With --forget the stored key of the domain is removed.
 */
class MeshDnsTokenCommand extends Command
{
    protected $signature = 'mesh:dns-token {domain : The domain the key is for, for example example.org}
        {--zone-id= : The zone id at the provider (not a secret). Without it the command asks the provider with the key}
        {--check : Print what the stored key may do: zone name and permission names only}
        {--forget : Remove the stored key of the domain}';

    protected $description = 'Store the DNS key of a domain from standard input, or check or remove the stored one';

    private const API = 'https://api.cloudflare.com/client/v4';

    public function handle(BrokerCredentialService $credentials, SecretInput $input): int
    {
        $domain = strtolower(trim((string) $this->argument('domain')));
        if (! preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/', $domain) || strlen($domain) > 253) {
            $this->error('Give the domain as a name, for example example.org.');

            return self::FAILURE;
        }

        if ($this->option('forget')) {
            if (! $credentials->has($domain)) {
                $this->info('No key is stored for '.$domain.'.');

                return self::SUCCESS;
            }
            $credentials->forget($domain);
            $this->info('The key of '.$domain.' is removed from this box.');

            return self::SUCCESS;
        }

        if ($this->option('check')) {
            $token = $credentials->tokenFor($domain);
            if ($token === null) {
                $this->error('No key is stored for '.$domain.'.');

                return self::FAILURE;
            }

            return $this->report($domain, $token);
        }

        if ($input->isTerminal()) {
            $this->error('Send the key by a pipe on standard input. It is not typed here and it is never an argument.');

            return self::FAILURE;
        }
        $token = $input->read();
        // The same limit as the page: one word, at most 512 characters.
        if ($token === '' || strlen($token) > 512 || preg_match('/\s/', $token)) {
            $this->error('Nothing usable came on standard input. The key is one word of at most 512 characters.');

            return self::FAILURE;
        }

        $zoneId = trim((string) $this->option('zone-id'));
        if ($zoneId === '') {
            $zone = $this->zone($domain, $token);
            if ($zone === null) {
                $this->error('The provider shows no zone named '.$domain.' to this key. Nothing is stored. Give --zone-id to store it without this question.');

                return self::FAILURE;
            }
            $zoneId = (string) $zone['id'];
        }
        if (! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $zoneId)) {
            $this->error('The zone id is letters and digits, at most 64.');

            return self::FAILURE;
        }

        $credentials->setCredential($domain, $zoneId, $token);
        $this->info('The key of '.$domain.' is stored on this box (zone '.$zoneId.'). It is encrypted and it is not sent to another box.');

        return self::SUCCESS;
    }

    /** Prints the zone name, the permission names and the tunnel answer. Never the key. */
    private function report(string $domain, string $token): int
    {
        $zone = $this->zone($domain, $token);
        if ($zone === null) {
            $this->error('The provider shows no zone named '.$domain.' to the stored key.');

            return self::FAILURE;
        }
        $names = array_values(array_filter(array_map('strval', (array) ($zone['permissions'] ?? []))));
        sort($names);
        $this->line('zone: '.(string) ($zone['name'] ?? $domain));
        $this->line('permissions: '.($names === [] ? 'none named' : implode(', ', $names)));
        $this->line('may change DNS records: '.(in_array('#dns_records:edit', $names, true) ? 'yes' : 'no'));

        $account = (string) ($zone['account']['id'] ?? '');
        $tunnels = 'not known';
        if (preg_match('/^[A-Za-z0-9]{1,64}$/', $account)) {
            try {
                $r = Http::withToken($token)->acceptJson()->timeout(20)->get(self::API.'/accounts/'.$account.'/cfd_tunnel', ['per_page' => 1]);
                $tunnels = $r->successful() ? 'yes' : ($r->status() === 403 || $r->status() === 401 ? 'no' : 'not known (answer '.$r->status().')');
            } catch (Throwable) {
                $tunnels = 'not known (no answer)';
            }
        }
        $this->line('may list tunnels: '.$tunnels);

        return self::SUCCESS;
    }

    /** @return array<string,mixed>|null the zone of this exact name as the provider shows it to the key */
    private function zone(string $domain, string $token): ?array
    {
        try {
            $r = Http::withToken($token)->acceptJson()->timeout(20)->get(self::API.'/zones', ['name' => $domain, 'per_page' => 1]);
        } catch (Throwable) {
            return null;
        }
        $zone = $r->successful() ? ($r->json('result.0') ?? null) : null;

        return is_array($zone) && isset($zone['id']) && strtolower((string) ($zone['name'] ?? '')) === $domain ? $zone : null;
    }
}
