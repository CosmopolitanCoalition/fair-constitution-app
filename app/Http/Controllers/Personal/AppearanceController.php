<?php

namespace App\Http\Controllers\Personal;

use App\Domain\Engine\ConstitutionalEngine;
use App\Http\Controllers\Controller;
use App\Services\Node\BoxControl;
use App\Support\Appearance;
use App\Support\DisplaySession;
use App\Support\ReaderLanguage;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Lane A0 - how the app looks for the signed-in person (theme, contrast, colour scheme, text size),
 * and the box default the owner sets. Pages read the values from the shared "appearance" prop.
 */
class AppearanceController extends Controller
{
    /** The person's choices, the values that apply, the box default and the lists of options. */
    public function show(Request $request)
    {
        return response()->json($this->state($request));
    }

    /**
     * Saves the person's choices. Each field is optional; null removes the choice, so the box default
     * applies again. A call that asks for JSON gets the new state. A page form goes back to its page.
     */
    public function save(Request $request)
    {
        DisplaySession::refuseGuestWrite($request);
        $data = $this->validated($request);
        Appearance::savePersonal((string) $request->user()->id, $data);

        return $request->expectsJson() ? response()->json($this->state($request)) : back(303);
    }

    /** Saves the box default. The owner only. */
    public function saveBox(Request $request)
    {
        DisplaySession::refuseGuestWrite($request);
        abort_unless(DisplaySession::operator($request), 403, __('Only the owner of this box sets its default look.'));
        $data = $this->validated($request);
        if (! Appearance::saveBox($data)) {
            abort(409, __('This box has no settings row yet. Finish setup first.'));
        }

        return $request->expectsJson() ? response()->json($this->state($request)) : back(303);
    }

    /** The time zone of the person, and for the owner the one of the box. */
    public function clock(Request $request, BoxControl $box)
    {
        $zone = (string) ($request->user()->timezone ?: 'UTC');

        return response()->json(['zone' => $zone, 'time' => now()->setTimezone($zone)->format('Y-m-d H:i'), 'box_zone' => DisplaySession::operator($request) ? $box->zone() : null]);
    }

    /** Saves the time zone of the person on their record (F-IND-002). With "box", the owner sets the clock of the box to it too. */
    public function saveClock(Request $request, BoxControl $box, ConstitutionalEngine $engine)
    {
        DisplaySession::refuseGuestWrite($request);
        $data = $request->validate(['timezone' => ['required', 'string', 'timezone:all'], 'box' => ['sometimes', 'boolean']]);
        $user = $request->user();
        if ($data['box'] ?? false) {
            abort_unless(DisplaySession::operator($request), 403, __('Only the owner sets the clock of this box.'));
            abort_unless($box->askZone($data['timezone']), 409, __('This box cannot set its own clock.'));
        }
        if ($data['timezone'] !== $user->timezone) {
            $engine->file('F-IND-002', $user, ['timezone' => $data['timezone']]);
            $user->refresh();
        }

        return $this->clock($request, $box);
    }

    /** @return array<string, string|null> */
    private function validated(Request $request): array
    {
        $rules = [];
        foreach (Appearance::FIELDS as $field => $options) {
            $rules[$field] = ['sometimes', 'nullable', 'string', Rule::in($options)];
        }
        $data = $request->validate($rules);
        if ($data === []) {
            throw ValidationException::withMessages(['theme' => __('Send at least one of: :fields.', ['fields' => ReaderLanguage::list(array_keys(Appearance::FIELDS))])]);
        }

        return $data;
    }

    private function state(Request $request): array
    {
        $uid = (string) $request->user()->id;

        return [
            'chosen' => Appearance::personal($uid),
            'values' => Appearance::effective($uid),
            'box' => Appearance::box(),
            'options' => Appearance::FIELDS,
            'can_set_box' => DisplaySession::operator($request),
        ];
    }
}
