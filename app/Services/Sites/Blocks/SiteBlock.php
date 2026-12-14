<?php

namespace App\Services\Sites\Blocks;

use App\Services\Sites\SiteContext;

/**
 * Lane sites (W-0748): one kind of block on a site page.
 *
 * clean()   reads what the editor sent and returns the data to store. It refuses with
 *           SiteRefused and one plain sentence. Only the keys it returns are ever stored.
 * present() turns stored data into what the public page shows. It may read live public data
 *           (the owner's public posts, for example). It returns null to leave the block out.
 * files()   the site files the stored data names, so the published copy can list them.
 *
 * The page shows the data through the Blade partial resources/views/sites/blocks/<kind>.blade.php.
 * Every value there is printed with {{ }}, so no markup from an owner is ever output.
 */
interface SiteBlock
{
    public function kind(): string;

    /** @return array<string, mixed> */
    public function clean(array $input, SiteContext $ctx): array;

    /** @return array<string, mixed>|null */
    public function present(array $data, SiteContext $ctx): ?array;

    /** @return list<string> */
    public function files(array $data): array;
}
