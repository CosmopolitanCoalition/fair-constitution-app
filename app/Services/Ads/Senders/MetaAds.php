<?php

namespace App\Services\Ads\Senders;

use App\Services\Ads\AdPlan;
use App\Services\Ads\AdSender;
use App\Services\OutsideArchive\Connected\ReadRefused;
use Illuminate\Http\Client\PendingRequest;

/** W-1114. Ads for a post of a Facebook Page or an Instagram account (Meta Marketing API). The total stands on the campaign as its lifetime budget. */
class MetaAds extends AdSender
{
    private const CATEGORIES = ['politics' => 'ISSUES_ELECTIONS_POLITICS', 'jobs' => 'EMPLOYMENT', 'housing' => 'HOUSING', 'credit' => 'FINANCIAL_PRODUCTS_SERVICES'];

    public function __construct(private readonly string $service) {}

    public function accounts(PendingRequest $client, array $config): array
    {
        $rows = $this->call($client, 'GET', '/me/adaccounts', ['fields' => 'account_id,name,currency,account_status', 'limit' => 100])->json('data');

        return array_map(fn ($a) => ['id' => self::need($a['account_id'] ?? null), 'name' => (string) ($a['name'] ?? $a['account_id']), 'currency' => (string) ($a['currency'] ?? '')],
            array_values(array_filter((array) $rows, fn ($a) => is_array($a) && (int) ($a['account_status'] ?? 0) === 1)));
    }

    public function make(PendingRequest $client, AdPlan $plan, array $config): void
    {
        $at = '/act_'.rawurlencode($plan->adAccount);
        $special = isset(self::CATEGORIES[$plan->category]) ? [self::CATEGORIES[$plan->category]] : [];
        $campaign = $plan->step('campaign', fn () => $this->made($client, $at.'/campaigns', [
            'name' => $plan->name, 'objective' => 'OUTCOME_ENGAGEMENT', 'status' => 'PAUSED', 'lifetime_budget' => $plan->total, 'bid_strategy' => 'LOWEST_COST_WITHOUT_CAP',
            'special_ad_categories' => $special,
        ] + ($special !== [] ? ['special_ad_category_country' => $plan->countries] : [])));
        // What stands under the campaign is on, so the campaign is the one switch.
        $set = $plan->step('set', fn () => $this->made($client, $at.'/adsets', [
            'name' => $plan->name, 'campaign_id' => $campaign, 'status' => 'ACTIVE', 'billing_event' => 'IMPRESSIONS', 'optimization_goal' => 'POST_ENGAGEMENT', 'destination_type' => 'ON_POST',
            'start_time' => $plan->start()->toIso8601String(), 'end_time' => $plan->ends->toIso8601String(),
            'targeting' => ['geo_locations' => ['countries' => $plan->countries], 'age_min' => $plan->ageMin ?? 18, 'age_max' => $plan->ageMax ?? 65,
                'publisher_platforms' => [$this->service], 'targeting_automation' => ['advantage_audience' => 0]],
            'dsa_beneficiary' => $plan->advertiser, 'dsa_payor' => $plan->advertiser,
        ]));
        $creative = $plan->step('creative', fn () => $this->made($client, $at.'/adcreatives', ['name' => $plan->name] + $this->post($client, $plan, $config)));
        $plan->step('ad', fn () => $this->made($client, $at.'/ads', ['name' => $plan->name, 'adset_id' => $set, 'creative' => ['creative_id' => $creative], 'status' => 'ACTIVE']));
    }

    public function turn(PendingRequest $client, AdPlan $plan, bool $on): void
    {
        $this->call($client, 'POST', '/'.rawurlencode($plan->ids['campaign']), [], ['status' => $on ? 'ACTIVE' : 'PAUSED']);
    }

    public function state(PendingRequest $client, AdPlan $plan): array
    {
        $r = $this->call($client, 'GET', '/'.rawurlencode($plan->ids['campaign']), ['fields' => 'status,lifetime_budget']);

        return ['on' => self::need($r->json('status')) === 'ACTIVE', 'total' => is_numeric($r->json('lifetime_budget')) ? (int) $r->json('lifetime_budget') : null];
    }

    public function figures(PendingRequest $client, AdPlan $plan): array
    {
        $d = (array) $this->call($client, 'GET', '/'.rawurlencode($plan->ids['campaign']).'/insights', ['fields' => 'spend,impressions,reach,clicks', 'date_preset' => 'maximum'])->json('data.0');

        return ['spent' => $plan->fromDecimal($d['spend'] ?? 0), 'seen' => (int) ($d['impressions'] ?? 0), 'reached' => (int) ($d['reach'] ?? 0), 'pressed' => (int) ($d['clicks'] ?? 0)];
    }

    private function made(PendingRequest $client, string $path, array $body): string
    {
        return self::need($this->call($client, 'POST', $path, [], $body)->json('id'));
    }

    /** @return array<string, string> the post as Meta names it in an ad */
    private function post(PendingRequest $client, AdPlan $plan, array $config): array
    {
        $id = (string) ($plan->post['id'] ?? '');
        if ($this->service === 'facebook') {
            if (str_contains($id, '_')) {
                return ['object_story_id' => $id];
            }
            $page = (string) preg_replace('/\D/', '', (string) (($plan->post['page'] ?? '') ?: ($config['page_id'] ?? '')));
            if ($page === '') {
                throw new ReadRefused('setting', 'setting', 'page_id');
            }
            $story = '';
            try { // the ID of a video is not the ID of its post
                $story = (string) $this->call($client, 'GET', '/'.rawurlencode($id), ['fields' => 'post_id'])->json('post_id');
            } catch (ReadRefused $e) {
                $e->reason === 'no_answer' && throw $e;
            }
            $story = $story !== '' ? $story : $id;

            return ['object_story_id' => str_contains($story, '_') ? $story : $page.'_'.$story];
        }
        $want = (string) (($plan->post['page'] ?? '') ?: ($config['ig_user_id'] ?? ''));
        foreach ((array) $this->call($client, 'GET', '/me/accounts', ['fields' => 'id,instagram_business_account', 'limit' => 100])->json('data') as $p) {
            $ig = (string) data_get($p, 'instagram_business_account.id', '');
            if ($ig !== '' && ($want === '' || $ig === $want)) {
                return ['object_id' => (string) $p['id'], 'instagram_user_id' => $ig, 'source_instagram_media_id' => $id];
            }
        }
        throw new ReadRefused('refused', 'wrong_account');
    }
}
