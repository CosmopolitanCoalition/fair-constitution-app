<?php

namespace App\Services\Sites;

use App\Services\Sites\Blocks\ButtonBlock;
use App\Services\Sites\Blocks\ColumnsBlock;
use App\Services\Sites\Blocks\ContactBlock;
use App\Services\Sites\Blocks\DividerBlock;
use App\Services\Sites\Blocks\HeadingBlock;
use App\Services\Sites\Blocks\MediaBlock;
use App\Services\Sites\Blocks\PictureBlock;
use App\Services\Sites\Blocks\PicturesBlock;
use App\Services\Sites\Blocks\PostsBlock;
use App\Services\Sites\Blocks\ProfileBlock;
use App\Services\Sites\Blocks\SiteBlock;
use App\Services\Sites\Blocks\TextBlock;
use Illuminate\Support\Str;

/**
 * Lane sites (W-0748): the block registry. A page of a site is an ordered list of blocks, and
 * each block is one of the kinds listed here.
 *
 * HOW A LANE ADDS A BLOCK KIND:
 *   1. Write a class in app/Services/Sites/Blocks that implements SiteBlock (extend BaseBlock).
 *   2. Add one row to KINDS below, at the end, after a comment that names the lane.
 *   3. Write resources/views/sites/blocks/<kind>.blade.php. Print every value with {{ }}.
 *   4. Add the editor form: one entry in resources/js/Components/Sites/blockKinds.js and one
 *      section in resources/js/Components/Sites/BlockForm.vue, with keys in c_personal.json.
 * A stored block of a kind this list does not hold is left out of the page.
 */
class SiteBlocks
{
    /** kind => class */
    public const KINDS = [
        'heading' => HeadingBlock::class,
        'text' => TextBlock::class,
        'picture' => PictureBlock::class,
        'pictures' => PicturesBlock::class,
        'button' => ButtonBlock::class,
        'columns' => ColumnsBlock::class,
        'posts' => PostsBlock::class,
        'media' => MediaBlock::class,
        'profile' => ProfileBlock::class,
        'contact' => ContactBlock::class,
        'divider' => DividerBlock::class,
        // Lane long-posts (W-0749): a quote for articles and pages, and the blog of the owner's public articles.
        'quote' => \App\Services\Sites\Blocks\QuoteBlock::class,
        'blog' => \App\Services\Sites\Blocks\BlogBlock::class,
        // Wave V, lane 10: the calendar of the owner (W-1048), a form (W-1049), the video library by subject (W-1051).
        'events' => \App\Services\Sites\Blocks\EventsBlock::class,
        'form' => \App\Services\Sites\Blocks\FormBlock::class,
        'videos' => \App\Services\Sites\Blocks\VideosBlock::class,
        // Wave O, lane money: the pay buttons and the public payment handles of the owner (W-0750).
        'support' => \App\Services\Sites\Blocks\SupportBlock::class,
        // A donation with a goal bar and a chart of the gifts (W-1046).
        'donate' => \App\Services\Sites\Blocks\DonateBlock::class,
        // Wave O, lane sites (W-1050): the public counts of the toolkit requests by place.
        'toolkitmap' => \App\Services\Sites\Blocks\ToolkitMapBlock::class,
        // Lane follower-counts: the numbers of followers of the accounts the owner lets a site show.
        'followers' => \App\Services\Sites\Blocks\FollowersBlock::class,
    ];

    /** The most blocks one page holds. */
    public const MAX_BLOCKS = 60;

    /** @return list<string> */
    public function kinds(): array
    {
        return array_keys(self::KINDS);
    }

    public function get(string $kind): ?SiteBlock
    {
        $class = self::KINDS[$kind] ?? null;

        return $class === null ? null : app($class);
    }

    /**
     * Cleans the blocks of one page, in order. Each block keeps its id, or gets a new one.
     *
     * @return list<array{id: string, kind: string, data: array<string, mixed>}>
     */
    public function cleanList(mixed $blocks, SiteContext $ctx): array
    {
        if ($blocks === null) {
            return [];
        }
        if (! is_array($blocks)) {
            throw new SiteRefused(__('The blocks of the page could not be read.'));
        }
        if (count($blocks) > self::MAX_BLOCKS) {
            throw new SiteRefused(trans_choice('{1} A page holds up to :max_blocks block.|[2,*] A page holds up to :max_blocks blocks.', self::MAX_BLOCKS, ['max_blocks' => self::MAX_BLOCKS]));
        }
        $out = [];
        foreach (array_values($blocks) as $i => $b) {
            $kind = is_array($b) && is_string($b['kind'] ?? null) ? $b['kind'] : '';
            $block = $this->get($kind);
            if ($block === null) {
                throw new SiteRefused(__('Block :count is of a kind this box does not have.', ['count' => $i + 1]));
            }
            try {
                $data = $block->clean(is_array($b['data'] ?? null) ? $b['data'] : [], $ctx);
            } catch (SiteRefused $e) {
                throw new SiteRefused(__('Block :count: :message', ['count' => $i + 1, 'message' => $e->getMessage()]));
            }
            $id = is_string($b['id'] ?? null) && Str::isUuid($b['id']) ? strtolower($b['id']) : (string) Str::uuid();
            $out[] = ['id' => $id, 'kind' => $kind, 'data' => $data];
        }

        return $out;
    }

    /**
     * What the page shows for each stored block. Blocks of an unknown kind and blocks with nothing
     * to show are left out.
     *
     * @return list<array{kind: string, data: array<string, mixed>}>
     */
    public function presentList(mixed $blocks, SiteContext $ctx): array
    {
        $out = [];
        foreach (is_array($blocks) ? $blocks : [] as $b) {
            $kind = is_array($b) && is_string($b['kind'] ?? null) ? $b['kind'] : '';
            $block = $this->get($kind);
            if ($block === null) {
                continue;
            }
            $data = $block->present(is_array($b['data'] ?? null) ? $b['data'] : [], $ctx);
            if ($data !== null) {
                // Wave V: the id of the stored block, for a block that takes an answer (a form).
                $out[] = ['kind' => $kind, 'data' => $data + ['_block' => is_string($b['id'] ?? null) ? $b['id'] : '']];
            }
        }

        return $out;
    }

    /**
     * The site files the stored blocks name.
     *
     * @return list<string>
     */
    public function filesOf(mixed $blocks): array
    {
        $out = [];
        foreach (is_array($blocks) ? $blocks : [] as $b) {
            $block = is_array($b) && is_string($b['kind'] ?? null) ? $this->get($b['kind']) : null;
            if ($block !== null) {
                foreach ($block->files(is_array($b['data'] ?? null) ? $b['data'] : []) as $id) {
                    $out[] = (string) $id;
                }
            }
        }

        return array_values(array_unique($out));
    }
}
