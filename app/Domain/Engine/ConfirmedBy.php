<?php

namespace App\Domain\Engine;

/**
 * Ruling flow-voice-only-acts (2026-12-19): how the person confirmed the filing in hand.
 *
 * A filing confirmed by a spoken yes goes through the same engine path as a filing confirmed on a
 * screen. The one difference is a mark on its record: `_confirmed_by: voice`. The caller that took
 * the spoken yes runs the filing inside voice(). The engine reads current() and writes the mark
 * into the record of the act, accepted or refused. Outside voice() no mark is written, so a filing
 * from a screen has the record it always had.
 */
final class ConfirmedBy
{
    public const VOICE = 'voice';

    private static ?string $how = null;

    /** Runs $do as a filing the person confirmed by a spoken yes. */
    public static function voice(callable $do): mixed
    {
        $before = self::$how;
        self::$how = self::VOICE;
        try {
            return $do();
        } finally {
            self::$how = $before;
        }
    }

    /** 'voice' inside voice(), else null. */
    public static function current(): ?string
    {
        return self::$how;
    }
}
