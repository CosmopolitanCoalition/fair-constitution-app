<?php

namespace App\Services\Payments\Providers;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Work row W-1117: the only way an outside money connection makes a call.
 *
 * Each call is compared with the list of its adapter (MoneyProvider::calls) before it leaves the box.
 * A call that is not in the list, or that would move money (MoneyRule), is stopped. A redirect is not
 * followed, so an answer cannot send the key to another address.
 */
final class MoneyCalls
{
    public const TIMEOUT = 15;

    public static function client(MoneyProvider $provider, array $account): PendingRequest
    {
        return Http::timeout(self::TIMEOUT)->withoutRedirecting()->acceptJson()
            ->beforeSending(function (Request $r) use ($provider, $account): void {
                $why = self::refused($provider, $account, $r->method(), $r->url());
                if ($why !== null) {
                    // The path can hold a one-time token, so the line has only the name of the provider and the reason.
                    Log::error('A call of an outside money connection was stopped.', ['provider' => $provider->id(), 'reason' => $why]);
                    throw new MoneyRuleBroken($why);
                }
            });
    }

    /** The code of the reason why this call is stopped, or null when it may go. */
    public static function refused(MoneyProvider $provider, array $account, string $method, string $url): ?string
    {
        $p = parse_url($url);
        if (! is_array($p) || isset($p['user']) || isset($p['pass']) || str_contains($url, '\\') || preg_match('#(?:^|/)(?:\.|%2e){1,2}(?:/|$)#i', $p['path'] ?? '')) {
            return 'address_not_plain';
        }
        // A long id with a digit in it is no word. By chance it can hold the letters of one ("...9swap...").
        if (MoneyRule::movesMoney((string) preg_replace('#/(?=[A-Za-z_-]*\d)[A-Za-z0-9_-]{16,}(?=/|$)#', '/id', $p['path'] ?? ''))) {
            return 'moves_money';
        }
        $bare = (string) preg_replace('/[?#].*$/s', '', $url);
        foreach ($provider->calls($account) as [$allowed, $pattern]) {
            if (strcasecmp($allowed, $method) === 0 && preg_match('#^'.str_replace('\*', '[^/]+', preg_quote($pattern, '#')).'$#D', $bare)) {
                // The server the owner typed: its name can lead to another address today than on the day it was saved.
                return ($account['settings']['server'] ?? '') === '' || ServerAddress::mayCall($url) ? null : 'server_not_allowed';
            }
        }

        return 'not_in_list';
    }
}
