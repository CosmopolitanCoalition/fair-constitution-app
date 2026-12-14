<?php

namespace App\Services\Notifier;

/**
 * Lane notifier (W-0736): may a P1 signal take the whole screen of this person?
 *
 * The assistant modes lane owns the rule. When its class is on this node, its mayTakeScreen()
 * answers. Until then this local check of the same name answers: the screen is taken unless the
 * person is dictating or in a live call, so a P1 then shows as a banner.
 */
class ScreenTake
{
    /** The classes of the modes lane that may hold the rule, first match wins. */
    private const MODE_CLASSES = [
        'App\\Services\\Assistant\\AssistantModes',
        'App\\Services\\Assistant\\Modes\\AssistantModes',
        'App\\Services\\Display\\ScreenModes',
    ];

    public function __construct(private readonly NotifierBusy $busy) {}

    public function mayTakeScreen(string $userId): bool
    {
        foreach (self::MODE_CLASSES as $class) {
            if (class_exists($class) && method_exists($class, 'mayTakeScreen')) {
                try {
                    return (bool) app($class)->mayTakeScreen($userId);
                } catch (\Throwable) {
                    // A rule of another shape: the local check below answers.
                    break;
                }
            }
        }

        return $this->busy->busy($userId) === null;
    }
}
