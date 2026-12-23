<?php

namespace App\Services\Setup\Steps;

use App\Http\Controllers\Personal\SettingsController;
use App\Models\User;
use App\Services\Setup\Connect\ConnectStepPage;
use App\Support\RegistrationGate;
use App\Support\ThemeChoice;
use Illuminate\Http\Request;

/**
 * Setup flow S6.1 (W-0781): your defaults. One page, for reading, with one choice for the owner.
 *
 * Every line reads what the box uses now (SettingsController::defaults): profile card, memory,
 * quiet hours, previews, digests, theme, language, second factor, backups. Rules of the box that
 * have no setting are said as rules. Text size, contrast and reduced motion read 'not built'.
 * The theme has one owner, the security page (/connections/security, Settings/ThemeChoice). Its line
 * here links there (merged pages ruling 2026-12-13). The owner also sees who may make an account on
 * this box (the box half). The page shows the one control for it (Setup/RegistrationChoice, also on the
 * household page), which saves through POST /api/setup/connect/registration. This step saves nothing.
 */
class S6_1 extends ConnectStepPage
{
    public function component(): string
    {
        return self::STEP_PAGE;
    }

    public function part(): string
    {
        return 'defaults';
    }

    public function props(Request $request, array $ctx): array
    {
        $owner = $this->owner($request);

        return [
            'part' => 'defaults',
            'rows' => SettingsController::defaults($request->user(), $owner),
            'is_owner' => $owner,
            'registration' => $owner ? ['mode' => RegistrationGate::mode(), 'source' => RegistrationGate::source(), 'modes' => RegistrationGate::MODES] : null,
        ];
    }

    public function sample(array $ctx): array
    {
        $owner = $this->sampleOwner($ctx);
        $rows = [
            ['id' => 'private', 'kind' => 'rule', 'value' => null, 'href' => null],
            ['id' => 'sharing', 'kind' => 'rule', 'value' => null, 'href' => null],
            ['id' => 'profile_findable', 'kind' => 'live', 'value' => false, 'href' => null],
            ['id' => 'memory', 'kind' => 'live', 'value' => true, 'href' => null],
            ['id' => 'quiet_hours', 'kind' => 'live', 'value' => false, 'href' => null],
            ['id' => 'previews', 'kind' => 'live', 'value' => false, 'href' => null],
            ['id' => 'digests', 'kind' => 'live', 'value' => '08:00, 18:00', 'href' => null],
            ['id' => 'theme', 'kind' => 'live', 'value' => ThemeChoice::DEVICE, 'href' => ThemeChoice::PAGE],
            ['id' => 'language', 'kind' => 'live', 'value' => 'en', 'href' => null],
            ['id' => 'join_requests', 'kind' => 'rule', 'value' => null, 'href' => null],
            ['id' => 'second_factor', 'kind' => 'live', 'value' => false, 'href' => null],
            ['id' => 'backups', 'kind' => 'live', 'value' => ['people' => 'hourly', 'files' => 'dailyAt 02:40'], 'href' => null],
            ['id' => 'text_size', 'kind' => 'not_built', 'value' => null, 'href' => null],
            ['id' => 'guest_link', 'kind' => 'rule', 'value' => null, 'href' => null],
            ['id' => 'money', 'kind' => 'rule', 'value' => null, 'href' => null],
        ];
        if ($owner) {
            $rows[] = ['id' => 'registration', 'kind' => 'live', 'value' => 'open', 'href' => null];
        }

        return [
            'part' => 'defaults',
            'rows' => $rows,
            'is_owner' => $owner,
            'registration' => $owner ? ['mode' => 'open', 'source' => 'file', 'modes' => RegistrationGate::MODES] : null,
        ];
    }

    public function rules(Request $request, array $ctx): array
    {
        return [];
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        return ['next' => null, 'summary' => __('Read'), 'reload' => false];
    }

    public function probe(?User $user): ?string
    {
        return null;
    }
}
