<?php

namespace App\Services\Sites\Blocks;

use App\Services\Sites\SiteContext;
use App\Services\Sites\SiteRefused;
use App\Services\Sites\TextMarks;

/** Lane sites (W-0748): two columns side by side. Each column has a heading and text with the small set of marks. */
class ColumnsBlock extends BaseBlock
{
    public const SIDES = ['left', 'right'];

    private const MAX_TEXT = 3000;

    public function kind(): string
    {
        return 'columns';
    }

    public function clean(array $input, SiteContext $ctx): array
    {
        $out = [];
        $empty = true;
        foreach (self::SIDES as $side) {
            $in = is_array($input[$side] ?? null) ? $input[$side] : [];
            $source = TextMarks::plain(is_string($in['source'] ?? null) ? $in['source'] : '', self::MAX_TEXT);
            $heading = $this->line($in, 'heading', 160);
            $out[$side] = ['heading' => $heading, 'source' => $source, 'paras' => TextMarks::parse($source)];
            if ($heading !== '' || trim($source) !== '') {
                $empty = false;
            }
        }
        if ($empty) {
            throw new SiteRefused(__('Write something in at least one column.'));
        }

        return $out;
    }

    public function present(array $data, SiteContext $ctx): ?array
    {
        $out = [];
        foreach (self::SIDES as $side) {
            $col = is_array($data[$side] ?? null) ? $data[$side] : [];
            $out[$side] = ['heading' => (string) ($col['heading'] ?? ''), 'paras' => $ctx->runs((array) ($col['paras'] ?? []))];
        }

        return $out;
    }
}
