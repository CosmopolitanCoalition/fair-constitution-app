<?php

namespace App\Services\Sites;

/**
 * Lane sites (W-0748): what a block may know while it is cleaned or shown.
 *
 * In the editor the files are the files of the site. On a public page the files are the files
 * the published copy names, and nothing else. $base is the path every link of the site starts
 * with: /site/<name> on the node's own address, empty on the owner's own host name.
 */
final class SiteContext
{
    /**
     * @param  list<string>  $pageSlugs  the pages of the site
     * @param  list<string>  $fileIds  the files a block may show
     * @param  list<array{id: string, name: string}>  $media  the media list of the site
     */
    public function __construct(
        public readonly string $siteId,
        public readonly string $ownerType,
        public readonly string $ownerId,
        public readonly string $base = '',
        public readonly array $pageSlugs = [],
        public readonly array $fileIds = [],
        public readonly array $media = [],
        public readonly string $front = '',
        /** Wave V: true in the editor's preview. A block for members shows there. */
        public readonly bool $preview = false,
    ) {}

    /**
     * W-1102: the pictures that have smaller copies: file id => "<width>:<width of a copy>,<width of a copy>".
     *
     * @var array<string, string>
     */
    public array $sizes = [];

    /**
     * W-1102: the list of the copies of a picture for the srcset of its img tag, the picture itself
     * last. Empty for a picture with no copy. The browser of the visitor takes the one that fits.
     */
    public function srcset(string $id): string
    {
        $entry = $this->sizes[$id] ?? '';
        [$width, $widths] = array_pad(explode(':', $entry, 2), 2, '');
        $copies = SitePictureSizes::parse($widths);
        if ($copies === [] || ! ctype_digit($width)) {
            return '';
        }
        $parts = array_map(fn (int $w) => $this->fileUrl($id).'?w='.$w.' '.$w.'w', $copies);
        $parts[] = $this->fileUrl($id).' '.$width.'w';

        return implode(', ', $parts);
    }

    public function hasFile(mixed $id): bool
    {
        return is_string($id) && in_array($id, $this->fileIds, true);
    }

    public function fileUrl(string $id): string
    {
        return $this->base.'/files/'.$id;
    }

    /**
     * W-0750: a page of the node itself (a pay page), seen from the site. On the owner's own host
     * name the link names the node's address; on the node's address it stays as it is.
     */
    public function nodeUrl(string $path): string
    {
        return $this->base === '' ? rtrim((string) config('app.url'), '/').$path : $path;
    }

    /** The address of a page of the site. The front page is the site's own address. */
    public function pageUrl(string $slug): string
    {
        if ($slug === $this->front) {
            return $this->base === '' ? '/' : $this->base;
        }

        return $this->base.'/'.$slug;
    }

    /** A stored link as an address a visitor follows, or null when it names a page the site does not have. */
    public function href(string $href): ?string
    {
        if (str_starts_with($href, 'page:')) {
            $slug = substr($href, 5);

            return in_array($slug, $this->pageSlugs, true) ? $this->pageUrl($slug) : null;
        }

        return SafeLink::clean($href);
    }

    /**
     * Runs with each page link turned into an address. A run whose link is gone keeps its words.
     *
     * @param  list<list<array<string, mixed>>>  $paras
     * @return list<list<array<string, mixed>>>
     */
    public function runs(array $paras): array
    {
        $out = [];
        foreach ($paras as $para) {
            if (! is_array($para)) {
                continue;
            }
            $runs = [];
            foreach ($para as $run) {
                if (! is_array($run)) {
                    continue;
                }
                if (! empty($run['br'])) {
                    $runs[] = ['br' => true];

                    continue;
                }
                $r = ['t' => (string) ($run['t'] ?? ''), 'b' => ! empty($run['b']), 'i' => ! empty($run['i'])];
                if (isset($run['href']) && is_string($run['href'])) {
                    $href = $this->href($run['href']);
                    if ($href !== null) {
                        $r['href'] = $href;
                        $r['external'] = SafeLink::external($href);
                    }
                }
                $runs[] = $r;
            }
            $out[] = $runs;
        }

        return $out;
    }
}
