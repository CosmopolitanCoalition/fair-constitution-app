<?php

namespace App\Services\Sites\Blocks;

use App\Services\Sites\SiteRefused;
use App\Services\Sites\TextMarks;
use Illuminate\Support\Str;

/**
 * Lane sites (W-0748): helpers the block kinds share.
 */
abstract class BaseBlock implements SiteBlock
{
    public function files(array $data): array
    {
        return [];
    }

    /** One line of plain text, at most $max characters. Line breaks become spaces. */
    protected function line(array $input, string $key, int $max, ?string $missing = null): string
    {
        $value = $input[$key] ?? '';
        $text = is_scalar($value) ? (string) $value : '';
        $text = trim((string) preg_replace('/\s+/u', ' ', TextMarks::plain($text, $max * 2)));
        $text = mb_substr($text, 0, $max);
        if ($text === '' && $missing !== null) {
            throw new SiteRefused($missing);
        }

        return $text;
    }

    /** A site file id the context knows, or null. */
    protected function file(array $input, string $key, \App\Services\Sites\SiteContext $ctx, bool $required = false): ?string
    {
        $value = $input[$key] ?? null;
        $id = is_string($value) && Str::isUuid($value) ? strtolower($value) : null;
        if ($id !== null && ! $ctx->hasFile($id)) {
            throw new SiteRefused(__('That picture is not on this site. Add it to the site first.'));
        }
        if ($id === null && $required) {
            throw new SiteRefused(__('Choose a picture.'));
        }

        return $id;
    }

    /** A whole number between $min and $max. */
    protected function number(array $input, string $key, int $min, int $max, int $default): int
    {
        $value = $input[$key] ?? null;
        $n = is_numeric($value) ? (int) $value : $default;

        return max($min, min($max, $n));
    }
}
