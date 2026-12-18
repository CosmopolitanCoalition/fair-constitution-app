<?php

namespace App\Services\FirstStart\Steps;

use App\Services\FirstStart\FirstStartContext;
use App\Services\FirstStart\FirstStartStep;
use App\Services\Integrations\Integrations;
use App\Services\Integrations\SetupRecipes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/**
 * Lane S5, step "accounts" (Connect your accounts). Optional.
 *
 * Lists the outside services that have a guided setup page (Integrations::catalog with a recipe in
 * SetupRecipes, page /connections/services/<id>/setup), the payments page (/connections/payments)
 * and the assistant model keys (/assistant-keys). Each one is a "connect now" link with
 * ?from=first-start, so the page shows a way back to the flow (Components/FirstStart/BackToFirstStart).
 * Nothing is connected here: each page keeps its own form, and no key field is a password field.
 * Shows which services the person has already saved.
 */
class AccountsStep implements FirstStartStep
{
    public const RETURN = '?from=first-start';

    /** The groups the screen shows, in order. A service not named here goes under "other". */
    private const GROUPS = [
        'accounts' => ['google', 'microsoft'],
        'messages' => ['texts', 'phone'],
        'assistant' => ['model', 'local_model'],
        'home' => ['home_assistant', 'media'],
        'web' => ['cloudflare', 'geocoder', 'n8n', 'zabbix'],
    ];

    public function data(FirstStartContext $ctx): array
    {
        $saved = [];
        if ($ctx->hasPerson() && Schema::hasTable('user_integrations')) {
            $saved = DB::table('user_integrations')->where('user_id', (string) $ctx->userId())->pluck('provider')
                ->map(fn ($p) => Integrations::base((string) $p))->unique()->values()->all();
        }
        $services = [];
        foreach (Integrations::catalog() as $p) {
            if (SetupRecipes::service($p['id']) === null) {
                continue;
            }
            $group = 'other';
            foreach (self::GROUPS as $g => $ids) {
                if (in_array($p['id'], $ids, true)) {
                    $group = $g;
                }
            }
            $services[] = ['id' => $p['id'], 'name' => $p['name'], 'does' => $p['does'], 'group' => $group,
                'connected' => in_array($p['id'], $saved, true),
                'href' => '/connections/services/'.$p['id'].'/setup'.self::RETURN];
        }

        return [
            'signed_in' => $ctx->hasPerson(),
            'services' => $services,
            'payments' => Route::has('connections.payments') ? '/connections/payments'.self::RETURN : null,
            'model_keys' => Route::has('assistant-keys.show') ? '/assistant-keys'.self::RETURN : null,
            'all_services' => Route::has('connections.services') ? '/connections/services'.self::RETURN : null,
            'keys_page' => Route::has('spaces.keys') ? '/keys'.self::RETURN : null,
        ];
    }

    public function rules(FirstStartContext $ctx): array
    {
        return ['opened' => ['nullable', 'string', 'max:40']];
    }

    public function apply(FirstStartContext $ctx, array $values): array
    {
        $opened = preg_match('/^[a-z_]{1,40}$/', (string) ($values['opened'] ?? '')) ? (string) $values['opened'] : null;

        return ['opened' => $opened];
    }
}
