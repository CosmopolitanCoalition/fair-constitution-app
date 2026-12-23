<?php

namespace App\Services\Sites\Blocks;

use App\Services\Sites\SafeLink;
use App\Services\Sites\SiteContext;
use App\Services\Sites\SiteRefused;

/** Lane sites (W-0748): a button that opens a link: a web address, an email address or a page of the site. */
class ButtonBlock extends BaseBlock
{
    public function kind(): string
    {
        return 'button';
    }

    public function clean(array $input, SiteContext $ctx): array
    {
        $label = $this->line($input, 'label', 60, __('Write the words on the button.'));
        $href = SafeLink::clean(is_string($input['href'] ?? null) ? $input['href'] : '');
        if ($href === null) {
            throw new SiteRefused(__('A link must start with https://, http:// or mailto:, or name a page of this site.'));
        }

        return ['label' => $label, 'href' => $href];
    }

    public function present(array $data, SiteContext $ctx): ?array
    {
        $href = $ctx->href((string) ($data['href'] ?? ''));
        $label = (string) ($data['label'] ?? '');

        return $href === null || $label === '' ? null : ['label' => $label, 'href' => $href, 'external' => SafeLink::external($href)];
    }
}
