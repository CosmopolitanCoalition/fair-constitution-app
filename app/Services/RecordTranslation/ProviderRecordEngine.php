<?php

namespace App\Services\RecordTranslation;

use App\Services\Matrix\Translation\TranslationProvider;

/**
 * Lane record-translation (W-0705). The node's own translation engine: the TranslationProvider that
 * the server translation route uses. It translates one segment at a time.
 *
 * Public records are public, so the privacy rail of TranslationGate (no private room to a cloud
 * translator) has nothing to refuse here. The stub provider that only puts a language mark in
 * front of the text is not an engine; RecordEngines never wraps it.
 */
class ProviderRecordEngine implements RecordTranslationEngine
{
    public function __construct(private readonly TranslationProvider $provider) {}

    public function translate(array $segments, string $from, string $to): ?array
    {
        $out = [];
        foreach ($segments as $segment) {
            $text = $this->provider->translate((string) $segment, $to);
            if ($text === null) {
                return null;
            }
            $out[] = $text;
        }

        return $out;
    }

    public function name(): string
    {
        return 'own:'.mb_substr($this->provider->name(), 0, 70);
    }
}
