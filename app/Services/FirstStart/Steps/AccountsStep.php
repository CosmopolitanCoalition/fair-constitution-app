<?php

namespace App\Services\FirstStart\Steps;

use App\Services\FirstStart\FirstStartContext;
use App\Services\FirstStart\FirstStartStep;
use App\Services\Integrations\ConnectionChoices;
use App\Services\Integrations\ConnectionList;
use Illuminate\Support\Facades\Route;

/**
 * Lane S5, step "accounts" (Connect your accounts). Optional.
 *
 * Work row W-1108: the step offers EVERY connection that has a guide. The one list is
 * App\Services\Integrations\ConnectionList; this step adds no name of its own. The list comes in
 * groups, with a few connections of each group shown first. For each one the person connects it now
 * (the page of its guide, with ?from=first-start, so the page shows a way back to the flow:
 * Components/FirstStart/BackToFirstStart), puts it off with a time for the reminder, or says no
 * (ConnectionChoices, route connections.offer.choose). A code on the screen opens the same guide on a
 * phone (PhoneSteps, route connections.phone).
 *
 * Nothing is connected here: each page keeps its own form, and no key field is a password field.
 */
class AccountsStep implements FirstStartStep
{
    public const RETURN = '?from=first-start';

    public function data(FirstStartContext $ctx): array
    {
        $list = null;
        $owners = [];
        if ($ctx->hasPerson()) {
            $all = app(ConnectionList::class);
            $list = self::withReturn($all->offered($ctx->user, 'user', (string) $ctx->userId()));
            $owners = $all->owners($ctx->user);
        }

        return [
            'signed_in' => $ctx->hasPerson(),
            'list' => $list,
            'owners' => $owners,
            'whens' => ConnectionChoices::WHENS,
            'offer' => Route::has('connections.offer') ? '/connections/offer'.self::RETURN : null,
            'payments' => Route::has('connections.payments') ? '/connections/payments'.self::RETURN : null,
            'model_keys' => Route::has('assistant-keys.show') ? '/assistant-keys'.self::RETURN : null,
            'all_services' => Route::has('connections.services') ? '/connections/services'.self::RETURN : null,
            'keys_page' => Route::has('spaces.keys') ? '/keys'.self::RETURN : null,
        ];
    }

    /** The list with the way back to the flow on the address of every guide. */
    public static function withReturn(?array $list): ?array
    {
        if ($list === null) {
            return null;
        }
        foreach ($list['groups'] as $g => $group) {
            foreach ($group['items'] as $i => $item) {
                $href = (string) ($item['href'] ?? '');
                $list['groups'][$g]['items'][$i]['href'] = $href === '' ? null : $href.(str_contains($href, '?') ? '&from=first-start' : self::RETURN);
            }
        }

        return $list;
    }

    public function rules(FirstStartContext $ctx): array
    {
        return ['opened' => ['nullable', 'string', 'max:40']];
    }

    public function apply(FirstStartContext $ctx, array $values): array
    {
        $opened = preg_match('/^[a-z][a-z0-9_]{0,39}$/', (string) ($values['opened'] ?? '')) ? (string) $values['opened'] : null;

        return ['opened' => $opened];
    }
}
