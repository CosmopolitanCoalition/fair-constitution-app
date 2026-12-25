<?php

namespace App\Services\Payments\Providers;

use App\Services\Payments\Outside\Amount;

/**
 * Work row W-1117: SimpleFIN Bridge, a service that reads the accounts of banks, most of them in the
 * United States. The owner connects the banks there and pastes a setup token here.
 *
 * The setup token works one time. The box gives it back to SimpleFIN and gets an access address with a
 * name and a password in it. That address is the key that is kept, sealed.
 *
 * SimpleFIN only reads: its protocol has no call that moves money, so every key is a reading key. It allows about
 * 24 requests in a day and 90 days in one request. One read here is one request.
 *
 * UNVERIFIED with a real account: the names below are from the public protocol text, version 2.
 */
final class SimpleFinProvider implements ReadsAtOnce
{
    /** The bridge, and the one SimpleFIN keeps for tests. */
    public const BRIDGES = ['https://bridge.simplefin.org/simplefin', 'https://beta-bridge.simplefin.org/simplefin'];

    public function id(): string
    {
        return 'simplefin';
    }

    public function name(): string
    {
        return 'SimpleFIN';
    }

    public function form(): array
    {
        return ['every_hours' => 6, 'reads_a_day' => 12, 'checks_a_day' => 8, 'ends_there' => false, 'console' => 'https://bridge.simplefin.org/', 'help' => 'https://bridge.simplefin.org/info/faq'];
    }

    public function calls(array $account): array
    {
        return array_merge(...array_map(fn ($b) => [['POST', $b.'/claim/*'], ['GET', $b.'/accounts']], self::BRIDGES));
    }

    public function clean(array $in, bool $first, array $old): array|string
    {
        $token = (string) preg_replace('/\s+/', '', (string) ($in['key'] ?? ''));
        if ($token === '' && $first) {
            return __('Paste the setup token of SimpleFIN.');
        }
        if ($token !== '' && self::claimAddress($token) === null) {
            return __('This is not a setup token of SimpleFIN. Copy the whole token there and paste it here.');
        }

        return ['key' => $token !== '' ? $token : null, 'signing' => null, 'mode' => 'live', 'settings' => []];
    }

    /** The address in a setup token, or null when it is not an address of SimpleFIN. */
    private static function claimAddress(string $token): ?string
    {
        $address = (string) base64_decode($token, true);
        foreach (self::BRIDGES as $b) {
            if (str_starts_with($address, $b.'/claim/') && preg_match('#^[A-Za-z0-9_-]{4,200}$#D', substr($address, strlen($b.'/claim/')))) {
                return $address;
            }
        }

        return null;
    }

    public function connect(array $account, string $typed): array
    {
        $r = MoneyCalls::client($this, $account)->withHeaders(['Content-Length' => '0'])->send('POST', (string) self::claimAddress($typed));
        if (! $r->successful()) {
            return ['ok' => false, 'message' => $r->status() === 403
                ? __('SimpleFIN did not accept this setup token. A token works one time. Make a new one there. If you did not use this token before, also end it there.')
                : __('SimpleFIN did not take the setup token. The answer is :status.', ['status' => $r->status()])];
        }
        $key = trim($r->body());

        return self::parts($key) === null ? ['ok' => false, 'message' => __('SimpleFIN gave an address this box does not know. Nothing was saved.')] : ['ok' => true, 'key' => $key];
    }

    /** @return array{base: string, name: string, word: string}|null the parts of the kept access address */
    private static function parts(string $key): ?array
    {
        $p = parse_url($key);
        $base = is_array($p) ? ($p['scheme'] ?? '').'://'.strtolower($p['host'] ?? '').(isset($p['port']) ? ':'.$p['port'] : '').rtrim($p['path'] ?? '', '/') : '';

        return in_array($base, self::BRIDGES, true) && ($p['user'] ?? '') !== '' && ($p['pass'] ?? '') !== ''
            ? ['base' => $base, 'name' => rawurldecode($p['user']), 'word' => rawurldecode($p['pass'])] : null;
    }

    public function permissions(array $account, string $key): array
    {
        return self::parts($key) === null ? ['answered' => false, 'moves' => [], 'message' => __('The kept access to SimpleFIN is not whole. Paste a new setup token.')]
            : ['answered' => true, 'moves' => [], 'message' => ''];
    }

    private function ask(array $account, string $key, array $query): object
    {
        $p = self::parts($key) ?? throw new MoneyRuleBroken('address_not_plain');

        return MoneyCalls::client($this, $account)->timeout(60)->withBasicAuth($p['name'], $p['word'])->get($p['base'].'/accounts', ['version' => 2] + $query);
    }

    public function check(array $account, string $key): array
    {
        $r = $this->ask($account, $key, ['balances-only' => 1]);
        if (! $r->successful()) {
            return ['ok' => false, 'message' => self::refusal($r)['message']];
        }
        $n = count((array) $r->json('accounts'));

        return $n === 0 ? ['ok' => false, 'message' => __('SimpleFIN accepted the box. It gives no account yet. Connect a bank there first.')]
            : ['ok' => true, 'message' => trans_choice('{1} SimpleFIN accepted the box. It gives :count account.|[2,*] SimpleFIN accepted the box. It gives :count accounts.', $n)];
    }

    /** @return array{ok: false, message: string, why: string} */
    private static function refusal(object $r): array
    {
        return ['ok' => false] + match (true) {
            in_array($r->status(), [401, 403], true) => ['why' => 'refused', 'message' => __('SimpleFIN ended the access of this box. Make a new setup token there and paste it here.')],
            $r->status() === 402 => ['why' => 'pay', 'message' => __('SimpleFIN asks for the payment of your account there.')],
            $r->status() === 429 => ['why' => 'limit', 'message' => __('SimpleFIN got too many requests today. The box reads again later.')],
            default => ['why' => 'no_answer', 'message' => __('SimpleFIN gave no usable answer. The answer is :status.', ['status' => $r->status()])],
        };
    }

    public function accounts(array $account, string $key): array
    {
        return $this->read($account, $key, ['balances-only' => 1]);
    }

    public function transactions(array $account, string $key, string $ref, int $since): array
    {
        $all = $this->everything($account, $key, $since);

        return ['ok' => $all['ok'], 'transactions' => array_column($all['accounts'], 'transactions', 'ref')[$ref] ?? [], 'message' => $all['message']];
    }

    public function everything(array $account, string $key, int $since): array
    {
        return $this->read($account, $key, ['start-date' => $since, 'pending' => 1]);
    }

    private function read(array $account, string $key, array $query): array
    {
        $r = $this->ask($account, $key, $query);
        if (! $r->successful()) {
            return self::refusal($r) + ['accounts' => []];
        }
        if (! is_array($r->json('accounts'))) {
            return ['ok' => false, 'accounts' => [], 'why' => 'no_answer', 'message' => __('SimpleFIN gave no usable answer. The answer is :status.', ['status' => $r->status()])];
        }
        [$why, $notes, $short] = self::problems((array) $r->json());
        $places = array_column(array_filter((array) $r->json('connections'), 'is_array'), 'name', 'conn_id');
        $out = [];
        foreach ($r->json('accounts') as $a) {
            $money = is_array($a) ? Amount::of($a['balance'] ?? null) : null;
            $id = $money === null ? '' : (string) ($a['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $conn = (string) ($a['conn_id'] ?? '');
            $code = Amount::currency($a['currency'] ?? null);
            $out[] = $money + [
                'ref' => self::ref($conn === '' ? $id : $conn.':'.$id), 'name' => Amount::line($a['name'] ?? '', 160), 'place' => Amount::line($places[$conn] ?? $a['org']['name'] ?? '', 160),
                'currency' => $code, 'at' => (int) ($a['balance-date'] ?? 0),
                'transactions' => self::moves((array) ($a['transactions'] ?? []), $code),
                // SimpleFIN says that the list is not whole, so a missing line says nothing, and a later read asks for the same time again.
                'partial' => $late = array_intersect(['*', $id, $conn], $short) !== [], 'again' => $late,
            ];
        }

        return ['ok' => true, 'accounts' => $out, 'message' => ''] + ($why === null ? [] : ['why' => $why, 'note' => $notes]);
    }

    /** @return list<array<string, mixed>> */
    private static function moves(array $rows, string $code): array
    {
        $out = [];
        foreach ($rows as $t) {
            $money = is_array($t) ? Amount::of($t['amount'] ?? null) : null;
            $at = $money === null ? 0 : (int) (($t['posted'] ?? 0) ?: ($t['transacted_at'] ?? 0));
            if ($money === null || (string) ($t['id'] ?? '') === '') {
                continue;
            }
            $out[] = $money + ['ref' => self::ref((string) $t['id']), 'currency' => $code, 'at' => $at ?: now()->getTimestamp(), 'text' => Amount::line($t['description'] ?? '', 300), 'pending' => (bool) ($t['pending'] ?? false)];
        }

        return $out;
    }

    /**
     * What SimpleFIN says next to a good answer: the kind, the words for the person, and the accounts whose list is not whole.
     * "*" stands for every account: SimpleFIN did not say which one.
     *
     * @return array{0: ?string, 1: string, 2: list<string>}
     */
    private static function problems(array $answer): array
    {
        $why = null;
        $words = $short = [];
        foreach ((array) ($answer['errlist'] ?? []) as $e) {
            $code = is_array($e) ? (string) ($e['code'] ?? '') : '';
            if (! is_array($e) || $code === 'gen.api') {
                continue; // about the request, and not for a person
            }
            $why = $code === 'gen.auth' ? 'refused' : ($why ?? 'bank');
            $words[] = Amount::line($e['msg'] ?? '', 150);
            array_push($short, ...(array_filter([(string) ($e['account_id'] ?? ''), (string) ($e['conn_id'] ?? '')]) ?: ['*']));
        }
        foreach ($words === [] ? (array) ($answer['errors'] ?? []) : [] as $e) {
            $why ??= 'bank';
            $words[] = Amount::line($e, 150);
            $short[] = '*';
        }

        return [$why, mb_substr(implode(' ', array_unique($words)), 0, 300), $short];
    }

    /** An id of the provider that fits the column. */
    private static function ref(string $id): string
    {
        return strlen($id) <= 190 && mb_check_encoding($id, 'UTF-8') ? $id : 'h'.hash('sha256', $id);
    }

    public function disconnect(array $account, string $key): array
    {
        // SimpleFIN has no call for it. The owner ends the access there (form "ends_there").
        return ['ok' => false, 'message' => __('End the access of this box at SimpleFIN too.')];
    }
}
