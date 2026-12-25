<?php

namespace App\Services\Sites\Blocks;

use App\Services\Sites\SiteContext;
use App\Services\Sites\SiteRefused;

/** Lane sites (W-0748): a set of up to twelve pictures of the site, shown side by side. */
class PicturesBlock extends BaseBlock
{
    public const MAX = 12;

    public function kind(): string
    {
        return 'pictures';
    }

    public function clean(array $input, SiteContext $ctx): array
    {
        $items = is_array($input['items'] ?? null) ? array_values($input['items']) : [];
        if (count($items) > self::MAX) {
            throw new SiteRefused(trans_choice('{1} A picture set holds up to :max picture.|[2,*] A picture set holds up to :max pictures.', self::MAX, ['max' => self::MAX]));
        }
        $out = [];
        foreach ($items as $item) {
            if (is_array($item)) {
                $out[] = ['file' => $this->file($item, 'file', $ctx, true), 'alt' => $this->line($item, 'alt', 200)];
            }
        }
        if ($out === []) {
            throw new SiteRefused(__('Choose at least one picture.'));
        }

        return ['items' => $out];
    }

    public function present(array $data, SiteContext $ctx): ?array
    {
        $out = [];
        foreach ((array) ($data['items'] ?? []) as $item) {
            if (is_array($item) && $ctx->hasFile($item['file'] ?? null)) {
                $out[] = ['url' => $ctx->fileUrl((string) $item['file']), 'srcset' => $ctx->srcset((string) $item['file']), 'alt' => (string) ($item['alt'] ?? '')];
            }
        }

        return $out === [] ? null : ['items' => $out];
    }

    public function files(array $data): array
    {
        $out = [];
        foreach ((array) ($data['items'] ?? []) as $item) {
            if (is_array($item) && is_string($item['file'] ?? null)) {
                $out[] = $item['file'];
            }
        }

        return $out;
    }
}
