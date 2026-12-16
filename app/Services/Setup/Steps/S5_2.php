<?php

namespace App\Services\Setup\Steps;

use App\Models\User;
use App\Services\Setup\Connect\ConnectStepPage;
use Illuminate\Http\Request;

/**
 * Setup flow S5.2 (W-0781): Connect, page 1, no outside account needed.
 *
 * Cards: calendar and contacts on the phone (an app password), install the app and allow
 * notifications (open only at a secure address; else greyed with the reason and a link to S5.1),
 * pair a TV, tablet, speaker or car screen (a code from /pair), the media folder, and for the owner
 * only the address lookup (the box half). The connected services page with the part 'no_account'.
 */
class S5_2 extends ConnectStepPage
{
    public const PAGE = 'no_account';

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
        return $this->cardProps($request, $ctx, self::PAGE, $this->extra($ctx));
    }

    public function sample(array $ctx): array
    {
        return $this->sampleCardProps($ctx, self::PAGE, $this->extra($ctx));
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        return $this->cardSave($request, self::PAGE);
    }

    public function probe(?User $user): ?string
    {
        return $this->cardProbe($user, self::PAGE);
    }

    /** The fixed cards of page 1. 'secure' is read from the context, never from the browser. */
    private function extra(array $ctx): array
    {
        return [
            'secure' => (bool) ($ctx['secure'] ?? false),
            'reach_href' => '/setup/walk/S5.1',
            'cards' => [
                ['id' => 'phone_calendar', 'href' => '/settings/calendar-sync', 'secure' => false],
                ['id' => 'install', 'href' => null, 'secure' => true],
                ['id' => 'notifications', 'href' => '/settings/notifications', 'secure' => true],
                ['id' => 'pair', 'href' => '/pair', 'secure' => false],
            ],
        ];
    }
}
