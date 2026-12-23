<?php

namespace App\Services\Sites\Blocks;

use App\Services\Sites\SiteContext;
use App\Services\Sites\SiteRefused;
use App\Services\Sites\TextMarks;

/** Lane long-posts (W-0749): a quote of a few lines, with the name of who said or wrote it. */
class QuoteBlock extends BaseBlock
{
    private const MAX = 1000;

    private const MAX_LINES = 20;

    public function kind(): string
    {
        return 'quote';
    }

    public function clean(array $input, SiteContext $ctx): array
    {
        $text = TextMarks::plain(is_string($input['text'] ?? null) ? $input['text'] : '', self::MAX);
        $lines = $this->lines(mb_substr($text, 0, self::MAX));
        if ($lines === []) {
            throw new SiteRefused(__('Write the quote.'));
        }

        return ['text' => implode("\n", $lines), 'source' => $this->line($input, 'source', 160)];
    }

    public function present(array $data, SiteContext $ctx): ?array
    {
        $lines = $this->lines((string) ($data['text'] ?? ''));

        return $lines === [] ? null : ['lines' => $lines, 'source' => (string) ($data['source'] ?? '')];
    }

    /** @return list<string> the lines of the quote that hold text */
    private function lines(string $text): array
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $text)), fn ($l) => $l !== ''));

        return array_slice($lines, 0, self::MAX_LINES);
    }
}
