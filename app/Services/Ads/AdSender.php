<?php

namespace App\Services\Ads;

use App\Services\Integrations\ProviderWords;
use App\Services\OutsideArchive\Connected\AccountPosts;
use App\Services\OutsideArchive\Connected\ReadRefused;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * W-1114. The one door to the ads of a platform. One small class for each platform.
 *
 * make() makes everything under one campaign that is PAUSED, with the hard total and the end date at the
 * platform itself, so the limit holds also when this box is off. turn() is one call on that campaign: it
 * is the only switch that lets money be spent, and the same call stops it.
 *
 * UNVERIFIED against the real services until a test ad account is used. The addresses and the fields
 * were written from the public descriptions of each service.
 */
abstract class AdSender
{
    /**
     * The ad accounts the signed-in person can use.
     *
     * @param  array<string, mixed>  $config  the plain settings of the account
     * @return list<array{id: string, name: string, currency: string}>
     */
    abstract public function accounts(PendingRequest $client, array $config): array;

    /** @param  array<string, mixed>  $config */
    abstract public function make(PendingRequest $client, AdPlan $plan, array $config): void;

    abstract public function turn(PendingRequest $client, AdPlan $plan, bool $on): void;

    /** @return array{on: bool, total: ?int} what the platform holds now; the total in the smallest unit of the currency */
    abstract public function state(PendingRequest $client, AdPlan $plan): array;

    /** @return array{spent: int, seen: int, reached?: int, pressed: int} */
    abstract public function figures(PendingRequest $client, AdPlan $plan): array;

    /** @return list<string> what this platform cannot do for this plan, each as one sentence */
    public function problems(AdPlan $plan): array
    {
        return [];
    }

    /** One call. @param  array<string, mixed>|list<mixed>|null  $body  sent as JSON */
    protected function call(PendingRequest $client, string $method, string $path, array $query = [], ?array $body = null, array $headers = []): Response
    {
        $options = array_filter(['query' => $query, 'json' => $body], fn ($v) => $v !== null && $v !== []);
        try {
            $r = (clone $client)->replaceHeaders($headers)->send($method, $path, $options);
        } catch (ConnectionException) {
            throw new ReadRefused('refused', 'no_answer');
        }
        if (! $r->successful()) {
            throw AccountPosts::refused($r, ProviderWords::keysOf($client));
        }

        return $r;
    }

    /** A value of an answer that must be there. */
    protected static function need(mixed $value): string
    {
        return is_scalar($value) && (string) $value !== '' ? (string) $value : throw new ReadRefused('refused', 'odd_answer');
    }

    protected static function noPolitics(AdPlan $plan, string $name): array
    {
        return $plan->category === 'politics' ? [__(':name takes no political ads this way.', ['name' => $name])] : [];
    }

    protected static function noAges(AdPlan $plan, string $name): array
    {
        return $plan->ageMin !== null || $plan->ageMax !== null ? [__(':name does not choose readers by these ages. Leave the ages empty.', ['name' => $name])] : [];
    }
}
