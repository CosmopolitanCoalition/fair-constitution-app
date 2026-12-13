<?php

namespace App\Services\Texts;

/**
 * The one door between the spoken text command and a text message service.
 *
 * A provider adapter implements this and is bound in the container under this name.
 * With no adapter bound, NoTextProvider answers and the spoken command says that texts
 * are not set up. An adapter never sends on a spoken word alone: it holds the text for
 * the person's own button press.
 */
interface TextProvider
{
    /** True when this person can send texts through this node. */
    public function ready(string $userId): bool;

    /**
     * Holds one dictated text for the person's own button press. Nothing is sent here.
     * Returns the words to say back.
     */
    public function hold(string $userId, string $toNumber, string $toName, string $body): string;
}
