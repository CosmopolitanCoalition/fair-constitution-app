<?php

namespace App\Support;

use App\Services\Node\NodeChoices;
use Illuminate\Database\QueryException;

/**
 * W-0583 - one person's choice of theme: light, dark, or follow the device.
 *
 * The choice is kept with the person's other node choices (NodeChoices, key "display"),
 * so it follows the person to every device they sign in on. A guest has no choice and
 * follows the device.
 *
 * The page root carries data-theme="light" or data-theme="dark" for a chosen theme and
 * carries no data-theme for "follow the device". The style sheets read that attribute.
 */
class ThemeChoice
{
    public const LIGHT = 'light';

    public const DARK = 'dark';

    public const DEVICE = 'device';

    public const OPTIONS = [self::LIGHT, self::DARK, self::DEVICE];

    /** The one page that sets the theme (Settings/ThemeChoice on the security page). Other pages link here. */
    public const PAGE = '/connections/security#lth-title';

    /** The key of the node choice that holds how the app looks. */
    private const CHOICE_KEY = 'display';

    /**
     * The saved choice of a person. "device" when nothing is saved, when the saved value is
     * not one of the three options, or when the box has no choices table yet.
     */
    public static function for(?string $userId): string
    {
        if ($userId === null || $userId === '') {
            return self::DEVICE;
        }
        try {
            $saved = app(NodeChoices::class)->one($userId, self::CHOICE_KEY)['theme'] ?? null;
        } catch (QueryException) {
            return self::DEVICE;
        }

        return in_array($saved, self::OPTIONS, true) ? $saved : self::DEVICE;
    }

    /** Saves the choice. Other values kept under the same key stay as they are. */
    public static function save(string $userId, string $choice): void
    {
        if (! in_array($choice, self::OPTIONS, true)) {
            throw new \InvalidArgumentException(__('Unknown theme: :choice', ['choice' => $choice]));
        }
        $choices = app(NodeChoices::class);
        $value = $choices->one($userId, self::CHOICE_KEY) ?? [];
        $value['theme'] = $choice;
        $choices->put($userId, self::CHOICE_KEY, $value);
    }

    /**
     * The value every page receives as the "theme" prop: the person's choice, or null for a guest.
     */
    public static function shared(?string $userId): ?string
    {
        return $userId === null || $userId === '' ? null : self::for($userId);
    }

    /**
     * The value of data-theme on the page root for a shared "theme" prop:
     * "light", "dark", or null when the page follows the device.
     */
    public static function stamp(mixed $shared): ?string
    {
        return $shared === self::LIGHT || $shared === self::DARK ? $shared : null;
    }
}
