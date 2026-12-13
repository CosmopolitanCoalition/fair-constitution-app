<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Support\ThemeChoice;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** W-0583 - the signed-in person saves their theme: light, dark, or follow the device. Pages read it from the shared "theme" prop. */
class ThemeController extends Controller
{
    /**
     * Saves the choice. A call that asks for JSON gets the saved value. A page form is sent
     * back to the page it came from, which then carries the new "theme" prop.
     */
    public function save(Request $request)
    {
        $data = $request->validate([
            'theme' => ['required', 'string', Rule::in(ThemeChoice::OPTIONS)],
        ]);
        ThemeChoice::save((string) $request->user()->id, $data['theme']);

        if ($request->expectsJson()) {
            return response()->json(['theme' => $data['theme']]);
        }

        return back(303);
    }
}
