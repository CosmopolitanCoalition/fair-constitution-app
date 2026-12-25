<?php

namespace App\Services\Ads\Senders;

use App\Services\Ads\AdPlan;
use App\Services\Ads\AdSender;
use Illuminate\Http\Client\PendingRequest;

/** W-1114. Ads for a post on Reddit (Reddit Ads API). The total stands on the campaign as its lifetime spend. */
class RedditAds extends AdSender
{
    private const CATEGORIES = ['jobs' => 'EMPLOYMENT', 'housing' => 'HOUSING', 'credit' => 'CREDIT'];

    public function problems(AdPlan $plan): array
    {
        return [...self::noPolitics($plan, 'Reddit'), ...self::noAges($plan, 'Reddit')];
    }

    public function accounts(PendingRequest $client, array $config): array
    {
        $out = [];
        foreach (array_slice((array) $this->call($client, 'GET', '/me/businesses')->json('data'), 0, 20) as $b) {
            foreach ((array) $this->call($client, 'GET', '/businesses/'.rawurlencode(self::need($b['id'] ?? null)).'/ad_accounts')->json('data') as $a) {
                $out[] = ['id' => self::need($a['id'] ?? null), 'name' => (string) ($a['name'] ?? $a['id']), 'currency' => (string) ($a['currency'] ?? '')];
            }
        }

        return $out;
    }

    public function make(PendingRequest $client, AdPlan $plan, array $config): void
    {
        $at = '/ad_accounts/'.rawurlencode($plan->adAccount);
        $campaign = $plan->step('campaign', fn () => $this->made($client, $at.'/campaigns', [
            'name' => $plan->name, 'objective' => 'IMPRESSIONS', 'configured_status' => 'PAUSED', 'is_campaign_budget_optimization' => true,
            'goal_type' => 'LIFETIME_SPEND', 'goal_value' => $plan->micros(), 'special_ad_categories' => [self::CATEGORIES[$plan->category] ?? 'NONE'],
        ]));
        $group = $plan->step('group', fn () => $this->made($client, $at.'/ad_groups', [
            'campaign_id' => $campaign, 'name' => $plan->name, 'configured_status' => 'ACTIVE', 'bid_type' => 'CPM', 'bid_strategy' => 'BIDLESS',
            'start_time' => $plan->start()->toIso8601ZuluString(), 'end_time' => $plan->ends->toIso8601ZuluString(), 'targeting' => ['geolocations' => $plan->countries],
        ]));
        $id = (string) $plan->post['id'];
        $plan->step('ad', fn () => $this->made($client, $at.'/ads', [
            'ad_group_id' => $group, 'name' => $plan->name, 'configured_status' => 'ACTIVE', 'post_id' => str_starts_with($id, 't3_') ? $id : 't3_'.$id,
        ]));
    }

    public function turn(PendingRequest $client, AdPlan $plan, bool $on): void
    {
        $this->call($client, 'PATCH', '/campaigns/'.rawurlencode($plan->ids['campaign']), [], ['data' => ['configured_status' => $on ? 'ACTIVE' : 'PAUSED']]);
    }

    public function state(PendingRequest $client, AdPlan $plan): array
    {
        $d = (array) $this->call($client, 'GET', '/campaigns/'.rawurlencode($plan->ids['campaign']))->json('data');

        return ['on' => self::need($d['configured_status'] ?? null) === 'ACTIVE', 'total' => is_numeric($d['goal_value'] ?? null) ? $plan->fromMicros($d['goal_value']) : null];
    }

    public function figures(PendingRequest $client, AdPlan $plan): array
    {
        $d = (array) $this->call($client, 'POST', '/ad_accounts/'.rawurlencode($plan->adAccount).'/reports', [], ['data' => [
            'starts_at' => $plan->starts->copy()->min(now())->startOfDay()->toIso8601ZuluString(), 'ends_at' => now()->utc()->startOfHour()->addHour()->toIso8601ZuluString(),
            'fields' => ['SPEND', 'IMPRESSIONS', 'REACH', 'CLICKS'], 'filter' => 'campaign:id=='.$plan->ids['campaign'],
        ]])->json('data.metrics.0');

        return ['spent' => $plan->fromMicros($d['spend'] ?? 0), 'seen' => (int) ($d['impressions'] ?? 0), 'reached' => (int) ($d['reach'] ?? 0), 'pressed' => (int) ($d['clicks'] ?? 0)];
    }

    private function made(PendingRequest $client, string $path, array $data): string
    {
        return self::need($this->call($client, 'POST', $path, [], ['data' => $data])->json('data.id'));
    }
}
