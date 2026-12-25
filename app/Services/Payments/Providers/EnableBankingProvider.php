<?php

namespace App\Services\Payments\Providers;

use App\Services\Payments\Outside\Amount;
use Illuminate\Support\Carbon;

/**
 * Work row W-1117: Enable Banking, a service that reads the accounts of banks in Europe.
 *
 * The person registers an own free app there and links the own accounts to it. The app has an id and a
 * key file. Each call carries a short pass that the key file signs. Then the person approves the reading
 * at the bank, for some months. The box never sees the sign-in of the bank.
 *
 * Only a person connects it: the free terms are for the own accounts of a person.
 * An app that may also start payments is refused (permissions).
 *
 * Many banks answer four times in a day when the person is not there, so the box reads three times by itself.
 *
 * UNVERIFIED with a real app: the names below are from the public reference of the interface.
 */
final class EnableBankingProvider implements ApprovedAtBank
{
    public const API = 'https://api.enablebanking.com';

    /** How long a pass is good, in seconds. */
    private const PASS = 300;

    /** The most pages of transactions one read takes for one account. */
    private const PAGES = 20;

    /** The balance that is shown, the booked one first. */
    private const BALANCES = ['ITBD', 'CLBD', 'ITAV', 'CLAV', 'XPCD', 'OPBD', 'PRCD', 'VALU', 'INFO', 'OTHR'];

    /** The answers that mean: the approval is over. */
    private const OVER = ['EXPIRED_SESSION', 'CLOSED_SESSION', 'REVOKED_SESSION', 'WRONG_SESSION_STATUS'];

    public function id(): string
    {
        return 'enablebanking';
    }

    public function name(): string
    {
        return 'Enable Banking';
    }

    public function form(): array
    {
        return ['client_id' => true, 'key_file' => true, 'owners' => ['user'], 'every_hours' => 8, 'reads_a_day' => 4, 'approval' => true,
            'console' => 'https://enablebanking.com/cp/applications', 'help' => 'https://enablebanking.com/docs/'];
    }

    public function calls(array $account): array
    {
        return [['GET', self::API.'/application'], ['GET', self::API.'/aspsps'], ['POST', self::API.'/auth'], ['POST', self::API.'/sessions'], ['DELETE', self::API.'/sessions/*'],
            ['GET', self::API.'/accounts/*/balances'], ['GET', self::API.'/accounts/*/transactions']];
    }

    public function countries(): array
    {
        return ['AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IS', 'IE', 'IT', 'LV', 'LI', 'LT', 'LU', 'MT', 'NL', 'NO', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE', 'GB'];
    }

    public function clean(array $in, bool $first, array $old): array|string
    {
        $was = (string) ($old['settings']['client_id'] ?? '');
        $app = strtolower(trim((string) ($in['client_id'] ?? ''))) ?: $was;
        if (! preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $app)) {
            return __('Enter the application ID of Enable Banking. It has five groups of letters and digits.');
        }
        $typed = trim((string) ($in['key'] ?? ''));
        if ($typed === '' && ($first || $app !== $was)) {
            return __('Choose the key file of your app at Enable Banking. Its name ends in .pem.');
        }
        $key = $typed === '' ? null : KeyFile::clean($typed);
        if ($typed !== '' && ($key === null || (openssl_pkey_get_details(openssl_pkey_get_private($key))['type'] ?? null) !== OPENSSL_KEYTYPE_RSA)) {
            return __('This is not the key file of an app at Enable Banking.');
        }

        return ['key' => $key, 'signing' => null, 'mode' => 'live', 'settings' => ['client_id' => $app]];
    }

    /** The lasting key is the key file itself. The first approval comes later, on the page of the outside money. */
    public function connect(array $account, string $typed): array
    {
        return ['ok' => true, 'key' => $typed];
    }

    /** A client with a pass of a few minutes, signed with the key file. */
    private function client(array $account, string $key): object
    {
        $part = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $body = $part((string) json_encode(['typ' => 'JWT', 'alg' => 'RS256', 'kid' => (string) ($account['settings']['client_id'] ?? '')])).'.'
            .$part((string) json_encode(['iss' => 'enablebanking.com', 'aud' => 'api.enablebanking.com', 'iat' => now()->getTimestamp(), 'exp' => now()->getTimestamp() + self::PASS], JSON_UNESCAPED_SLASHES));
        openssl_sign($body, $mark, $key, OPENSSL_ALGO_SHA256);

        return MoneyCalls::client($this, $account)->timeout(45)->withToken($body.'.'.$part((string) $mark));
    }

    public function permissions(array $account, string $key): array
    {
        $r = $this->client($account, $key)->get(self::API.'/application');
        if (! $r->successful()) {
            return ['answered' => false, 'moves' => [], 'why' => in_array($r->status(), [401, 403], true) ? 'refused' : 'no_answer', 'message' => in_array($r->status(), [401, 403], true)
                ? __('Enable Banking did not accept the application ID with this key file.') : __('Enable Banking gave no usable answer. The answer is :status.', ['status' => $r->status()])];
        }
        $may = $r->json('services');
        if (! is_array($may) || $may === []) {
            return ['answered' => false, 'moves' => [], 'message' => __('Enable Banking did not say what this app can do.')];
        }
        if ($r->json('active') === false) {
            return ['answered' => false, 'moves' => [], 'why' => 'refused', 'message' => __('Your app at Enable Banking is not active yet. Link your own accounts to it there first.')];
        }

        // AIS reads accounts. PIS starts payments.
        return ['answered' => true, 'moves' => array_values(array_map(fn ($s) => Amount::line($s, 40), array_filter($may, fn ($s) => $s !== 'AIS'))), 'message' => ''];
    }

    public function check(array $account, string $key): array
    {
        $r = $this->client($account, $key)->get(self::API.'/application');
        if (! $r->successful()) {
            return ['ok' => false, 'message' => __('Enable Banking did not accept the application ID with this key file.')];
        }
        $back = (string) ($account['return_url'] ?? '');

        return $back !== '' && ! in_array($back, (array) $r->json('redirect_urls'), true)
            ? ['ok' => false, 'message' => __('Your app at Enable Banking does not have the return address of this box: :address', ['address' => $back])]
            : ['ok' => true, 'message' => __('Enable Banking accepted the app. Now choose your bank on the page of your outside money.')];
    }

    public function banks(array $account, string $key, string $country): array
    {
        $r = $this->client($account, $key)->get(self::API.'/aspsps', ['country' => $country, 'psu_type' => 'personal', 'service' => 'AIS']);
        if (! $r->successful()) {
            return ['ok' => false, 'banks' => [], 'message' => __('Enable Banking gave no list of banks. Try again in a moment.')];
        }
        $banks = [];
        foreach ((array) $r->json('aspsps') as $b) {
            $name = is_array($b) ? (string) ($b['name'] ?? '') : '';
            if ($name !== '' && mb_strlen($name) <= 160 && ($b['country'] ?? $country) === $country) {
                $banks[$name] = ['name' => $name, 'most' => max(0, (int) ($b['maximum_consent_validity'] ?? 0))];
            }
        }
        ksort($banks, SORT_NATURAL | SORT_FLAG_CASE);

        return ['ok' => true, 'banks' => array_values($banks), 'message' => ''];
    }

    public function askApproval(array $account, string $key, string $bank, string $country, int $until, string $state, string $returnUrl): array
    {
        $r = $this->client($account, $key)->post(self::API.'/auth', [
            'access' => ['valid_until' => Carbon::createFromTimestampUTC($until)->format('Y-m-d\TH:i:s.uP'), 'balances' => true, 'transactions' => true],
            'aspsp' => ['name' => $bank, 'country' => $country], 'state' => $state, 'redirect_url' => $returnUrl, 'psu_type' => 'personal',
        ]);
        $url = (string) $r->json('url');
        // The person is sent to this address, so it must be a page on the internet with a safe connection.
        if ($r->successful() && str_starts_with($url, 'https://') && filter_var($url, FILTER_VALIDATE_URL)) {
            return ['ok' => true, 'url' => $url, 'message' => ''];
        }

        return ['ok' => false, 'url' => '', 'message' => $r->json('error') === 'REDIRECT_URI_NOT_ALLOWED'
            ? __('Your app at Enable Banking does not have the return address of this box: :address', ['address' => $returnUrl])
            : __('Enable Banking did not open the page of this bank. Try again later, or choose another bank.')];
    }

    public function approved(array $account, string $key, string $code): array
    {
        $r = $this->client($account, $key)->post(self::API.'/sessions', ['code' => $code]);
        $session = (string) $r->json('session_id');
        if (! $r->successful() || ! preg_match('/^[A-Za-z0-9-]{8,80}$/D', $session)) {
            return ['ok' => false, 'session' => '', 'until' => 0, 'accounts' => [], 'message' => __('The bank did not confirm the approval. Start again and approve at the bank.')];
        }
        $accounts = [];
        foreach ((array) $r->json('accounts') as $a) {
            // The uid lives as long as the approval. The hash is the same at each approval, so it names the account here.
            if (is_array($a) && preg_match('/^[A-Za-z0-9-]{8,80}$/D', (string) ($a['uid'] ?? '')) && (string) ($a['identification_hash'] ?? '') !== '') {
                $accounts[] = ['uid' => (string) $a['uid'], 'ref' => self::ref((string) $a['identification_hash']), 'name' => self::nameOf($a), 'currency' => Amount::currency($a['currency'] ?? null)];
            }
        }

        return ['ok' => true, 'session' => $session, 'until' => self::time($r->json('access.valid_until')) ?? now()->getTimestamp() + 90 * 86400, 'accounts' => $accounts, 'message' => ''];
    }

    /** The name of an account, with the last four signs of its number and no more of it. */
    private static function nameOf(array $a): string
    {
        $name = Amount::line($a['details'] ?? '', 100) ?: Amount::line($a['product'] ?? '', 100) ?: Amount::line($a['name'] ?? '', 100);
        $number = (string) preg_replace('/\s/', '', (string) ($a['account_id']['iban'] ?? $a['account_id']['other']['identification'] ?? ''));

        return trim($name.(strlen($number) >= 8 ? ' ...'.substr($number, -4) : ''));
    }

    public function accounts(array $account, string $key): array
    {
        $approvals = (array) ($account['approvals'] ?? []);
        if ($approvals === []) {
            return ['ok' => false, 'accounts' => [], 'why' => 'approve', 'message' => __('Choose your bank and approve the reading there.')];
        }
        $out = [];
        $why = $note = null;
        foreach ($approvals as $s) {
            if ((int) $s['until'] <= now()->getTimestamp()) {
                [$why, $note] = ['ended', (string) $s['bank']];

                continue;
            }
            foreach ((array) $s['accounts'] as $a) {
                $r = $this->client($account, $key)->get(self::API.'/accounts/'.$a['uid'].'/balances');
                if (! $r->successful()) {
                    [$why, $note] = [self::why($r), (string) $s['bank']];
                    if ($why === 'ended') {
                        break; // the whole approval is over
                    }

                    continue;
                }
                $b = collect((array) $r->json('balances'))->filter(fn ($b) => is_array($b) && Amount::of($b['balance_amount']['amount'] ?? null) !== null)
                    ->sortBy(fn ($b) => array_search($b['balance_type'] ?? '', self::BALANCES, true) === false ? 99 : array_search($b['balance_type'], self::BALANCES, true))->first();
                if ($b !== null) {
                    $out[] = Amount::of($b['balance_amount']['amount']) + ['ref' => $a['ref'], 'name' => (string) $a['name'], 'place' => (string) $s['bank'],
                        'currency' => Amount::currency($b['balance_amount']['currency'] ?? $a['currency']), 'at' => self::time($b['last_change_date_time'] ?? null) ?? self::day($b['reference_date'] ?? null) ?? now()->getTimestamp()];
                }
            }
        }

        return $out === [] && $why !== null ? ['ok' => false, 'accounts' => [], 'why' => $why, 'note' => $note, 'message' => self::words($why)]
            : ['ok' => true, 'accounts' => $out, 'message' => ''] + ($why === null ? [] : ['why' => $why, 'note' => $note]);
    }

    public function transactions(array $account, string $key, string $ref, int $since): array
    {
        $uid = null;
        foreach ((array) ($account['approvals'] ?? []) as $s) {
            foreach ((int) $s['until'] > now()->getTimestamp() ? (array) $s['accounts'] : [] as $a) {
                $uid = $a['ref'] === $ref ? $a['uid'] : $uid;
            }
        }
        $no = fn (string $why) => ['ok' => false, 'transactions' => [], 'why' => $why, 'message' => self::words($why)];
        if ($uid === null) {
            return $no('ended');
        }
        $rows = [];
        $ask = ['date_from' => gmdate('Y-m-d', $since)];
        for ($page = 0; $page < self::PAGES; $page++) {
            $r = $this->client($account, $key)->get(self::API.'/accounts/'.$uid.'/transactions', $ask);
            if ($page === 0 && $r->json('error') === 'WRONG_TRANSACTIONS_PERIOD' && ! isset($ask['strategy'])) {
                $ask['strategy'] = 'longest'; // the account is younger, or the bank gives fewer days
                $page = -1;

                continue;
            }
            if (! $r->successful()) {
                return $no(self::why($r));
            }
            array_push($rows, ...array_filter((array) $r->json('transactions'), 'is_array'));
            $next = $r->json('continuation_key');
            if (! is_string($next) || $next === '') {
                return ['ok' => true, 'transactions' => self::moves($rows), 'message' => ''];
            }
            $ask['continuation_key'] = $next;
        }

        // More pages than one read takes: what came is kept, and nothing is taken for missing.
        return ['ok' => true, 'transactions' => self::moves($rows), 'message' => '', 'partial' => true];
    }

    /** @return list<array<string, mixed>> */
    private static function moves(array $rows): array
    {
        $out = $seen = [];
        foreach ($rows as $t) {
            $state = (string) ($t['status'] ?? 'BOOK');
            $money = Amount::of($t['transaction_amount']['amount'] ?? null);
            $day = (string) ($t['booking_date'] ?? $t['value_date'] ?? $t['transaction_date'] ?? '');
            if ($money === null || in_array($state, ['CNCL', 'RJCT'], true)) {
                continue;
            }
            $away = ($t['credit_debit_indicator'] ?? '') === 'DBIT';
            $money['amount'] = ltrim($money['amount'], '-') === '0' ? '0' : ($away ? '-' : '').ltrim($money['amount'], '-');
            $who = Amount::line($t[$away ? 'creditor' : 'debtor']['name'] ?? '', 120);
            $about = Amount::line(implode(' ', array_filter((array) ($t['remittance_information'] ?? []), 'is_scalar')), 300);
            $text = Amount::line($who === '' || str_contains(mb_strtolower($about), mb_strtolower($who)) ? $about : trim($who.'. '.$about), 300);
            $pending = in_array($state, ['PDNG', 'HOLD', 'SCHD'], true);
            // The reference of the bank is the same at each read. A bank that gives none has the same day, amount and
            // words at each read. Two equal lines of one day are two transactions, so they are counted.
            $entry = (string) ($t['entry_reference'] ?? '');
            $ref = ($pending ? 'p' : 'b').$day.'|'.($entry !== '' ? $entry : hash('sha256', $money['amount'].'|'.$money['decimals'].'|'.$text));
            $seen[$ref] = ($seen[$ref] ?? 0) + 1;
            $out[] = $money + ['ref' => self::ref($seen[$ref] === 1 ? $ref : $ref.'|'.$seen[$ref]), 'currency' => Amount::currency($t['transaction_amount']['currency'] ?? null),
                'at' => self::day($day) ?? now()->getTimestamp(), 'text' => $text, 'pending' => $pending];
        }

        return $out;
    }

    public function endApproval(array $account, string $key, string $session): void
    {
        $this->client($account, $key)->delete(self::API.'/sessions/'.$session);
    }

    public function disconnect(array $account, string $key): array
    {
        foreach ((array) ($account['approvals'] ?? []) as $s) {
            $this->endApproval($account, $key, (string) $s['session']);
        }

        return ['ok' => true, 'message' => ''];
    }

    private static function why(object $r): string
    {
        return match (true) {
            in_array($r->json('error'), self::OVER, true) => 'ended',
            $r->status() === 429 || $r->json('error') === 'ASPSP_RATE_LIMIT_EXCEEDED' => 'limit',
            $r->json('error') === 'ASPSP_PSU_ACTION_REQUIRED' => 'ended', // the bank wants to see the person again
            in_array($r->status(), [401, 403], true) => 'refused',
            default => 'no_answer',
        };
    }

    private static function words(string $why): string
    {
        return match ($why) {
            'ended' => __('The approval at the bank ended. Approve the reading there again.'),
            'limit' => __('The bank gives no more answers today. The box reads again later.'),
            'refused' => __('Enable Banking did not accept the application ID with this key file.'),
            default => __('The bank gave no answer. The box reads again later.'),
        };
    }

    private static function time(mixed $text): ?int
    {
        $at = is_string($text) ? strtotime($text) : false;

        return $at === false ? null : $at;
    }

    /** A day of the bank, at noon, so it is the same day for a reader in another time zone. */
    private static function day(mixed $text): ?int
    {
        return is_string($text) && preg_match('/^\d{4}-\d\d-\d\d$/D', $text) ? self::time($text.' 12:00:00 UTC') : null;
    }

    /** An id of the provider that fits the column. */
    private static function ref(string $id): string
    {
        return strlen($id) <= 190 && mb_check_encoding($id, 'UTF-8') ? $id : 'h'.hash('sha256', $id);
    }
}
