<?php

namespace App\Services\Sites\Blocks;

use App\Services\Sites\SiteContext;

/** Lane sites (W-0748): one picture of the site, with words for people who cannot see it and a caption. */
class PictureBlock extends BaseBlock
{
    public function kind(): string
    {
        return 'picture';
    }

    public function clean(array $input, SiteContext $ctx): array
    {
        return ['file' => $this->file($input, 'file', $ctx, true), 'alt' => $this->line($input, 'alt', 200), 'caption' => $this->line($input, 'caption', 200)];
    }

    public function present(array $data, SiteContext $ctx): ?array
    {
        $file = $data['file'] ?? null;
        if (! $ctx->hasFile($file)) {
            return null;
        }

        return ['url' => $ctx->fileUrl((string) $file), 'srcset' => $ctx->srcset((string) $file), 'alt' => (string) ($data['alt'] ?? ''), 'caption' => (string) ($data['caption'] ?? '')];
    }

    public function files(array $data): array
    {
        return is_string($data['file'] ?? null) ? [$data['file']] : [];
    }
}
