<?php

namespace App\Services\Payments\Providers;

use App\Services\Payments\Outside\Amount;
use App\Support\ReaderLanguage;
use Illuminate\Support\Sleep;

/**
 * Work row W-1117: the balances and the ledger of an account at Kraken.
 *
 * The owner makes a key at Kraken with two rights: "Query Funds" and "Query Ledger Entries". The key has two parts: the API key,
 * which names it, and the private key, which signs each call. The private key is sealed.
 *
 * Kraken says what a key can do. Only the rights in READS are let in. A key with any other right, also one
 * this box does not know, is refused before it is stored and again before each read.
 *
 * One read takes three calls or more: the rights, the balances and the pages of the ledger. A page has 50
 * lines. Kraken allows few calls in a short time, so the box waits between the later pages.
 *
 * UNVERIFIED with a real key: the names below are from the public reference of the interface.
 */
final class KrakenProvider implements ReadsAtOnce
{
    public const API = 'https://api.kraken.com';

    /** The rights that only read, and the one for the live feed, which gives no right of its own. */
    private const READS = ['query-funds', 'query-ledger', 'query-open-trades', 'query-closed-trades', 'export-data', 'create-ws-token'];

    /** The rights the box needs, as Kraken calls them on its page. */
    private const NEEDS = ['query-funds' => 'Query Funds', 'query-ledger' => 'Query Ledger Entries'];

    /** The most pages of the ledger one read takes, the pages without a wait, and the wait in seconds. */
    private const PAGES = 20;

    private const FAST_PAGES = 4;

    private const WAIT = 6;

    /** The old names of Kraken: X before a coin and Z before a currency. */
    private const OLD = ['XXBT', 'XETC', 'XETH', 'XLTC', 'XMLN', 'XREP', 'XXLM', 'XXMR', 'XXRP', 'XZEC', 'XXDG', 'ZAUD', 'ZCAD', 'ZEUR', 'ZGBP', 'ZJPY', 'ZUSD'];

    /** The kinds of a ledger line, as Kraken calls them. The page has words for each (CodeWords). */
    public const KINDS = ['trade', 'deposit', 'withdrawal', 'transfer', 'margin', 'adjustment', 'rollover', 'credit', 'settled', 'staking', 'dividend', 'sale', 'spend', 'receive', 'reward'];

    private static int $last = 0;

    public function id(): string
    {
        return 'kraken';
    }

    public function name(): string
    {
        return 'Kraken';
    }

    public function form(): array
    {
        return ['client_id' => true, 'ends_there' => false, 'console' => 'https://pro.kraken.com/app/settings/api', 'help' => 'https://support.kraken.com/articles/how-to-create-an-api-key-on-kraken-pro'];
    }

    public function calls(array $account): array
    {
        return array_map(fn ($call) => ['POST', self::API.'/0/private/'.$call], ['GetApiKeyInfo', 'BalanceEx', 'Ledgers']);
    }

    public function clean(array $in, bool $first, array $old): array|string
    {
        $was = (string) ($old['settings']['client_id'] ?? '');
        $public = (string) preg_replace('/\s+/', '', (string) ($in['client_id'] ?? '')) ?: $was;
        $private = (string) preg_replace('/\s+/', '', (string) ($in['key'] ?? ''));
        // The private key is longer. In the box of the API key it would be kept as a value that is not secret, so it is refused there.
        if (! preg_match('#^[A-Za-z0-9+/]{40,72}={0,2}$#D', $public) || strlen((string) base64_decode($public, true)) >= 60) {
            return __('Enter the API key of Kraken. It is the shorter one of the two keys.');
        }
        if ($private === '' && ($first || $public !== $was)) {
            return __('Enter the private key of Kraken.');
        }
        if ($private !== '' && strlen((string) base64_decode($private, true)) !== 64) {
            return __('This is not the private key of a key at Kraken. It is the longer one of the two keys.');
        }

        return ['key' => $private !== '' ? $private : null, 'signing' => null, 'mode' => 'live', 'settings' => ['client_id' => $public]];
    }

    public function connect(array $account, string $typed): array
    {
        return ['ok' => true, 'key' => $typed];
    }

    /**
     * One signed call.
     *
     * @return array{ok: bool, result: array, why: string, message: string}
     */
    private function ask(array $account, string $key, string $call, array $fields = []): array
    {
        // The number must grow with each call of this key.
        self::$last = max(self::$last + 1, (int) (microtime(true) * 1000000));
        $body = http_build_query(['nonce' => self::$last] + $fields);
        $path = '/0/private/'.$call;
        $mark = hash_hmac('sha512', $path.hash('sha256', self::$last.$body, true), (string) base64_decode($key, true), true);
        $r = MoneyCalls::client($this, $account)->timeout(30)
            ->withHeaders(['API-Key' => (string) ($account['settings']['client_id'] ?? ''), 'API-Sign' => base64_encode($mark)])
            ->withBody($body, 'application/x-www-form-urlencoded')->post(self::API.$path);
        // An amount that comes as a number is read as text, so no digit is lost.
        $all = json_decode((string) preg_replace('/"(balance|amount|fee)"\s*:\s*(-?\d+(?:\.\d+)?)(?=\s*[,}])/', '"$1":"$2"', $r->body()), true);
        $faults = implode(' ', array_filter((array) ($all['error'] ?? []), 'is_string'));
        if ($r->successful() && $faults === '' && is_array($all['result'] ?? null)) {
            return ['ok' => true, 'result' => $all['result'], 'why' => '', 'message' => ''];
        }

        return ['ok' => false, 'result' => []] + match (true) {
            preg_match('/Invalid key|Invalid signature|Permission denied/i', $faults) === 1 || in_array($r->status(), [401, 403], true) => ['why' => 'refused', 'message' => __('Kraken did not accept the key.')],
            preg_match('/Rate limit|lockout|Too many requests/i', $faults) === 1 || $r->status() === 429 => ['why' => 'no_answer', 'message' => __('Kraken got too many requests. Try again in some minutes.')],
            default => ['why' => 'no_answer', 'message' => __('Kraken gave no usable answer. The answer is :status.', ['status' => $r->status()])],
        };
    }

    public function permissions(array $account, string $key): array
    {
        $got = $this->ask($account, $key, 'GetApiKeyInfo');
        if (! $got['ok']) {
            return ['answered' => false, 'moves' => [], 'why' => $got['why'], 'message' => $got['message']];
        }
        $may = $got['result']['permissions'] ?? null;
        if (! is_array($may) || array_filter($may, 'is_string') !== $may) {
            return ['answered' => false, 'moves' => [], 'message' => __('Kraken did not say what this key can do.')];
        }
        $moves = array_values(array_map(fn ($p) => Amount::line($p, 40), array_diff($may, self::READS)));
        $lacks = array_diff_key(self::NEEDS, array_flip($may));
        if ($moves === [] && $lacks !== []) {
            return ['answered' => false, 'moves' => [], 'why' => 'refused', 'message' => __('This key of Kraken lacks a right: :rights.', ['rights' => ReaderLanguage::list($lacks)])];
        }

        return ['answered' => true, 'moves' => $moves, 'message' => ''];
    }

    public function check(array $account, string $key): array
    {
        $got = $this->ask($account, $key, 'BalanceEx');

        return $got['ok'] ? ['ok' => true, 'message' => __('Kraken accepted the key. This box can only read with it.')] : ['ok' => false, 'message' => $got['message']];
    }

    public function accounts(array $account, string $key): array
    {
        $got = $this->ask($account, $key, 'BalanceEx');
        if (! $got['ok']) {
            return ['ok' => false, 'accounts' => [], 'why' => $got['why'], 'message' => $got['message']];
        }
        $out = [];
        foreach ($got['result'] as $asset => $a) {
            $money = is_array($a) ? Amount::of($a['balance'] ?? null) : null;
            if ($money !== null) {
                $out[] = $money + $this->asset((string) $asset);
            }
        }

        return ['ok' => true, 'accounts' => $out, 'message' => ''];
    }

    /** An asset as an account of the page. "XXBT" is Bitcoin. "XBT.F" is Bitcoin that earns, and it stands apart with its own balance. */
    private function asset(string $asset): array
    {
        [$base, $rest] = explode('.', $asset, 2) + ['', ''];
        $base = in_array($base, self::OLD, true) ? substr($base, 1) : $base;
        $code = Amount::currency(['XBT' => 'BTC', 'XDG' => 'DOGE'][$base] ?? $base);

        return ['ref' => strlen($asset) <= 190 ? $asset : 'h'.hash('sha256', $asset), 'name' => $code.($rest === '' ? '' : '.'.Amount::line($rest, 40)), 'place' => $this->name(), 'currency' => $code, 'at' => now()->getTimestamp()];
    }

    public function transactions(array $account, string $key, string $ref, int $since): array
    {
        $all = $this->everything($account, $key, $since);

        return ['ok' => $all['ok'], 'transactions' => array_column($all['accounts'], 'transactions', 'ref')[$ref] ?? [], 'message' => $all['message']];
    }

    public function everything(array $account, string $key, int $since): array
    {
        $all = $this->accounts($account, $key);
        if (! $all['ok']) {
            return $all;
        }
        $lines = [];
        $whole = false;
        $ask = ['start' => $since, 'with_cursor' => 'true'];
        for ($page = 0; $page < self::PAGES; $page++) {
            if ($page >= self::FAST_PAGES) {
                Sleep::for(self::WAIT)->seconds();
            }
            $got = $this->ask($account, $key, 'Ledgers', $ask);
            if (! $got['ok']) {
                // A part of the ledger would leave a hole. The next read takes it from the start.
                return ['ok' => false, 'accounts' => [], 'why' => $got['why'], 'message' => $got['message']];
            }
            foreach ((array) ($got['result']['ledger'] ?? []) as $id => $l) {
                if (is_array($l) && is_string($l['asset'] ?? null) && $l['asset'] !== '') {
                    $lines[$l['asset']][(string) $id] = $l;
                }
            }
            $next = $got['result']['cursor']['next'] ?? null;
            if (! is_string($next) || $next === '' || $next === ($ask['cursor'] ?? null)) {
                $whole = true;
                break;
            }
            $ask['cursor'] = $next;
        }
        $accounts = array_column($all['accounts'], null, 'ref');
        foreach (array_keys($lines) as $asset) {
            // Kraken can leave out an asset with nothing in it.
            $a = $this->asset((string) $asset);
            $accounts[$a['ref']] ??= ['amount' => '0', 'decimals' => 0] + $a;
            $accounts[$a['ref']]['transactions'] = $this->moves($lines[$asset], $a['currency']);
        }

        return ['ok' => true, 'message' => '', 'accounts' => array_values(array_map(fn ($a) => $a + ['transactions' => [], 'partial' => ! $whole, 'changed' => max([0, ...array_column($a['transactions'] ?? [], 'at')])], $accounts))];
    }

    /** @return list<array<string, mixed>> */
    private function moves(array $lines, string $code): array
    {
        $out = [];
        foreach ($lines as $id => $l) {
            $money = Amount::of($l['amount'] ?? null);
            if ($money === null || strlen((string) $id) > 190) {
                continue;
            }
            // Kraken takes the fee from the same balance, next to the amount.
            $fee = Amount::of($l['fee'] ?? null);
            $out[] = ($fee === null ? $money : Amount::minus($money, $fee)) + ['ref' => (string) $id, 'currency' => $code, 'at' => (int) ($l['time'] ?? 0) ?: now()->getTimestamp(),
                'kind' => Amount::line($l['type'] ?? '', 80), 'text' => Amount::line($l['subtype'] ?? '', 200), 'pending' => false];
        }

        return $out;
    }

    public function disconnect(array $account, string $key): array
    {
        // A key that can only read cannot end itself. The owner deletes it there (form "ends_there").
        return ['ok' => false, 'message' => __('Delete the key at Kraken too.')];
    }
}
