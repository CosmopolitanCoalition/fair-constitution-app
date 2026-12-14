<?php

namespace App\Services\RecordTranslation;

/**
 * Lane record-translation (W-0705). One engine that translates segments of public records.
 *
 * translate() gets a list of segments in one source language and returns one translated string
 * for each segment, in the same order, or null when the engine could not translate the batch.
 * The sweep refuses an answer that has a different number of strings.
 */
interface RecordTranslationEngine
{
    /**
     * @param  list<string>  $segments
     * @return list<string>|null
     */
    public function translate(array $segments, string $from, string $to): ?array;

    /** A short name of the engine. It is stored on each translated segment. */
    public function name(): string;
}
