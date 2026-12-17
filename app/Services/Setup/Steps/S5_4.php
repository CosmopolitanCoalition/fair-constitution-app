<?php

namespace App\Services\Setup\Steps;

use App\Models\User;
use App\Services\Node\SelfAddress;
use App\Services\Setup\Connect\ConnectStepPage;
use Illuminate\Http\Request;

/**
 * Setup flow S5.4 (W-0781): Connect, page 3, accounts that need an app made at the provider.
 *
 * Microsoft and Google (calendar, contacts, inbox, read only), Mastodon and the posting accounts.
 * Each card has its recipe and the return address. The return address must be reachable by the
 * provider, so the page says so until S5.1 gives the box an outside address. The step list hides
 * this step from a child by default.
 */
class S5_4 extends ConnectStepPage
{
    public const PAGE = 'provider_app';

    public function component(): string
    {
        return self::SERVICES;
    }

    public function part(): string
    {
        return self::PAGE;
    }

    public function props(Request $request, array $ctx): array
    {
        return $this->cardProps($request, $ctx, self::PAGE, ['reach_saved' => SelfAddress::saved() !== null, 'reach_href' => '/setup/walk/S5.1']);
    }

    public function sample(array $ctx): array
    {
        return $this->sampleCardProps($ctx, self::PAGE, ['reach_saved' => (bool) ($ctx['secure'] ?? false), 'reach_href' => '/setup/walk/S5.1']);
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        return $this->cardSave($request, self::PAGE);
    }

    public function probe(?User $user): ?string
    {
        return $this->cardProbe($user, self::PAGE);
    }
}
