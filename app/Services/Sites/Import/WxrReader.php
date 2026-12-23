<?php

namespace App\Services\Sites\Import;

/**
 * W-1034: reads a WordPress export file (WXR, the file of Tools > Export).
 *
 * The file is read one item at a time with XMLReader, so a large export needs the memory of one
 * item only (the same on a Raspberry Pi and on a large server). The parser never loads a network
 * address and never expands an entity.
 */
final class WxrReader
{
    private const CONTENT_NS = 'http://purl.org/rss/1.0/modules/content/';

    private const EXCERPT_NS = 'http://wordpress.org/export/1.2/excerpt/';

    /** The largest export file read: 512 MB. A WordPress export holds text only. */
    public const MAX_BYTES = 536870912;

    /** @return array{title: string, link: string, description: string, wp_ns: string} */
    public function channel(string $path): array
    {
        $out = ['title' => '', 'link' => '', 'description' => '', 'wp_ns' => ''];
        $r = $this->open($path);
        $inChannel = false;
        while ($r->read()) {
            if ($r->nodeType !== \XMLReader::ELEMENT) {
                continue;
            }
            if ($r->name === 'rss') {
                foreach (['wp'] as $prefix) {
                    $out['wp_ns'] = (string) $r->getAttribute('xmlns:'.$prefix);
                }
            } elseif ($r->name === 'channel') {
                $inChannel = true;
            } elseif ($r->name === 'item') {
                break;
            } elseif ($inChannel && $r->depth === 2 && in_array($r->name, ['title', 'link', 'description'], true)) {
                $out[$r->name] = trim($r->readString());
            }
        }
        $r->close();

        return $out;
    }

    /**
     * Each item of the export, in file order.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function items(string $path): \Generator
    {
        $wpNs = $this->channel($path)['wp_ns'];
        if ($wpNs === '') {
            throw new \RuntimeException(__('This file is not a WordPress export.'));
        }
        $r = $this->open($path);
        $found = false;
        while ($r->read()) {
            if ($r->nodeType === \XMLReader::ELEMENT && $r->name === 'item') {
                $found = true;
                break;
            }
        }
        while ($found) {
            $node = $r->expand();
            if ($node !== false) {
                $doc = new \DOMDocument;
                $doc->appendChild($doc->importNode($node, true));
                $sx = simplexml_import_dom($doc->documentElement);
                if ($sx !== null) {
                    yield $this->item($sx, $wpNs);
                }
            }
            $found = $r->next('item');
        }
        $r->close();
    }

    /** @return array<string, mixed> */
    private function item(\SimpleXMLElement $sx, string $wpNs): array
    {
        $wp = $sx->children($wpNs);
        $meta = [];
        foreach ($wp->postmeta as $pm) {
            $pmc = $pm->children($wpNs);
            $key = (string) $pmc->meta_key;
            if ($key !== '') {
                $meta[$key] = (string) $pmc->meta_value;
            }
        }
        $cats = [];
        foreach ($sx->category as $c) {
            $cats[] = ['domain' => (string) $c['domain'], 'slug' => (string) $c['nicename'], 'name' => trim((string) $c)];
        }

        return [
            'id' => (int) $wp->post_id,
            'title' => trim((string) $sx->title),
            'link' => trim((string) $sx->link),
            'guid' => trim((string) $sx->guid),
            'name' => trim((string) $wp->post_name),
            'type' => trim((string) $wp->post_type),
            'status' => trim((string) $wp->status),
            'parent' => (int) $wp->post_parent,
            'order' => (int) $wp->menu_order,
            'date' => trim((string) $wp->post_date_gmt),
            'content' => (string) $sx->children(self::CONTENT_NS)->encoded,
            'excerpt' => trim((string) $sx->children(self::EXCERPT_NS)->encoded),
            'attachment_url' => trim((string) $wp->attachment_url),
            'meta' => $meta,
            'categories' => $cats,
        ];
    }

    private function open(string $path): \XMLReader
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new \RuntimeException(__('The export file could not be read.'));
        }
        if ((int) filesize($path) > self::MAX_BYTES) {
            throw new \RuntimeException(__('The export file is larger than 512 MB.'));
        }
        $r = new \XMLReader;
        if (! $r->open($path, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE)) {
            throw new \RuntimeException(__('The export file could not be read.'));
        }

        return $r;
    }
}
