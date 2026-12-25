<?php

namespace App\Services\Ads\Senders;

use App\Services\Ads\AdPlan;
use App\Services\Ads\AdSender;
use App\Services\OutsideArchive\Connected\ReadRefused;
use Illuminate\Http\Client\PendingRequest;

/** W-1114. Ads for an own pin (Pinterest API v5). The total stands on the campaign as its lifetime spend cap. */
class PinterestAds extends AdSender
{
    public function problems(AdPlan $plan): array
    {
        return [...self::noPolitics($plan, 'Pinterest'), ...self::noAges($plan, 'Pinterest')];
    }

    public function accounts(PendingRequest $client, array $config): array
    {
        return array_map(fn ($a) => ['id' => self::need($a['id'] ?? null), 'name' => (string) ($a['name'] ?? $a['id']), 'currency' => (string) ($a['currency'] ?? '')],
            array_values(array_filter((array) $this->call($client, 'GET', '/ad_accounts', ['page_size' => 100])->json('items'), 'is_array')));
    }

    public function make(PendingRequest $client, AdPlan $plan, array $config): void
    {
        if ($this->call($client, 'GET', '/pins/'.rawurlencode($plan->post['id']))->json('is_owner') !== true) {
            throw new ReadRefused('refused', 'not_yours');
        }
        $at = '/ad_accounts/'.rawurlencode($plan->adAccount);
        $campaign = $plan->step('campaign', fn () => $this->made($client, 'POST', $at.'/campaigns', [
            'ad_account_id' => $plan->adAccount, 'name' => $plan->name, 'status' => 'PAUSED', 'objective_type' => 'AWARENESS', 'is_campaign_budget_optimization' => true,
            'lifetime_spend_cap' => $plan->micros(), 'start_time' => $plan->start()->getTimestamp(), 'end_time' => $plan->ends->getTimestamp(),
        ]));
        $group = $plan->step('group', fn () => $this->made($client, 'POST', $at.'/ad_groups', [
            'campaign_id' => $campaign, 'name' => $plan->name, 'status' => 'ACTIVE', 'budget_type' => 'CBO_ADGROUP', 'billable_event' => 'IMPRESSION', 'bid_strategy_type' => 'AUTOMATIC_BID',
            'start_time' => $plan->start()->getTimestamp(), 'end_time' => $plan->ends->getTimestamp(), 'targeting_spec' => ['LOCATION' => $plan->countries],
        ]));
        $plan->step('ad', fn () => $this->made($client, 'POST', $at.'/ads', [
            'ad_group_id' => $group, 'name' => $plan->name, 'status' => 'ACTIVE', 'creative_type' => 'REGULAR', 'pin_id' => $plan->post['id'],
        ]));
    }

    public function turn(PendingRequest $client, AdPlan $plan, bool $on): void
    {
        $this->made($client, 'PATCH', '/ad_accounts/'.rawurlencode($plan->adAccount).'/campaigns', ['id' => $plan->ids['campaign'], 'ad_account_id' => $plan->adAccount, 'status' => $on ? 'ACTIVE' : 'PAUSED']);
    }

    public function state(PendingRequest $client, AdPlan $plan): array
    {
        $r = $this->call($client, 'GET', '/ad_accounts/'.rawurlencode($plan->adAccount).'/campaigns/'.rawurlencode($plan->ids['campaign']));

        return ['on' => self::need($r->json('status')) === 'ACTIVE', 'total' => is_numeric($r->json('lifetime_spend_cap')) ? $plan->fromMicros($r->json('lifetime_spend_cap')) : null];
    }

    public function figures(PendingRequest $client, AdPlan $plan): array
    {
        $d = (array) $this->call($client, 'GET', '/ad_accounts/'.rawurlencode($plan->adAccount).'/campaigns/analytics', [
            'campaign_ids' => $plan->ids['campaign'], 'start_date' => $plan->starts->copy()->min(now())->max(now()->subDays(89))->toDateString(), 'end_date' => now()->toDateString(),
            'granularity' => 'TOTAL', 'columns' => 'SPEND_IN_MICRO_DOLLAR,TOTAL_IMPRESSION,TOTAL_CLICKTHROUGH',
        ])->json('0');

        return ['spent' => $plan->fromMicros($d['SPEND_IN_MICRO_DOLLAR'] ?? 0), 'seen' => (int) ($d['TOTAL_IMPRESSION'] ?? 0), 'pressed' => (int) ($d['TOTAL_CLICKTHROUGH'] ?? 0)];
    }

    /** Pinterest takes a list and answers 200 also for a refused entry: the reason stands beside it. */
    private function made(PendingRequest $client, string $method, string $path, array $one): string
    {
        $item = (array) $this->call($client, $method, $path, [], [$one])->json('items.0');
        $why = data_get($item, 'exceptions.message') ?? data_get($item, 'exceptions.0.message');
        if (is_string($why) && $why !== '') {
            throw new ReadRefused('refused', 'refused', null, \App\Services\Integrations\ProviderWords::cut($why));
        }

        return self::need(data_get($item, 'data.id'));
    }
}
