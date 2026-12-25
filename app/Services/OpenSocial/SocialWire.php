<?php

namespace App\Services\OpenSocial;

use App\Services\ProfileCard\ProofFetcher;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

/**
 * W-1114. Every call of the open social protocol to an outside server.
 *
 * The addresses come from other servers, so none is trusted: only https on the public internet is called,
 * the call goes to the number that was checked, a redirect of a read is checked again and stays on the same
 * host, a redirect of a delivery is not followed, and an answer is read up to a limit.
 */
class SocialWire
{
    public const TYPE = 'application/activity+json';

    private const ACCEPT = 'application/activity+json, application/ld+json; profile="https://www.w3.org/ns/activitystreams"';

    public function __construct(private readonly ProofFetcher $addresses) {}

    /**
     * Reads one document, signed by $profile, because some servers answer signed reads only.
     *
     * @return array<string, mixed>|null
     */
    public function read(string $url, object $profile): ?array
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        for ($hop = 0; $hop < 3; $hop++) {
            [$status, $body, $next, $type] = $this->call('GET', $url, null, $profile);
            if ($status >= 300 && $status < 400 && str_starts_with($next, 'https://') && strtolower((string) parse_url($next, PHP_URL_HOST)) === $host) {
                $url = $next;

                continue;
            }
            // Only a document of the protocol counts. A file that somebody sent to that server is not an account of it.
            $doc = $status === 200 && self::isDocument($type) ? json_decode($body, true, 32) : null;

            return is_array($doc) && ! array_is_list($doc) ? $doc : null;
        }

        return null;
    }

    /** Delivers one message. Answers the status of the server, or 0 when it did not answer, or 400 when the address may not be called. */
    public function deliver(string $inbox, string $body, object $profile): int
    {
        return $this->call('POST', $inbox, $body, $profile)[0];
    }

    private static function isDocument(string $type): bool
    {
        $type = strtolower($type);
        $name = trim(explode(';', $type)[0]);

        return $name === self::TYPE || ($name === 'application/ld+json' && str_contains($type, 'https://www.w3.org/ns/activitystreams'));
    }

    /** @return array{0: int, 1: string, 2: string, 3: string} the status, the body, the address of a redirect and the kind of the answer */
    private function call(string $method, string $url, ?string $body, object $profile): array
    {
        $url = explode('#', $url)[0];
        if (strtolower((string) parse_url($url, PHP_URL_HOST)) === strtolower((string) parse_url((string) $profile->base, PHP_URL_HOST))) {
            return [400, '', '', '']; // this box does not call itself
        }
        $pin = $this->addresses->pin($url);
        if (is_string($pin)) {
            return [$pin === 'unreachable' ? 0 : 400, '', '', ''];
        }
        $max = max(1, (int) config('open_social.max_kb', 256)) * 1024;
        $got = '';
        $over = false;
        // For a delivery only the status counts: a long answer is let go by, not kept.
        $take = function (string $piece) use (&$got, &$over, $max, $body): bool {
            $over = $over || strlen($got) + strlen($piece) > $max;
            $got .= $over ? '' : $piece;

            return ! $over || $body !== null;
        };
        try {
            $curl = extension_loaded('curl') ? $pin + [CURLOPT_WRITEFUNCTION => fn ($ch, string $piece) => $take($piece) ? strlen($piece) : 0] : [];
            $http = Http::withoutRedirecting()->withOptions($curl !== [] ? ['curl' => $curl] : [])->timeout(max(2, (int) config('open_social.timeout_seconds', 10)))->connectTimeout(5)
                ->withUserAgent((string) config('app.name', 'Statecraft').' node')
                ->withHeaders(['Accept' => self::ACCEPT] + HttpSignatures::sign($method, $url, $body, $profile->base.'/ap/profiles/'.$profile->id.'#main-key', Crypt::decryptString((string) $profile->private_pem_encrypted)));
            $r = $body !== null ? $http->withBody($body, self::TYPE)->post($url) : $http->get($url);
            // Without curl, or under a faked client, the bytes are in the answer.
            if ($got === '' && ! $over) {
                $stream = $r->toPsrResponse()->getBody();
                $stream->isSeekable() && $stream->rewind();
                while (! $stream->eof() && $take($stream->read(65536)));
            }

            return [$over && $body === null ? 400 : $r->status(), $got, trim((string) $r->header('Location')), (string) $r->header('Content-Type')];
        } catch (\Illuminate\Http\Client\ConnectionException) {
            return [$over && $body === null ? 400 : 0, '', '', '']; // a stop at the limit ends as a broken connection too
        }
    }
}
