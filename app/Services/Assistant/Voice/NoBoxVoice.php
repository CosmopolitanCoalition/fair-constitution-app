<?php

namespace App\Services\Assistant\Voice;

/** W-0839: the box's speech service has no voice for this language (LanguageVoices). */
class NoBoxVoice extends \RuntimeException
{
    public function __construct(public readonly string $lang)
    {
        parent::__construct(__('This box has no voice for the language :lang.', ['lang' => $lang]));
    }

    /** The plain line for the person, in the language of the screens. */
    public function plain(): string
    {
        $name = (string) (config('locales.locales.'.$this->lang.'.endonym') ?: $this->lang);

        return __('This box has no voice for :language. The words stay on the screen, and your browser reads them aloud if it has a voice for :language.', ['language' => $name]);
    }
}
