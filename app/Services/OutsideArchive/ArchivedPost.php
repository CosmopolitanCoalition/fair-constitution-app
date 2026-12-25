<?php

namespace App\Services\OutsideArchive;

use Illuminate\Support\Carbon;

/**
 * W-1114. One post as a reader found it in an export, before it is saved.
 *
 * $basis is what makes the post the same post in a second export: its id on the platform, or its
 * date and text when the export names no id. Each entry of $media is ['path' => its place in the
 * export] or ['title' => the title its file is named after] or ['link' => its address], with an
 * optional 'description'. ['fetch' => address] is a file a connected account gives: the box fetches it.
 */
final class ArchivedPost
{
    /** @param  list<array{path?: string, title?: string, link?: string, fetch?: string, description?: string}>  $media */
    public function __construct(
        public readonly string $basis,
        public readonly ?Carbon $at,
        public readonly string $text = '',
        public readonly string $kind = 'post',
        public readonly array $media = [],
        public readonly ?string $outsideId = null,
        public readonly ?string $title = null,
        public readonly ?string $link = null,
        public readonly ?string $sharedLink = null,
        public readonly ?string $audience = null,
        public readonly ?string $place = null,
        public readonly bool $byOther = false,
        public readonly ?string $author = null,
        /** @var list<string> the basis of other items of the export that are part of this post */
        public readonly array $covers = [],
    ) {}

    /** True when there is nothing to keep: no text, no title, no file and no shared address. */
    public function isEmpty(): bool
    {
        return $this->text === '' && $this->media === [] && (string) $this->title === '' && (string) $this->sharedLink === '';
    }
}
