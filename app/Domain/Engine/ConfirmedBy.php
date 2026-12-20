<?php

namespace App\Domain\Engine;

/**
 * Rulings flow-voice-only-acts and voice-mark-public (2026-12-19): how the person confirmed the
 * filing in hand. This is the level of authentication used at the time of the record.
 *
 * This class is the one owner of the value. It holds the write side and the read side.
 *
 * THE WRITE. The engine writes `_confirmed_by` into the record of an act, accepted or refused:
 *   - `voice`       a spoken yes after a read-back. The caller that took the yes runs the filing inside voice().
 *   - `voice_print` a spoken yes whose voice was matched to the person. The caller uses by().
 *   - `biometric`   another biometric (a thumbprint, an eye scan). The caller uses by().
 *   - `screen`      an approval on a screen. It is the level of a filing that a signed-in person
 *                   makes in a web request with no other level set.
 * A filing that a command or a job makes for a person has no known level. The engine writes no
 * mark for it, and the read gives `unknown`.
 *
 * A BALLOT TAKES NO MARK. The engine writes nothing for the forms of BALLOT_FORMS. The read
 * gives null for them, also when a record holds a mark. How a ballot was confirmed is never kept
 * with the ballot and never shown beside a voter.
 *
 * THE READ. of() gives the level of one record. A record made before this change has no mark.
 * It reads as `unknown`. No record is rewritten.
 */
final class ConfirmedBy
{
    public const KEY = '_confirmed_by';

    public const SCREEN = 'screen';

    public const VOICE = 'voice';

    public const VOICE_PRINT = 'voice_print';

    public const BIOMETRIC = 'biometric';

    public const UNKNOWN = 'unknown';

    /** Every value a page can show. */
    public const LEVELS = [self::SCREEN, self::VOICE, self::VOICE_PRINT, self::BIOMETRIC, self::UNKNOWN];

    /** The secret ballots: the ranked ballot and the referendum ballot. Their records take no mark. */
    public const BALLOT_FORMS = ['F-IND-007', 'F-IND-008'];

    private static ?string $how = null;

    /** Runs $do as a filing the person confirmed by a spoken yes. */
    public static function voice(callable $do): mixed
    {
        return self::by(self::VOICE, $do);
    }

    /** Runs $do as a filing the person confirmed at this level. An unknown level name sets no level. */
    public static function by(string $level, callable $do): mixed
    {
        $before = self::$how;
        self::$how = in_array($level, [self::SCREEN, self::VOICE, self::VOICE_PRINT, self::BIOMETRIC], true) ? $level : $before;
        try {
            return $do();
        } finally {
            self::$how = $before;
        }
    }

    /** The level set by voice() or by(), else null. */
    public static function current(): ?string
    {
        return self::$how;
    }

    /**
     * The mark the engine writes for a filing of this form, or null for no mark.
     * $byPerson is false for a system filing. $onScreen is true in a web request.
     */
    public static function forFiling(string $formId, bool $byPerson, bool $onScreen): ?string
    {
        if (! $byPerson || self::isBallot($formId)) {
            return null;
        }

        return self::$how ?? ($onScreen ? self::SCREEN : null);
    }

    /** True for a record of a secret ballot. */
    public static function isBallot(?string $ref): bool
    {
        return $ref !== null && in_array($ref, self::BALLOT_FORMS, true);
    }

    /**
     * The level of one record, for a page.
     *
     * $mark is the stored `_confirmed_by` value of the record, or null. $ref is the form of the
     * record. $byPerson is true when the record names a person as its actor.
     *
     * Null: nothing is shown (a ballot, or a record of the system).
     * Else one of LEVELS. A record with no mark, or with a mark this code does not know, is `unknown`.
     */
    public static function of(mixed $mark, ?string $ref, bool $byPerson): ?string
    {
        if (! $byPerson || self::isBallot($ref)) {
            return null;
        }

        return is_string($mark) && in_array($mark, self::LEVELS, true) ? $mark : self::UNKNOWN;
    }
}
