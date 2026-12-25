<?php

namespace Tests\Support;

use App\Services\Payments\Providers\MoneyProvider;
use App\Services\Payments\Providers\MoneyRule;
use App\Services\Payments\Providers\PaymentProvider;
use App\Services\Payments\Providers\PaymentProviders;
use App\Services\Payments\Providers\ReadProvider;

/** W-1117: reads one adapter of an outside money connection and says what breaks the rule (MoneyRule). */
final class MoneyRuleCheck
{
    /** Ways to reach the network that are not MoneyCalls. */
    private const OTHER_WAYS = ['Http', 'GuzzleHttp', 'Guzzle', 'Client', 'PendingRequest', 'file_get_contents', 'fopen', 'fsockopen', 'pfsockopen', 'stream_socket_client', 'stream_context_create', 'exec', 'shell_exec', 'proc_open', 'passthru', 'system'];

    /**
     * @param  array<string, mixed>  $account  a stored account to ask calls() with; the mode is tried for every mode of the form
     * @return list<string>
     */
    public static function problems(string $id, MoneyProvider $p, array $account = ['id' => 'a', 'mode' => 'live', 'settings' => ['server' => 'https://shop.example.test']]): array
    {
        $bad = [];
        if ($p->id() !== $id || ! preg_match('/^[a-z][a-z0-9_]{0,15}$/', $id)) {
            $bad[] = 'the id is not the id of the list, or it is longer than 16 characters';
        }
        if (($p instanceof PaymentProvider) === ($p instanceof ReadProvider)) {
            $bad[] = 'an adapter receives or reads, and not both';
        }
        foreach (array_diff(array_keys($p->form()), array_keys(PaymentProviders::FORM)) as $k) {
            $bad[] = "the form has no part $k";
        }
        $form = $p->form() + PaymentProviders::FORM;
        if (array_diff($form['owners'], PaymentProviders::OWNERS) !== [] || $form['owners'] === [] || array_filter($form['modes'], fn ($m) => strlen($m) > 8) !== []) {
            $bad[] = 'a kind of owner that does not exist, or a mode of more than 8 characters';
        }
        // The methods.
        foreach ((new \ReflectionClass($p))->getMethods() as $m) {
            $words = array_map('strtolower', preg_split('/(?=[A-Z])|_/', $m->getName(), -1, PREG_SPLIT_NO_EMPTY) ?: []);
            if (array_intersect($words, MoneyRule::METHOD_WORDS) !== [] || in_array(strtolower($m->getName()), ['refund', 'refundpayment', 'giveback', 'placeorder'], true)) {
                $bad[] = 'the method '.$m->getName().' moves money';
            }
        }
        // The calls.
        $hosts = [];
        foreach ($form['modes'] ?: [$account['mode']] as $mode) {
            $calls = $p->calls(['mode' => $mode] + $account);
            if ($calls === []) {
                $bad[] = 'the list of calls is empty';
            }
            foreach ($calls as [$method, $url]) {
                $u = parse_url($url);
                $hosts[] = $u['host'] ?? '';
                if (! in_array($method, ['GET', 'POST', 'DELETE'], true) || ($u['scheme'] ?? '') !== 'https' || str_contains($u['host'] ?? '*', '*') || strlen(trim($u['path'] ?? '', '/*')) < 2) {
                    $bad[] = "the call $method $url is not one fixed address";
                }
                if (MoneyRule::movesMoney($u['path'] ?? '')) {
                    $bad[] = "the call $method $url moves money";
                }
            }
            if ($p instanceof PaymentProvider) {
                $hosts = array_merge($hosts, $p->checkoutHosts(['mode' => $mode] + $account));
            }
        }
        // The source.
        $shown = array_map(fn ($u) => (string) parse_url($u, PHP_URL_HOST), array_filter([$form['console'], $form['help']]));
        foreach (\PhpToken::tokenize((string) file_get_contents((string) (new \ReflectionClass($p))->getFileName())) as $t) {
            if ($t->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                $parts = explode('\\', trim($t->text, '\\'));
                if (array_intersect($parts, self::OTHER_WAYS) !== [] || str_starts_with($t->text, 'curl_')) {
                    $bad[] = "line $t->line: a call must go through MoneyCalls ($t->text)";
                }
                if (in_array('Economy', $parts, true)) {
                    $bad[] = "line $t->line: the community economy is separate";
                }
            }
            if ($t->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE]) && preg_match_all('#https?://([A-Za-z0-9.-]+)#', $t->text, $m)) {
                foreach (array_diff($m[1], $hosts, $shown) as $host) {
                    // The other mode of the provider is in $hosts too, because every mode was asked.
                    $bad[] = "line $t->line: the address $host is not in the list of calls";
                }
            }
        }

        return $bad;
    }
}
