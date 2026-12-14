<?php

namespace App\Services\Assistant\Voice;

/** W-0551 - speech to text for the accuracy measure. The node uses WyomingSpeech; a test binds a fake. */
interface Transcriber
{
    /** Turns raw little-endian samples into text. Throws when the service does not answer. */
    public function transcribe(string $pcm, int $rate, int $width, int $channels): string;

    /** A short name of the service, kept with each measurement. */
    public function name(): string;
}
