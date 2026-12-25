<?php

namespace App\Services\Payments\Providers;

use App\Services\Payments\Outside\Amount;
use App\Support\CodeWords;

/**
 * Work row W-1117: the balances and the transactions of an account at Coinbase.
 *
 * The owner makes a key at Coinbase with the right "View" only. The key has a name and a private key. Each
 * call carries a pass of two minutes that names the one call it is good for. The private key signs it.
 *
 * Coinbase says what a key can do. A key that can trade or transfer, or that has a right this box does not
 * know, is refused before it is stored and again before each read.
 *
 * UNVERIFIED with a real key: the names below are from the public reference of the interface.
 */
final class CoinbaseProvider implements ReadProvider
{
    public const HOST = 'https://api.coinbase.com';

    private const RIGHTS = '/api/v3/brokerage/key_permissions';

    /** How long a pass is good, in seconds. */
    private const PASS = 120;

    /** The most pages one list takes. A page has up to 100 rows. */
    private const PAGES = 10;

    /** The rights that move money, and the kinds of a transaction, as Coinbase calls them. The page has words for each (CodeWords). */
    public const MOVES = ['trade', 'transfer'];

    public const KINDS = ['send', 'request', 'transfer', 'buy', 'sell', 'trade', 'advanced_trade_fill', 'fiat_deposit', 'fiat_withdrawal', 'exchange_deposit', 'exchange_withdrawal',
        'pro_deposit', 'pro_withdrawal', 'vault_withdrawal', 'staking_transfer', 'unstaking_transfer', 'staking_reward', 'inflation_reward', 'interest', 'earn_payout', 'subscription'];

    /** The states of a transaction that did not happen. */
    private const NOTHING = ['canceled', 'cancelled', 'expired', 'failed'];

    public function id(): string
    {
        return 'coinbase';
    }

    public function name(): string
    {
        return 'Coinbase';
    }

    public function form(): array
    {
        return ['client_id' => true, 'key_file' => true, 'ends_there' => false,
            'console' => 'https://portal.cdp.coinbase.com/api-keys/secret', 'help' => 'https://docs.cdp.coinbase.com/coinbase-app/authentication-authorization/api-key-authentication'];
    }

    public function calls(array $account): array
    {
        return [['GET', self::HOST.self::RIGHTS], ['GET', self::HOST.'/v2/accounts'], ['GET', self::HOST.'/v2/accounts/*/transactions']];
    }

    public function clean(array $in, bool $first, array $old): array|string
    {
        $was = (string) ($old['settings']['client_id'] ?? '');
        $typed = trim((string) ($in['key'] ?? ''));
        // The file of Coinbase holds the name and the private key.
        $file = str_starts_with($typed, '{') ? json_decode($typed, true) : null;
        $private = is_array($file) ? (string) (is_string($file['privateKey'] ?? null) ? $file['privateKey'] : '') : $typed;
        $name = (is_array($file) && is_string($file['name'] ?? null) ? trim($file['name']) : '') ?: trim((string) ($in['client_id'] ?? '')) ?: $was;
        if ($typed !== '' && in_array(strlen((string) base64_decode($private, true)), [32, 64], true)) {
            return __('This key of Coinbase has the kind Ed25519. Make a new key there and choose ECDSA as the signature algorithm.');
        }
        if (! preg_match('#^organizations/[0-9A-Za-z-]{8,64}/apiKeys/[0-9A-Za-z-]{8,64}$#D', $name)) {
            return __('Enter the whole name of the key at Coinbase. It starts with organizations/.');
        }
        if ($typed === '') {
            return $first || $name !== $was ? __('Choose the key file of Coinbase, or paste the private key.')
                : ['key' => null, 'signing' => null, 'mode' => 'live', 'settings' => ['client_id' => $name]];
        }
        // Coinbase can show the line ends of the key as the two signs \n.
        $key = KeyFile::clean(str_replace('\n', "\n", $private));
        if ($key === null || (openssl_pkey_get_details(openssl_pkey_get_private($key))['ec']['curve_name'] ?? '') !== 'prime256v1') {
            return __('This is not the private key of a key at Coinbase.');
        }

        return ['key' => $key, 'signing' => null, 'mode' => 'live', 'settings' => ['client_id' => $name]];
    }

    public function connect(array $account, string $typed): array
    {
        return ['ok' => true, 'key' => $typed];
    }

    private function get(array $account, string $key, string $path, array $query = []): object
    {
        $name = (string) ($account['settings']['client_id'] ?? '');
        $part = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $now = now()->getTimestamp();
        $body = $part((string) json_encode(['alg' => 'ES256', 'typ' => 'JWT', 'kid' => $name, 'nonce' => bin2hex(random_bytes(16))], JSON_UNESCAPED_SLASHES)).'.'
            .$part((string) json_encode(['iss' => 'cdp', 'sub' => $name, 'nbf' => $now, 'exp' => $now + self::PASS, 'uri' => 'GET '.parse_url(self::HOST, PHP_URL_HOST).$path], JSON_UNESCAPED_SLASHES));
        openssl_sign($body, $mark, $key, OPENSSL_ALGO_SHA256);

        return MoneyCalls::client($this, $account)->timeout(30)->withToken($body.'.'.$part(self::twoNumbers((string) $mark)))->get(self::HOST.$path, $query);
    }

    /** The mark of OpenSSL is a list of two numbers (DER). The pass wants the two numbers, 32 bytes each. */
    private static function twoNumbers(string $der): string
    {
        $r = substr($der, 4, ord($der[3] ?? "\0"));
        $s = substr($der, 6 + strlen($r));

        return implode('', array_map(fn ($n) => str_pad(ltrim($n, "\0"), 32, "\0", STR_PAD_LEFT), [$r, $s]));
    }

    public function permissions(array $account, string $key): array
    {
        $r = $this->get($account, $key, self::RIGHTS);
        if (! $r->successful()) {
            return ['answered' => false, 'moves' => []] + self::refusal($r);
        }
        $may = array_filter((array) $r->json(), fn ($k) => str_starts_with((string) $k, 'can_'), ARRAY_FILTER_USE_KEY);
        if (! is_bool($may['can_view'] ?? null) || ! is_bool($may['can_trade'] ?? null) || ! is_bool($may['can_transfer'] ?? null)) {
            return ['answered' => false, 'moves' => [], 'message' => __('Coinbase did not say what this key can do.')];
        }
        // Any other right counts too, so a new right of Coinbase is not let in unseen.
        $moves = array_keys(array_filter($may, fn ($on, $k) => $on !== false && $k !== 'can_view', ARRAY_FILTER_USE_BOTH));
        if ($moves === [] && ! $may['can_view']) {
            return ['answered' => false, 'moves' => [], 'why' => 'refused', 'message' => __('This key of Coinbase cannot read. Make a new key there with the right View.')];
        }

        return ['answered' => true, 'moves' => array_map(fn ($k) => Amount::line(CodeWords::of(substr($k, 4), true), 40), $moves), 'message' => ''];
    }

    public function check(array $account, string $key): array
    {
        $r = $this->get($account, $key, '/v2/accounts', ['limit' => 1]);

        return $r->successful() ? ['ok' => true, 'message' => __('Coinbase accepted the key. This box can only read with it.')] : ['ok' => false, 'message' => self::refusal($r)['message']];
    }

    /** @return array{why: string, message: string} */
    private static function refusal(object $r): array
    {
        return in_array($r->status(), [401, 403], true)
            ? ['why' => 'refused', 'message' => __('Coinbase did not accept the key.')]
            : ['why' => 'no_answer', 'message' => __('Coinbase gave no usable answer. The answer is :status.', ['status' => $r->status()])];
    }

    /**
     * The rows of a list, newest first.
     *
     * @param  ?\Closure(array): bool  $enough  is this row older than what is asked for?
     * @return array{rows: list<array>, whole: bool, bad: ?object} whole: the list came to its end. bad: the answer that stopped it
     */
    private function rows(array $account, string $key, string $path, ?\Closure $enough = null): array
    {
        $rows = [];
        $ask = ['limit' => 100];
        for ($page = 0; $page < self::PAGES; $page++) {
            $r = $this->get($account, $key, $path, $ask);
            if (! $r->successful() || ! is_array($r->json('data'))) {
                return ['rows' => $rows, 'whole' => false, 'bad' => $r];
            }
            foreach ($r->json('data') as $row) {
                if (! is_array($row)) {
                    continue;
                }
                if ($enough !== null && $enough($row)) {
                    return ['rows' => $rows, 'whole' => true, 'bad' => null];
                }
                $rows[] = $row;
            }
            // Only the place in the list is taken from the next address. The address itself stays the fixed one.
            parse_str((string) parse_url((string) $r->json('pagination.next_uri'), PHP_URL_QUERY), $next);
            $from = $next['starting_after'] ?? '';
            if (! is_string($from) || $from === '' || $from === ($ask['starting_after'] ?? null)) {
                return ['rows' => $rows, 'whole' => true, 'bad' => null];
            }
            $ask['starting_after'] = $from;
        }

        return ['rows' => $rows, 'whole' => false, 'bad' => null];
    }

    public function accounts(array $account, string $key): array
    {
        $got = $this->rows($account, $key, '/v2/accounts');
        if ($got['bad'] !== null) {
            return ['ok' => false, 'accounts' => []] + self::refusal($got['bad']);
        }
        $out = [];
        foreach ($got['rows'] as $a) {
            $money = Amount::of($a['balance']['amount'] ?? null);
            $id = (string) ($a['id'] ?? '');
            if ($money === null || ! preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $id)) {
                continue;
            }
            $code = Amount::currency($a['balance']['currency'] ?? $a['currency']['code'] ?? null);
            $changed = is_string($a['updated_at'] ?? null) ? strtotime($a['updated_at']) : false;
            $out[] = $money + ['ref' => $id, 'name' => Amount::line($a['name'] ?? '', 160) ?: $code, 'place' => $this->name(), 'currency' => $code, 'at' => now()->getTimestamp()]
                + ($changed === false ? [] : ['changed' => $changed]);
        }

        return ['ok' => true, 'accounts' => $out, 'message' => ''];
    }

    public function transactions(array $account, string $key, string $ref, int $since): array
    {
        $at = fn (array $t) => strtotime((string) ($t['created_at'] ?? '')) ?: null;
        $got = $this->rows($account, $key, '/v2/accounts/'.$ref.'/transactions', fn ($t) => ($at($t) ?? PHP_INT_MAX) < $since);
        if ($got['bad'] !== null) {
            return ['ok' => false, 'transactions' => []] + self::refusal($got['bad']);
        }
        $out = [];
        foreach ($got['rows'] as $t) {
            $money = Amount::of($t['amount']['amount'] ?? null);
            $state = (string) ($t['status'] ?? 'completed');
            $id = (string) ($t['id'] ?? '');
            if ($money === null || in_array($state, self::NOTHING, true) || ! preg_match('/^[A-Za-z0-9_-]{1,190}$/D', $id)) {
                continue;
            }
            $out[] = $money + ['ref' => $id, 'currency' => Amount::currency($t['amount']['currency'] ?? null), 'at' => $at($t) ?? now()->getTimestamp(),
                'kind' => Amount::line($t['type'] ?? '', 80), 'text' => Amount::line($t['description'] ?? '', 200), 'pending' => $state !== 'completed'];
        }

        return ['ok' => true, 'transactions' => $out, 'message' => '', 'partial' => ! $got['whole']];
    }

    public function disconnect(array $account, string $key): array
    {
        // A key that can only read cannot end itself. The owner deletes it there (form "ends_there").
        return ['ok' => false, 'message' => __('Delete the key at Coinbase too.')];
    }
}
