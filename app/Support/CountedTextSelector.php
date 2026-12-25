<?php

namespace App\Support;

use Illuminate\Translation\MessageSelector;

/**
 * The form of a counted server text, '{1} :count message|[2,*] :count messages'. A count that no sign names
 * (0) takes the form of the language, as in the framework. The framework keeps the blank after the sign in
 * that case, so the text began with a blank: " 0 messages". Here it does not.
 */
final class CountedTextSelector extends MessageSelector
{
    public function choose($line, $number, $locale)
    {
        $text = parent::choose($line, $number, $locale);

        return preg_match('/^[\{\[]/', $line) === 1 ? ltrim($text) : $text;
    }
}
