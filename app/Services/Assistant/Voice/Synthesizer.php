<?php

namespace App\Services\Assistant\Voice;

/** W-0551 - text to speech that makes the synthetic test phrases. The node uses WyomingSpeech; a test binds a fake. */
interface Synthesizer
{
    /**
     * Says the text. Throws when the service does not answer.
     *
     * @return array{pcm: string, rate: int, width: int, channels: int}
     */
    public function synthesize(string $text): array;
}
