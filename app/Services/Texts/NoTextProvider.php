<?php

namespace App\Services\Texts;

/** The answer when no text message adapter is bound: nobody is ready and nothing is held. */
class NoTextProvider implements TextProvider
{
    public const NOT_SET_UP = 'Texts are not set up on this node.';

    public function ready(string $userId): bool
    {
        return false;
    }

    public function hold(string $userId, string $toNumber, string $toName, string $body): string
    {
        return self::NOT_SET_UP;
    }
}
