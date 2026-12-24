<?php

namespace App\Services\Sites\Import;

use App\Services\Sites\SafeLink;
use App\Services\Sites\TextMarks;

/**
 * W-1034: the words and pictures of a WordPress page, as blocks of a node site.
 *
 * The HTML is read with the DOM parser of PHP, with no network and no entities. Nothing of the
 * HTML is kept as markup: a heading becomes a heading block, a paragraph or a list becomes text
 * with the marks of TextMarks (**bold**, *slanted*, [words](link)), a picture becomes a picture
 * block of a file of the site, a gallery becomes a picture set, a quote becomes a quote block and
 * a rule becomes a divider. Everything else (a video, a form, a table, a script, an embed) is
 * not mapped: it is named in the list "not mapped", and the page keeps the rest.
 *
 * $picture names the file of the site for a picture address, or null when the media folder does
 * not hold it. $link turns an address of the old site into a link of the new site (page:<name>),
 * or answers the address unchanged.
 */
final class HtmlToBlocks
{
    /** Tags that hold nothing a visitor reads. */
    private const SKIP = ['script', 'style', 'noscript', 'template', 'head', 'meta', 'link', 'svg'];

    /** Tags the node has no block for. Each is named in "not mapped". */
    private const UNMAPPED = [
        'iframe' => 'an embedded page', 'video' => 'a video', 'audio' => 'a sound', 'embed' => 'an embed', 'object' => 'an embed',
        'form' => 'a form', 'table' => 'a table', 'canvas' => 'a drawing', 'select' => 'a form field', 'input' => 'a form field',
        'button' => 'a form button', 'textarea' => 'a form field',
    ];

    /** @var list<array{kind: string, data: array<string, mixed>}> */
    private array $blocks = [];

    /** @var list<string> */
    private array $notMapped = [];

    /** @var list<string> text paragraphs waiting to become one text block */
    private array $paras = [];

    /** @var \Closure(string): ?string */
    private \Closure $picture;

    /** @var \Closure(string): string */
    private \Closure $link;

    /**
     * @param  callable(string): ?string  $picture
     * @param  callable(string): string  $link
     * @return array{blocks: list<array{kind: string, data: array<string, mixed>}>, not_mapped: list<string>}
     */
    public function convert(string $html, callable $picture, callable $link): array
    {
        $this->blocks = [];
        $this->notMapped = [];
        $this->paras = [];
        $this->picture = \Closure::fromCallable($picture);
        $this->link = \Closure::fromCallable($link);

        // Gutenberg keeps its block marks as comments. A comment is never read.
        $html = (string) preg_replace('/<!--.*?-->/s', '', $html);
        if (trim($html) === '') {
            return ['blocks' => [], 'not_mapped' => []];
        }
        // WordPress keeps paragraphs as blank lines when the classic editor wrote the page.
        if (stripos($html, '<p') === false && preg_match('/\n\s*\n/', $html) === 1) {
            $html = '<p>'.preg_replace('/\n\s*\n/', '</p><p>', trim($html)).'</p>';
        }
        // Shortcodes of plugins ([gallery], [contact-form-7], ...) are not read.
        if (preg_match_all('/\[([a-z][a-z0-9_-]{1,40})(?:\s[^\]]*)?\]/i', $html, $m) > 0) {
            foreach (array_unique($m[1]) as $code) {
                $this->notMapped[] = 'shortcode ['.strtolower($code).']';
            }
            $html = (string) preg_replace('/\[\/?[a-z][a-z0-9_-]{1,40}(?:\s[^\]]*)?\]/i', '', $html);
        }

        $doc = new \DOMDocument;
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><body>'.$html.'</body>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $body = $doc->getElementsByTagName('body')->item(0);
        if ($body !== null) {
            $this->walk($body);
        }
        $this->flush();

        return ['blocks' => $this->blocks, 'not_mapped' => array_values(array_unique($this->notMapped))];
    }

    private function walk(\DOMNode $parent): void
    {
        $inline = '';
        foreach ($parent->childNodes as $node) {
            if ($node instanceof \DOMText) {
                $inline .= $node->textContent;

                continue;
            }
            if (! $node instanceof \DOMElement) {
                continue;
            }
            $tag = strtolower($node->tagName);
            if (in_array($tag, ['a', 'strong', 'b', 'em', 'i', 'span', 'br', 'u', 'small', 'sup', 'sub', 'mark', 'code', 'abbr', 'cite', 'time', 'font'], true) && ! $this->holdsPicture($node)) {
                $inline .= $this->marks($node);

                continue;
            }
            $this->para($inline);
            $inline = '';
            $this->element($node, $tag);
        }
        $this->para($inline);
    }

    private function element(\DOMElement $node, string $tag): void
    {
        if (in_array($tag, self::SKIP, true)) {
            return;
        }
        if (isset(self::UNMAPPED[$tag])) {
            $this->notMapped[] = \App\Support\Words::word(self::UNMAPPED[$tag]);

            return;
        }
        if (preg_match('/^h([1-6])$/', $tag, $m) === 1) {
            $text = $this->plain($node->textContent);
            if ($text !== '') {
                $this->flush();
                $this->blocks[] = ['kind' => 'heading', 'data' => ['text' => mb_substr($text, 0, 160), 'level' => (int) $m[1] <= 2 ? 2 : 3]];
            }

            return;
        }
        if ($tag === 'p') {
            if ($this->holdsPicture($node)) {
                $this->walk($node);

                return;
            }
            $this->para($this->marks($node));

            return;
        }
        if ($tag === 'ul' || $tag === 'ol') {
            $lines = [];
            $n = 0;
            foreach ($node->childNodes as $li) {
                if ($li instanceof \DOMElement && strtolower($li->tagName) === 'li') {
                    $n++;
                    $text = trim($this->marks($li));
                    if ($text !== '') {
                        $lines[] = ($tag === 'ol' ? $n.'. ' : '- ').preg_replace('/\s*\n\s*/', ' ', $text);
                    }
                }
            }
            $this->para(implode("\n", $lines));

            return;
        }
        if ($tag === 'hr') {
            $this->flush();
            $this->blocks[] = ['kind' => 'divider', 'data' => []];

            return;
        }
        if ($tag === 'blockquote') {
            $cite = '';
            foreach ($node->getElementsByTagName('cite') as $c) {
                $cite = $this->plain($c->textContent);
                $c->parentNode?->removeChild($c);
                break;
            }
            $text = trim((string) preg_replace("/[ \t]+/", ' ', $node->textContent));
            if ($text !== '') {
                $this->flush();
                $this->blocks[] = ['kind' => 'quote', 'data' => ['text' => mb_substr($text, 0, 1000), 'source' => mb_substr($cite, 0, 160)]];
            }

            return;
        }
        if ($tag === 'img') {
            $this->pictures([$node], '');

            return;
        }
        if ($tag === 'figure' || $this->isGallery($node)) {
            $imgs = iterator_to_array($node->getElementsByTagName('img'));
            if ($imgs !== []) {
                $caption = '';
                foreach ($node->getElementsByTagName('figcaption') as $fc) {
                    $caption = $this->plain($fc->textContent);
                }
                $this->pictures($imgs, count($imgs) === 1 ? $caption : '');

                return;
            }
        }
        // A container: its children are read in order.
        $this->walk($node);
    }

    /** @param  list<\DOMElement>  $imgs */
    private function pictures(array $imgs, string $caption): void
    {
        $items = [];
        foreach ($imgs as $img) {
            $src = trim((string) ($img->getAttribute('data-orig-file') ?: $img->getAttribute('src')));
            $id = $src === '' ? null : ($this->picture)($src);
            if ($id === null) {
                $this->notMapped[] = __('a picture not in the media folder: :address', ['address' => mb_substr($src, 0, 160)]);

                continue;
            }
            $items[] = ['file' => $id, 'alt' => mb_substr($this->plain($img->getAttribute('alt')), 0, 200)];
        }
        if ($items === []) {
            return;
        }
        $this->flush();
        if (count($items) === 1) {
            $this->blocks[] = ['kind' => 'picture', 'data' => $items[0] + ['caption' => mb_substr($caption, 0, 200)]];

            return;
        }
        foreach (array_chunk($items, 12) as $chunk) {
            $this->blocks[] = ['kind' => 'pictures', 'data' => ['items' => $chunk]];
        }
    }

    /** The text of an inline element with its marks. */
    private function marks(\DOMNode $node): string
    {
        if ($node instanceof \DOMText) {
            return (string) preg_replace('/[*\[\]]/', '', (string) preg_replace('/\s+/u', ' ', $node->textContent));
        }
        if (! $node instanceof \DOMElement) {
            return '';
        }
        $tag = strtolower($node->tagName);
        if ($tag === 'br') {
            return "\n";
        }
        if (in_array($tag, self::SKIP, true)) {
            return '';
        }
        if (isset(self::UNMAPPED[$tag])) {
            $this->notMapped[] = \App\Support\Words::word(self::UNMAPPED[$tag]);

            return '';
        }
        $inner = '';
        foreach ($node->childNodes as $child) {
            $inner .= $this->marks($child);
        }
        $trim = trim($inner);
        if ($trim === '') {
            return $inner;
        }

        return match ($tag) {
            'strong', 'b' => str_contains($trim, "\n") ? $inner : '**'.$trim.'** ',
            'em', 'i' => str_contains($trim, "\n") ? $inner : '*'.$trim.'* ',
            'a' => $this->anchor($node, $trim),
            default => $inner,
        };
    }

    private function anchor(\DOMElement $a, string $words): string
    {
        $href = ($this->link)(trim($a->getAttribute('href')));
        if (SafeLink::clean($href) === null || str_contains($words, "\n")) {
            return $words.' ';
        }

        return '['.str_replace(['*'], '', $words).']('.$href.') ';
    }

    /** One paragraph of text, kept until the next block that is not text. */
    private function para(string $text): void
    {
        $text = trim((string) preg_replace("/[ \t]*\n[ \t]*/", "\n", (string) preg_replace('/[ \t\x{00A0}]+/u', ' ', $text)));
        $text = (string) preg_replace('/ +([.,;:!?])/', '$1', $text);
        if ($text !== '') {
            $this->paras[] = $text;
        }
    }

    /** The waiting paragraphs as text blocks, each within the size of a text block. */
    private function flush(): void
    {
        $chunk = '';
        foreach ($this->paras as $p) {
            $p = mb_substr($p, 0, TextMarks::MAX);
            if ($chunk !== '' && mb_strlen($chunk) + 2 + mb_strlen($p) > TextMarks::MAX) {
                $this->blocks[] = ['kind' => 'text', 'data' => ['source' => $chunk]];
                $chunk = '';
            }
            $chunk = $chunk === '' ? $p : $chunk."\n\n".$p;
        }
        if ($chunk !== '') {
            $this->blocks[] = ['kind' => 'text', 'data' => ['source' => $chunk]];
        }
        $this->paras = [];
    }

    private function holdsPicture(\DOMElement $node): bool
    {
        return $node->getElementsByTagName('img')->length > 0;
    }

    private function isGallery(\DOMElement $node): bool
    {
        return str_contains(' '.$node->getAttribute('class').' ', 'gallery');
    }

    private function plain(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
