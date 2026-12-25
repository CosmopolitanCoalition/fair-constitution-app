<?php

namespace Tests\Support;

use App\Services\Payments\Providers\KeyFile;
use App\Services\Payments\Providers\MoneyCalls;
use App\Services\Payments\Providers\ReadProvider;

/** W-1117: a made-up bank reader, to test what every reader shares. bank.example.test is no real address. */
final class StandInBank implements ReadProvider
{
    public const API = 'https://bank.example.test/v1';

    /** @var list<string> who can connect it */
    public static array $owners = ['user', 'household'];

    public function id(): string
    {
        return 'standin_bank';
    }

    public function name(): string
    {
        return 'Stand-in Bank';
    }

    public function form(): array
    {
        return ['key_file' => true, 'client_id' => true, 'owners' => self::$owners];
    }

    public function calls(array $account): array
    {
        return [['POST', self::API.'/claim'], ['GET', self::API.'/rights'], ['GET', self::API.'/accounts'], ['GET', self::API.'/accounts/*/transactions'], ['DELETE', self::API.'/session']];
    }

    public function clean(array $in, bool $first, array $old): array|string
    {
        $typed = trim((string) ($in['key'] ?? ''));
        $key = $typed === '' ? null : KeyFile::clean($typed);
        if ($key === null && ($first || $typed !== '')) {
            return 'Choose the key file.';
        }

        return ['key' => $key, 'signing' => null, 'mode' => 'live', 'settings' => ['client_id' => (string) ($in['client_id'] ?? $old['settings']['client_id'] ?? '')]];
    }

    public function check(array $account, string $key): array
    {
        return ['ok' => MoneyCalls::client($this, $account)->withToken(md5($key))->get(self::API.'/accounts')->successful(), 'message' => 'Stand-in Bank answered.'];
    }

    public function connect(array $account, string $typed): array
    {
        $r = MoneyCalls::client($this, $account)->post(self::API.'/claim', ['proof' => md5($typed)]);

        return $r->successful() ? ['ok' => true, 'key' => 'lasting-'.$r->json('access'), 'settings' => ['until' => (string) $r->json('until')]] : ['ok' => false, 'message' => 'Stand-in Bank refused the file.'];
    }

    public function permissions(array $account, string $key): array
    {
        $r = MoneyCalls::client($this, $account)->withToken($key)->get(self::API.'/rights');

        return ['answered' => $r->successful(), 'moves' => (array) $r->json('moves', []), 'message' => $r->successful() ? '' : 'Stand-in Bank did not say what the key can do.'];
    }

    public function accounts(array $account, string $key): array
    {
        return ['ok' => true, 'accounts' => (array) MoneyCalls::client($this, $account)->withToken($key)->get(self::API.'/accounts')->json(), 'message' => ''];
    }

    public function transactions(array $account, string $key, string $ref, int $since): array
    {
        return ['ok' => true, 'transactions' => (array) MoneyCalls::client($this, $account)->withToken($key)->get(self::API."/accounts/$ref/transactions", ['since' => $since])->json(), 'message' => ''];
    }

    public function disconnect(array $account, string $key): array
    {
        return ['ok' => MoneyCalls::client($this, $account)->withToken($key)->delete(self::API.'/session')->successful(), 'message' => ''];
    }
}
