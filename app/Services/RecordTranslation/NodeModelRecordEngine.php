<?php

namespace App\Services\RecordTranslation;

/**
 * Lane record-translation (W-0705). The node's shared model connection, used to translate public
 * records only when the operator allowed it for this use on the record translation settings page.
 *
 * $llm is the model of NodeAssistant::model(): the address, the model name and the key that the
 * credential vault opened at the moment of use. The key is never stored here.
 */
class NodeModelRecordEngine implements RecordTranslationEngine
{
    /** @param  array{endpoint: string, model: string, key: string}  $llm */
    public function __construct(private readonly array $llm, private readonly RecordSegmentTranslator $translator) {}

    public function translate(array $segments, string $from, string $to): ?array
    {
        return $this->translator->translate(array_values($segments), $from, $to, [], $this->llm);
    }

    public function name(): string
    {
        return 'node_model:'.mb_substr((string) $this->llm['model'], 0, 60);
    }
}
