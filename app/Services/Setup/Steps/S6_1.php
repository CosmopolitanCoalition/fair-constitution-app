<?php

namespace App\Services\Setup\Steps;

use App\Http\Controllers\Personal\SettingsController;
use App\Models\User;
use App\Services\Setup\Connect\ConnectStepPage;
use App\Support\RegistrationGate;
use App\Support\ThemeChoice;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Setup flow S6.1 (W-0781): your defaults. One page, for reading, with two choices.
 *
 * Every line reads what the box uses now (SettingsController::defaults): profile card, memory,
 * quiet hours, previews, digests, theme, language, second factor, backups. Rules of the box that
 * have no setting are said as rules. Text size, contrast and reduced motion read 'not built'.
 * The person may pick the theme here. The owner also sees and sets who may make an account on this
 * box (the box half): the stored registration mode, which RegistrationGate reads first.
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
            'themes' => ThemeChoice::OPTIONS,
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
            ['id' => 'theme', 'kind' => 'live', 'value' => ThemeChoice::DEVICE, 'href' => null],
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
            'themes' => ThemeChoice::OPTIONS,
        ];
    }

    public function rules(Request $request, array $ctx): array
    {
        return [
            'registration_mode' => ['nullable', 'string', Rule::in(RegistrationGate::MODES)],
            'theme' => ['nullable', 'string', Rule::in(ThemeChoice::OPTIONS)],
        ];
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        $summary = [];
        if (! empty($data['theme'])) {
            ThemeChoice::save((string) $request->user()->id, (string) $data['theme']);
            $summary[] = 'Theme '.$data['theme'];
        }
        // The mode in force is not stored again: a page read leaves the settings file in charge.
        if (! empty($data['registration_mode']) && $data['registration_mode'] !== RegistrationGate::mode()) {
            // The box half: the owner only, on their own session.
            if (! $this->owner($request)) {
                throw new HttpResponseException(response()->json(['error' => __('Only the owner of this box chooses who may make an account.')], 403));
            }
            if (! RegistrationGate::set((string) $data['registration_mode'])) {
                throw new HttpResponseException(response()->json(['error' => __('This box needs a database update before that can be saved.')], 422));
            }
            $summary[] = 'Accounts '.$data['registration_mode'];
        }

        return ['next' => null, 'summary' => $summary === [] ? 'Read' : implode(', ', $summary), 'reload' => false];
    }

    public function probe(?User $user): ?string
    {
        return null;
    }
}
