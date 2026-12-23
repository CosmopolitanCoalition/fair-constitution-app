<?php

namespace App\Services\Sites\Blocks;

use App\Services\Payments\PaymentSupport;
use App\Services\Sites\SiteContext;

/**
 * W-0750: the support block. It shows the pay buttons the owner of the site lists and the payment
 * handles the owner shows to everyone, read at each visit. A pay button opens the pay page of this
 * node, which sends the payer to the provider's own page. No money passes through the node.
 */
class SupportBlock extends BaseBlock
{
    public function kind(): string
    {
        return 'support';
    }

    public function clean(array $input, SiteContext $ctx): array
    {
        return ['title' => $this->line($input, 'title', 120), 'text' => $this->line($input, 'text', 300)];
    }

    public function present(array $data, SiteContext $ctx): ?array
    {
        // The page is the same for every visitor, so only what everyone may see is read.
        $support = app(PaymentSupport::class)->support(null, $ctx->ownerType, $ctx->ownerId);
        if ($support['handles'] === [] && $support['buttons'] === [] && ! $ctx->preview) {
            return null;
        }

        return [
            'title' => (string) ($data['title'] ?? ''), 'text' => (string) ($data['text'] ?? ''), 'handles' => $support['handles'],
            'buttons' => array_map(fn (array $b) => ['url' => $ctx->nodeUrl((string) $b['pay_url'])] + $b, $support['buttons']),
        ];
    }
}
