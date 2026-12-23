<?php

namespace App\Domain\Engine;

/**
 * Ruling console-casts-ballot (2026-12-23, W-0764): the command line of a box may cast a ballot in
 * a person's name, and the record says that the command line made it.
 *
 * This is one named exception to "a ballot takes no mark" (ConfirmedBy). The mark says which door
 * the ballot came through. It never says how a person confirmed it, and it is written on the
 * participation entry of the audit chain, the voter side. The ballot itself takes no mark.
 *
 * Only `engine:file` runs a filing inside commandLine(). A ballot cast on a page, on a card of the
 * assistant or in a guided flow keeps the plain participation entry.
 */
final class MadeBy
{
    public const KEY = '_made_by';

    public const COMMAND_LINE = 'command_line';

    private static bool $commandLine = false;

    /** Runs $do as a filing the command line makes. */
    public static function commandLine(callable $do): mixed
    {
        $before = self::$commandLine;
        self::$commandLine = true;
        try {
            return $do();
        } finally {
            self::$commandLine = $before;
        }
    }

    /**
     * What the engine adds to the record of this filing, accepted or refused.
     *
     * @return array{}|array{_made_by: string}
     */
    public static function mark(string $formId): array
    {
        return self::$commandLine && ConfirmedBy::isBallot($formId) ? [self::KEY => self::COMMAND_LINE] : [];
    }

    /** The mark of one stored record, for the page of the person it names. Null for no mark. */
    public static function of(mixed $mark): ?string
    {
        return $mark === self::COMMAND_LINE ? self::COMMAND_LINE : null;
    }
}
