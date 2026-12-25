<?php

namespace App\Services\Ads\Senders;

use App\Services\Ads\AdPlan;
use App\Services\Ads\AdSender;
use App\Services\OutsideArchive\Connected\ReadRefused;
use App\Services\Payments\Money;
use App\Services\Publishing\Platforms\LinkedInAdapter;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/** W-1114. Ads for a post of a LinkedIn Page (LinkedIn Marketing API). The total stands on the campaign as its total budget. */
class LinkedInAds extends AdSender
{
    public function problems(AdPlan $plan): array
    {
        return [...self::noPolitics($plan, 'LinkedIn'), ...self::noAges($plan, 'LinkedIn'),
            ...(($plan->post['page'] ?? '') === '' ? [__('LinkedIn promotes only a post of a LinkedIn Page. Post it as your Page first.')] : [])];
    }

    public function accounts(PendingRequest $client, array $config): array
    {
        $rows = $this->ask($client, 'GET', '/adAccounts?q=search')->json('elements');

        return array_map(fn ($a) => ['id' => self::need($a['id'] ?? null), 'name' => (string) ($a['name'] ?? $a['id']), 'currency' => (string) ($a['currency'] ?? '')],
            array_values(array_filter((array) $rows, fn ($a) => is_array($a) && ($a['status'] ?? '') === 'ACTIVE')));
    }

    public function make(PendingRequest $client, AdPlan $plan, array $config): void
    {
        $at = '/adAccounts/'.rawurlencode($plan->adAccount);
        $account = 'urn:li:sponsoredAccount:'.$plan->adAccount;
        $money = ['amount' => Money::decimal($plan->total, $plan->currency), 'currencyCode' => $plan->currency];
        $run = ['start' => $plan->start()->getTimestampMs(), 'end' => $plan->ends->getTimestampMs()];
        $group = $plan->step('group', fn () => $this->made($this->ask($client, 'POST', $at.'/adCampaignGroups', [
            'account' => $account, 'name' => $plan->name, 'status' => 'ACTIVE', 'runSchedule' => $run, 'totalBudget' => $money,
        ])));
        $campaign = $plan->step('campaign', fn () => $this->made($this->ask($client, 'POST', $at.'/adCampaigns', [
            'account' => $account, 'campaignGroup' => 'urn:li:sponsoredCampaignGroup:'.$group, 'associatedEntity' => 'urn:li:organization:'.$plan->post['page'], 'name' => $plan->name,
            'type' => 'SPONSORED_UPDATES', 'costType' => 'CPM', 'optimizationTargetType' => 'MAX_IMPRESSION', 'pacingStrategy' => 'LIFETIME', 'unitCost' => ['amount' => '0', 'currencyCode' => $plan->currency],
            'totalBudget' => $money, 'runSchedule' => $run, 'locale' => ['country' => 'US', 'language' => 'en'], 'offsiteDeliveryEnabled' => false, 'audienceExpansionEnabled' => false,
            'politicalIntent' => 'NOT_POLITICAL', 'status' => 'PAUSED',
            'targetingCriteria' => ['include' => ['and' => [['or' => ['urn:li:adTargetingFacet:locations' => array_map(fn (string $c) => $this->place($client, $c), $plan->countries)]]]]],
        ])));
        $plan->step('ad', fn () => $this->made($this->ask($client, 'POST', $at.'/creatives', [
            'content' => ['reference' => $plan->post['id']], 'campaign' => 'urn:li:sponsoredCampaign:'.$campaign, 'intendedStatus' => 'ACTIVE',
        ])));
    }

    public function turn(PendingRequest $client, AdPlan $plan, bool $on): void
    {
        $this->ask($client, 'POST', $this->campaign($plan), ['patch' => ['$set' => ['status' => $on ? 'ACTIVE' : 'PAUSED']]], ['X-RestLi-Method' => 'PARTIAL_UPDATE']);
    }

    public function state(PendingRequest $client, AdPlan $plan): array
    {
        $r = $this->ask($client, 'GET', $this->campaign($plan));
        $total = $r->json('totalBudget.amount');

        return ['on' => self::need($r->json('status')) === 'ACTIVE', 'total' => is_numeric($total) ? $plan->fromDecimal($total) : null];
    }

    public function figures(PendingRequest $client, AdPlan $plan): array
    {
        $day = $plan->starts->copy()->min(now());
        $d = (array) $this->ask($client, 'GET', '/adAnalytics?q=analytics&pivot=CAMPAIGN&timeGranularity=ALL&dateRange=(start:(year:'.$day->year.',month:'.$day->month.',day:'.$day->day.'))'
            .'&campaigns=List('.rawurlencode('urn:li:sponsoredCampaign:'.$plan->ids['campaign']).')&fields=costInLocalCurrency,impressions,clicks')->json('elements.0');

        return ['spent' => $plan->fromDecimal($d['costInLocalCurrency'] ?? 0), 'seen' => (int) ($d['impressions'] ?? 0), 'pressed' => (int) ($d['clicks'] ?? 0)];
    }

    private function campaign(AdPlan $plan): string
    {
        return '/adAccounts/'.rawurlencode($plan->adAccount).'/adCampaigns/'.rawurlencode($plan->ids['campaign']);
    }

    /** LinkedIn names a country by a number of its own. Its English name finds it. */
    private function place(PendingRequest $client, string $country): string
    {
        $name = (string) \Locale::getDisplayRegion('-'.$country, 'en');
        $found = $this->ask($client, 'GET', '/adTargetingEntities?q=typeahead&queryVersion=QUERY_USES_URNS&facet='.rawurlencode('urn:li:adTargetingFacet:locations')
            .'&query='.rawurlencode($name).'&locale=(language:en,country:US)')->json('elements');
        foreach ((array) $found as $e) {
            if (mb_strtolower((string) ($e['name'] ?? '')) === mb_strtolower($name)) {
                return self::need($e['urn'] ?? null);
            }
        }
        throw new ReadRefused('refused', 'country', $country);
    }

    /** The address is whole: LinkedIn reads its brackets and commas as they stand. */
    private function ask(PendingRequest $client, string $method, string $path, ?array $body = null, array $headers = []): Response
    {
        return $this->call($client, $method, $path, [], $body, $headers + [
            'LinkedIn-Version' => LinkedInAdapter::version(), 'X-Restli-Protocol-Version' => '2.0.0',
        ]);
    }

    /** The ID of what was made stands in the head of the answer. */
    private function made(Response $r): string
    {
        return self::need($r->header('x-restli-id') ?: $r->header('x-linkedin-id') ?: $r->json('id'));
    }
}
