<?php

namespace App\Services\Sites\Import;

/**
 * W-1034: an Elementor layout as blocks of a node site.
 *
 * Elementor keeps a page as JSON in the post meta _elementor_data: a tree of sections, columns
 * and containers whose leaves are widgets. The tree is read in order, depth first. Each widget
 * the node has a block for becomes that block. Columns side by side are shown one after the
 * other, and that is named in "not mapped" as a layout change. A widget the node has no block
 * for is named in "not mapped" by its Elementor name.
 */
final class ElementorToBlocks
{
    /** Widgets that only make room or move things. They have no content to keep. */
    private const LAYOUT_ONLY = ['spacer', 'menu-anchor', 'sidebar'];

    /** The deepest tree read. A deeper tree is reported, not read. */
    private const MAX_DEPTH = 24;

    /** @var list<array{kind: string, data: array<string, mixed>}> */
    private array $blocks = [];

    /** @var list<string> */
    private array $notMapped = [];

    /** @var array<string, int> */
    private array $mapped = [];

    private HtmlToBlocks $html;

    /** @var \Closure(string): ?string */
    private \Closure $picture;

    /** @var \Closure(string): string */
    private \Closure $link;

    public function __construct()
    {
        $this->html = new HtmlToBlocks;
    }

    /** True when the meta value is an Elementor tree with at least one element. */
    public static function looksLikeElementor(?string $json): bool
    {
        if ($json === null || trim($json) === '' || trim($json) === '[]') {
            return false;
        }
        $data = json_decode($json, true);

        return is_array($data) && $data !== [] && is_array($data[0] ?? null) && isset($data[0]['elType']);
    }

    /**
     * @param  callable(string): ?string  $picture
     * @param  callable(string): string  $link
     * @return array{blocks: list<array{kind: string, data: array<string, mixed>}>, not_mapped: list<string>, widgets: array<string, int>}
     */
    public function convert(string $json, callable $picture, callable $link): array
    {
        $this->blocks = [];
        $this->notMapped = [];
        $this->mapped = [];
        $this->picture = \Closure::fromCallable($picture);
        $this->link = \Closure::fromCallable($link);
        $tree = json_decode($json, true);
        if (! is_array($tree)) {
            return ['blocks' => [], 'not_mapped' => [__('the Elementor layout could not be read')], 'widgets' => []];
        }
        foreach ($tree as $el) {
            if (is_array($el)) {
                $this->element($el, 0);
            }
        }

        return ['blocks' => $this->blocks, 'not_mapped' => array_values(array_unique($this->notMapped)), 'widgets' => $this->mapped];
    }

    private function element(array $el, int $depth): void
    {
        if ($depth > self::MAX_DEPTH) {
            $this->notMapped[] = trans_choice('{1} a layout nested deeper than :max level|[2,*] a layout nested deeper than :max levels', self::MAX_DEPTH, ['max' => self::MAX_DEPTH]);

            return;
        }
        $type = (string) ($el['elType'] ?? '');
        $children = is_array($el['elements'] ?? null) ? $el['elements'] : [];
        if ($type !== 'widget') {
            $columns = array_filter($children, fn ($c) => is_array($c) && ($c['elType'] ?? '') === 'column');
            if (count($columns) > 1) {
                $this->notMapped[] = trans_choice('{1} a row of :count column, shown one after another|[2,*] a row of :count columns, shown one after another', count($columns), ['count' => count($columns)]);
            }
            foreach ($children as $child) {
                if (is_array($child)) {
                    $this->element($child, $depth + 1);
                }
            }

            return;
        }
        $this->widget((string) ($el['widgetType'] ?? ''), is_array($el['settings'] ?? null) ? $el['settings'] : []);
    }

    private function widget(string $w, array $s): void
    {
        $before = count($this->blocks);
        switch ($w) {
            case 'heading':
                $this->heading((string) ($s['title'] ?? ''), (string) ($s['header_size'] ?? 'h2'));
                break;
            case 'text-editor':
            case 'html':
                $this->fromHtml((string) ($s['editor'] ?? $s['html'] ?? ''));
                break;
            case 'theme-post-content':
                // The words of the post itself: the importer reads them from the post.
                $this->mapped['theme-post-content'] = ($this->mapped['theme-post-content'] ?? 0) + 1;

                return;
            case 'image':
                $this->image(is_array($s['image'] ?? null) ? $s['image'] : [], (string) ($s['caption'] ?? ''));
                break;
            case 'image-gallery':
            case 'gallery':
            case 'image-carousel':
                $list = is_array($s['gallery'] ?? null) ? $s['gallery'] : (is_array($s['carousel'] ?? null) ? $s['carousel'] : []);
                $this->gallery($list);
                break;
            case 'button':
                $this->button((string) ($s['text'] ?? ''), $this->url($s['link'] ?? null));
                break;
            case 'divider':
                $this->blocks[] = ['kind' => 'divider', 'data' => []];
                break;
            case 'testimonial':
                $this->quote((string) ($s['testimonial_content'] ?? ''), trim(((string) ($s['testimonial_name'] ?? '')).' '.((string) ($s['testimonial_job'] ?? ''))));
                break;
            case 'blockquote':
                $this->quote((string) ($s['blockquote_content'] ?? ''), (string) ($s['author_name'] ?? ''));
                break;
            case 'icon-list':
                $lines = [];
                foreach (is_array($s['icon_list'] ?? null) ? $s['icon_list'] : [] as $item) {
                    $text = $this->plain((string) ($item['text'] ?? ''));
                    $href = $this->url($item['link'] ?? null);
                    if ($text !== '') {
                        $lines[] = '- '.($href !== '' ? '['.$text.']('.$href.')' : $text);
                    }
                }
                $this->text(implode("\n", $lines));
                break;
            case 'icon-box':
            case 'image-box':
            case 'call-to-action':
                if ($w === 'image-box') {
                    $this->image(is_array($s['image'] ?? null) ? $s['image'] : [], '');
                }
                $this->heading((string) ($s['title_text'] ?? $s['title'] ?? ''), 'h3');
                $this->fromHtml((string) ($s['description_text'] ?? $s['description'] ?? ''));
                if ($w === 'call-to-action') {
                    $this->button((string) ($s['button'] ?? ''), $this->url($s['link'] ?? null));
                }
                break;
            case 'accordion':
            case 'toggle':
            case 'tabs':
                foreach (is_array($s['tabs'] ?? null) ? $s['tabs'] : [] as $tab) {
                    $this->heading((string) ($tab['tab_title'] ?? ''), 'h3');
                    $this->fromHtml((string) ($tab['tab_content'] ?? ''));
                }
                if ($s['tabs'] ?? null) {
                    $this->notMapped[] = __(':widget: shown open, as headings and text', ['widget' => $w]);
                }
                break;
            default:
                if (in_array($w, self::LAYOUT_ONLY, true)) {
                    $this->notMapped[] = __(':value (layout only, left out)', ['value' => $w]);

                    return;
                }
                $this->notMapped[] = __('Elementor widget ":value"', ['value' => $w !== '' ? $w : __('unknown')]);

                return;
        }
        if (count($this->blocks) > $before) {
            $this->mapped[$w] = ($this->mapped[$w] ?? 0) + 1;
        } else {
            $this->notMapped[] = __('Elementor widget ":value" with no content', ['value' => $w]);
        }
    }

    private function heading(string $title, string $size): void
    {
        $text = $this->plain(strip_tags($title));
        if ($text !== '') {
            $level = in_array($size, ['h1', 'h2'], true) ? 2 : 3;
            $this->blocks[] = ['kind' => 'heading', 'data' => ['text' => mb_substr($text, 0, 160), 'level' => $level]];
        }
    }

    private function fromHtml(string $html): void
    {
        if (trim($html) === '') {
            return;
        }
        $out = $this->html->convert($html, $this->picture, $this->link);
        foreach ($out['blocks'] as $b) {
            $this->blocks[] = $b;
        }
        foreach ($out['not_mapped'] as $n) {
            $this->notMapped[] = $n;
        }
    }

    private function text(string $source): void
    {
        if (trim($source) !== '') {
            $this->blocks[] = ['kind' => 'text', 'data' => ['source' => mb_substr($source, 0, 5000)]];
        }
    }

    private function image(array $image, string $caption): void
    {
        $url = trim((string) ($image['url'] ?? ''));
        if ($url === '') {
            return;
        }
        $id = ($this->picture)($url);
        if ($id === null) {
            $this->notMapped[] = __('a picture not in the media folder: :address', ['address' => mb_substr($url, 0, 160)]);

            return;
        }
        $this->blocks[] = ['kind' => 'picture', 'data' => ['file' => $id, 'alt' => mb_substr($this->plain((string) ($image['alt'] ?? '')), 0, 200), 'caption' => mb_substr($this->plain($caption), 0, 200)]];
    }

    private function gallery(array $list): void
    {
        $items = [];
        foreach ($list as $item) {
            $url = is_array($item) ? trim((string) ($item['url'] ?? '')) : '';
            $id = $url === '' ? null : ($this->picture)($url);
            if ($id === null) {
                if ($url !== '') {
                    $this->notMapped[] = __('a picture not in the media folder: :address', ['address' => mb_substr($url, 0, 160)]);
                }

                continue;
            }
            $items[] = ['file' => $id, 'alt' => ''];
        }
        foreach (array_chunk($items, 12) as $chunk) {
            $this->blocks[] = count($chunk) === 1
                ? ['kind' => 'picture', 'data' => $chunk[0] + ['caption' => '']]
                : ['kind' => 'pictures', 'data' => ['items' => $chunk]];
        }
    }

    private function button(string $label, string $href): void
    {
        $label = $this->plain(strip_tags($label));
        if ($label === '') {
            return;
        }
        if ($href === '') {
            $this->notMapped[] = __('a button with no link: :label', ['label' => mb_substr($label, 0, 60)]);

            return;
        }
        $this->blocks[] = ['kind' => 'button', 'data' => ['label' => mb_substr($label, 0, 60), 'href' => $href]];
    }

    private function quote(string $text, string $source): void
    {
        $text = trim((string) preg_replace("/[ \t]+/", ' ', strip_tags(str_ireplace(['<br>', '<br/>', '<br />', '</p>'], "\n", $text))));
        if ($text !== '') {
            $this->blocks[] = ['kind' => 'quote', 'data' => ['text' => mb_substr($text, 0, 1000), 'source' => mb_substr($this->plain($source), 0, 160)]];
        }
    }

    private function url(mixed $link): string
    {
        $url = is_array($link) ? trim((string) ($link['url'] ?? '')) : '';

        return $url === '' ? '' : ($this->link)($url);
    }

    private function plain(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }
}
