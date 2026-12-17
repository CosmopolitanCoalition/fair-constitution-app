<?php

namespace App\Services\Setup\Steps;

use App\Models\User;
use App\Services\Setup\Connect\ConnectStepPage;
use Illuminate\Http\Request;

/**
 * Setup flow S7.3 (W-0781): network and device monitoring. Box step, asked of the owner.
 *
 * 'Connect Zabbix' (address and token) and 'Connect UniFi' (controller, site, read-only key), or
 * Skip. The connected services page with the part 'monitoring'.
 */
class S7_3 extends ConnectStepPage
{
    public const PAGE = 'monitoring';

    public function component(): string
    {
        return self::SERVICES;
    }

    public function part(): string
    {
        return self::PAGE;
    }

    public function authorize(Request $request, array $ctx): bool
    {
        return $this->owner($request);
    }

    public function props(Request $request, array $ctx): array
    {
        return $this->cardProps($request, $ctx, self::PAGE);
    }

    public function sample(array $ctx): array
    {
        return $this->sampleCardProps($ctx, self::PAGE);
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
