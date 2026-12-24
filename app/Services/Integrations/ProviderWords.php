<?php

namespace App\Services\Integrations;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;

/**
 * Lane guide-core (wave S): the reason a provider gives when it refuses, in the provider's own words.
 * A person needs it to repair the connection. The words are short, and no key of the connection stands
 * in them: a value of $hide is taken out.
 */
final class ProviderWords
{
    private const MOST = 200;

    /** The places where providers put their reason, the best one first. */
    private const PLACES = ['error.message', 'error_description', 'error.error_user_msg', 'errors.0.message', 'errors.0.detail', 'message', 'detail', 'description', 'error_message', 'error.status', 'error', 'title'];

    /** @param  list<?string>  $hide */
    public static function of(Response $r, array $hide = []): ?string
    {
        $body = $r->json();
        if (! is_array($body)) {
            return null;
        }
        foreach (self::PLACES as $place) {
            $said = data_get($body, $place);
            if (is_string($said) && trim($said) !== '') {
                return self::clean($said, $hide);
            }
        }

        return null;
    }

    /** The reason in the address a provider sends the person back to (OAuth 2.0: error_description, else error). */
    public static function ofReturn(Request $request): ?string
    {
        foreach (['error_description', 'error_message', 'error_reason', 'error'] as $k) {
            $said = $request->query($k);
            if (is_string($said) && trim($said) !== '') {
                return self::clean($said, []);
            }
        }

        return null;
    }

    /** The sentence with the words of the provider after it, when it gave a reason. */
    public static function after(string $sentence, ?string $said): string
    {
        return $said === null || $said === '' ? $sentence : $sentence.' '.__('The provider said: :said', ['said' => $said]);
    }

    /**
     * The keys a client sends in its headers. A service can repeat a token in its refusal ("Malformed access
     * token ..."), so a caller that does not hold the token itself gives these to of().
     *
     * @return list<string>
     */
    public static function keysOf(PendingRequest $client): array
    {
        $out = [];
        foreach ((array) ($client->getOptions()['headers'] ?? []) as $name => $values) {
            if (in_array(strtolower((string) $name), ['accept', 'user-agent', 'content-type'], true) || str_ends_with(strtolower((string) $name), '-version')) {
                continue;
            }
            foreach ((array) $values as $v) {
                $out[] = trim((string) preg_replace('/^(Bearer|Basic|Bot)\s+/i', '', (string) $v));
            }
        }

        return $out;
    }

    /** @param  list<?string>  $hide */
    private static function clean(string $said, array $hide): string
    {
        foreach ($hide as $secret) {
            if (is_string($secret) && strlen($secret) >= 4) {
                $said = str_replace($secret, '***', $said);
            }
        }

        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags($said))), 0, self::MOST);
    }
}
