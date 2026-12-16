<?php

namespace App\Services\Setup\Steps;

use App\Models\User;
use App\Services\Setup\Connect\ConnectStepPage;
use Illuminate\Http\Request;

/**
 * Setup flow S5.3 (W-0781, W-0778): Connect, page 2, accounts that need only a token.
 *
 * Telegram, Discord, stream keys, TMDB, n8n, Twilio texts and calls, Cloudflare (under 'More' for a
 * person who is not the owner), and the person's own model key or local model, with 'This box
 * already gives you an assistant' when the owner shares one. Cards are ordered by the S1.5 help
 * tiles; the rest fold under 'More'. Bluesky is never shown in the flow.
 */
class S5_3 extends ConnectStepPage
{
    public const PAGE = 'token';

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
        return $this->cardProps($request, $ctx, self::PAGE, ['assistant_shared' => $this->assistantShared()]);
    }

    public function sample(array $ctx): array
    {
        return $this->sampleCardProps($ctx, self::PAGE, ['assistant_shared' => ! $this->sampleOwner($ctx) && (bool) ($ctx['model_key'] ?? false)]);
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
