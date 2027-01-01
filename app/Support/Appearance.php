<?php

namespace App\Support;

use App\Services\Node\NodeChoices;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;

/**
 * Lane A0 (appearance foundation): how the app looks for one person, and the box default.
 *
 * Six choices, each a closed list:
 *   theme     light, dark, device (follow the device)
 *   contrast  normal, high
 *   scheme    standard, blue-orange, magenta-teal, shades (the last three are safe for colour blindness)
 *   text      normal, large, largest
 *   clock     language, iso (how a date and a time are written)
 *   units     metric, imperial (how a weight and a distance are shown; they are kept in metric)
 *
 * A person's choices are kept with their other node choices (NodeChoices, key "display"), in the same
 * object that holds the theme of ThemeChoice. A field the person has not chosen is absent there.
 * The box default is kept on the one settings row (BoxChoices, key "appearance"). The owner sets it.
 *
 * The value that applies to one field: the person's choice, else the box default, else the built-in
 * default. A shared display with a guest, or locked, has no person: the box default applies.
 *
 * The screen class (touch, monitor, tv) is a fact of the device, not of the person. The browser keeps
 * it (resources/js/lib/deviceMode.js). The server never stores it.
 *
 * The page root carries data-theme (light or dark; absent for follow the device), data-contrast,
 * data-scheme and data-text. resources/views/app.blade.php writes them before the first paint.
 */
class Appearance
{
    public const FIELDS = [
        'theme' => ThemeChoice::OPTIONS,
        'contrast' => ['normal', 'high'],
        'scheme' => ['standard', 'blue-orange', 'magenta-teal', 'shades'],
        'text' => ['normal', 'large', 'largest'],
        'clock' => ['language', 'iso'],
        'units' => ['metric', 'imperial'],
    ];

    public const DEFAULTS = ['theme' => 'device', 'contrast' => 'normal', 'scheme' => 'standard', 'text' => 'normal', 'clock' => 'language', 'units' => 'metric'];

    /** The key of the node choice that holds how the app looks (shared with ThemeChoice). */
    private const CHOICE_KEY = 'display';

    /** The key of the box choice that holds the box default. */
    public const BOX_KEY = 'appearance';

    /**
     * The valid fields of a raw array. Unknown keys and values that are not in the list are dropped.
     *
     * @return array<string, string>
     */
    public static function clean(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }
        $out = [];
        foreach (self::FIELDS as $field => $options) {
            $value = $raw[$field] ?? null;
            if (is_string($value) && in_array($value, $options, true)) {
                $out[$field] = $value;
            }
        }

        return $out;
    }

    /**
     * The fields one person has chosen. Empty for a guest, or when the box has no choices table.
     *
     * @return array<string, string>
     */
    public static function personal(?string $userId): array
    {
        if ($userId === null || $userId === '') {
            return [];
        }
        try {
            return self::clean(app(NodeChoices::class)->one($userId, self::CHOICE_KEY));
        } catch (QueryException) {
            return [];
        }
    }

    /**
     * The box default the owner set. Empty when the owner has set nothing.
     *
     * @return array<string, string>
     */
    public static function box(): array
    {
        return self::clean(BoxChoices::get(self::BOX_KEY, []));
    }

    /**
     * The four values that apply: the person's choice over the box default over the built-in default.
     *
     * @return array<string, string>
     */
    public static function effective(?string $userId): array
    {
        return array_merge(self::DEFAULTS, self::box(), self::personal($userId));
    }

    /**
     * Saves fields for one person. A field given as null is removed: the box default applies again.
     * Other values kept under the same key (the theme of ThemeChoice included) stay as they are.
     *
     * @param  array<string, string|null>  $values
     */
    public static function savePersonal(string $userId, array $values): void
    {
        $choices = app(NodeChoices::class);
        $stored = $choices->one($userId, self::CHOICE_KEY) ?? [];
        foreach (self::writable($values) as $field => $value) {
            if ($value === null) {
                unset($stored[$field]);
            } else {
                $stored[$field] = $value;
            }
        }
        $choices->put($userId, self::CHOICE_KEY, $stored);
    }

    /**
     * Saves the box default. A field given as null is removed. Answers false on a box with no
     * settings row (setup makes it).
     *
     * @param  array<string, string|null>  $values
     */
    public static function saveBox(array $values): bool
    {
        $stored = self::box();
        foreach (self::writable($values) as $field => $value) {
            if ($value === null) {
                unset($stored[$field]);
            } else {
                $stored[$field] = $value;
            }
        }

        return BoxChoices::put(self::BOX_KEY, $stored === [] ? null : $stored);
    }

    /**
     * The "appearance" prop every page receives.
     *
     *   values    the four values that apply on this request
     *   chosen    the fields the person chose (a guest and a shared display without a person: none)
     *   box       the box default
     *   display   true on a shared display: the browser then keeps no look of its own
     *   person    true when a person is signed in on this request
     *
     * A shared display shows dark when nobody chose a theme: the machine behind a display often
     * reports a light system setting that nobody set.
     *
     * @return array{values: array<string, string>, chosen: array<string, string>, box: array<string, string>, display: bool, person: bool}
     */
    public static function shared(Request $request, ?string $userId): array
    {
        $display = DisplaySession::isKiosk($request);
        if (DisplaySession::mode($request) !== null) {
            $userId = null;
        }
        $chosen = self::personal($userId);
        $box = self::box();
        $values = array_merge(self::DEFAULTS, $box, $chosen);
        if ($display && $values['theme'] === ThemeChoice::DEVICE) {
            $values['theme'] = ThemeChoice::DARK;
        }

        $person = $userId !== null && $userId !== '';

        return ['values' => $values, 'chosen' => $chosen, 'box' => $box, 'display' => $display, 'person' => $person];
    }

    /**
     * The value of the shared "theme" prop: the theme that applies, or null when nothing was chosen
     * by the person or the box (a guest then follows the device, or the copy the browser keeps).
     */
    public static function sharedTheme(array $shared): ?string
    {
        $set = ($shared['person'] ?? false) || ($shared['display'] ?? false) || isset($shared['box']['theme']);

        return $set ? ($shared['values']['theme'] ?? null) : null;
    }

    /**
     * The root attributes for a shared "appearance" prop, written by the page template.
     * data-theme is absent for follow the device. The other three are always written.
     *
     * @return array<string, string>
     */
    public static function rootAttributes(mixed $shared): array
    {
        $values = array_merge(self::DEFAULTS, self::clean(is_array($shared) ? ($shared['values'] ?? []) : []));
        $out = [];
        if ($values['theme'] !== ThemeChoice::DEVICE) {
            $out['data-theme'] = $values['theme'];
        }
        $out['data-contrast'] = $values['contrast'];
        $out['data-scheme'] = $values['scheme'];
        $out['data-text'] = $values['text'];
        // The fields the person chose. The browser keeps its own copy for the others (resources/views/app.blade.php).
        $chosen = is_array($shared) ? array_keys(self::clean($shared['chosen'] ?? [])) : [];
        $out['data-appearance-chosen'] = implode(' ', $chosen);
        if (is_array($shared) && ($shared['display'] ?? false)) {
            $out['data-appearance-display'] = 'true';
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, string|null>
     */
    private static function writable(array $values): array
    {
        $out = [];
        foreach (self::FIELDS as $field => $options) {
            if (! array_key_exists($field, $values)) {
                continue;
            }
            $value = $values[$field];
            if ($value !== null && ! in_array($value, $options, true)) {
                throw new \InvalidArgumentException(__('Unknown :field: :value', ['field' => $field, 'value' => is_scalar($value) ? $value : gettype($value)]));
            }
            $out[$field] = $value;
        }

        return $out;
    }
}
