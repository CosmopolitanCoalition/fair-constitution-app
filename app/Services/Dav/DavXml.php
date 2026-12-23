<?php

namespace App\Services\Dav;

/**
 * Lane dav-sync (W-0680): the XML of a calendar or contacts request, read safely, and the XML of
 * the answer.
 *
 * A request body is bounded in size. A body with a DOCTYPE or an ENTITY declaration is refused
 * before it is parsed, so an entity cannot grow (an "XML bomb") and no outside file is loaded.
 * The parser never loads the network and never replaces entities.
 */
final class DavXml
{
    public const DAV = 'DAV:';

    public const CALDAV = 'urn:ietf:params:xml:ns:caldav';

    public const CARDDAV = 'urn:ietf:params:xml:ns:carddav';

    public const CS = 'http://calendarserver.org/ns/';

    public const APPLE = 'http://apple.com/ns/ical/';

    /** The prefix each known name space uses in an answer. */
    public const PREFIXES = [self::DAV => 'd', self::CALDAV => 'c', self::CARDDAV => 'card', self::CS => 'cs', self::APPLE => 'ic'];

    /** The most bytes one XML request body may hold. */
    public const MAX_BYTES = 1048576;

    /**
     * Reads a request body. An empty body gives no document and no error.
     *
     * @return array{doc: ?\DOMDocument, error: ?string}
     */
    public static function load(string $body): array
    {
        if (strlen($body) > self::MAX_BYTES) {
            return ['doc' => null, 'error' => __('The request is too large.')];
        }
        if (trim($body) === '') {
            return ['doc' => null, 'error' => null];
        }
        if (preg_match('/<!(DOCTYPE|ENTITY)/i', $body)) {
            return ['doc' => null, 'error' => __('The request declares a document type. The box does not read that.')];
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $doc = new \DOMDocument;
            // No LIBXML_NOENT and no LIBXML_DTDLOAD: entities are not replaced and nothing is loaded.
            $ok = $doc->loadXML($body, LIBXML_NONET | LIBXML_NOBLANKS);
            if (! $ok || $doc->documentElement === null || $doc->doctype !== null) {
                return ['doc' => null, 'error' => __('The request is not XML the box can read.')];
            }

            return ['doc' => $doc, 'error' => null];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * The child elements of an element, as Clark names "{name space}local name".
     *
     * @return list<\DOMElement>
     */
    public static function children(\DOMNode $el): array
    {
        $out = [];
        foreach ($el->childNodes as $c) {
            if ($c instanceof \DOMElement) {
                $out[] = $c;
            }
        }

        return $out;
    }

    /** The Clark name of an element: "{DAV:}prop". */
    public static function clark(\DOMElement $el): string
    {
        return '{'.($el->namespaceURI ?? '').'}'.$el->localName;
    }

    /** The first child element with this Clark name, or null. */
    public static function child(\DOMNode $el, string $clark): ?\DOMElement
    {
        foreach (self::children($el) as $c) {
            if (self::clark($c) === $clark) {
                return $c;
            }
        }

        return null;
    }

    /**
     * The elements with this Clark name anywhere under an element.
     *
     * @return list<\DOMElement>
     */
    public static function all(\DOMNode $el, string $clark): array
    {
        $out = [];
        foreach (self::children($el) as $c) {
            if (self::clark($c) === $clark) {
                $out[] = $c;
            }
            array_push($out, ...self::all($c, $clark));
        }

        return $out;
    }

    /**
     * The properties a PROPFIND or REPORT asks for, as Clark names. Null means "all properties".
     *
     * @return list<string>|null
     */
    public static function wanted(?\DOMElement $root): ?array
    {
        if ($root === null) {
            return null;
        }
        $prop = self::child($root, '{DAV:}prop');
        if ($prop === null) {
            return null;
        }

        return array_map(fn ($c) => self::clark($c), self::children($prop));
    }

    // ── The answer ───────────────────────────────────────────────────────────────────────────

    /** The opening of a multistatus answer, with every known name space declared. */
    public static function open(): string
    {
        $ns = '';
        foreach (self::PREFIXES as $uri => $prefix) {
            $ns .= ' xmlns:'.$prefix.'="'.self::e($uri).'"';
        }

        return '<?xml version="1.0" encoding="utf-8"?>'."\n".'<d:multistatus'.$ns.'>';
    }

    /**
     * One response element. $found maps Clark names to the inner XML of each property. $missing
     * lists the Clark names the node does not have for this item.
     *
     * @param  array<string, string>  $found
     * @param  list<string>  $missing
     */
    public static function response(string $href, array $found, array $missing = []): string
    {
        $out = '<d:response><d:href>'.self::e(self::href($href)).'</d:href>';
        if ($found !== []) {
            $out .= '<d:propstat><d:prop>';
            foreach ($found as $clark => $inner) {
                $out .= self::element($clark, $inner);
            }
            $out .= '</d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat>';
        }
        if ($missing !== []) {
            $out .= '<d:propstat><d:prop>';
            foreach ($missing as $clark) {
                $out .= self::element($clark, '');
            }
            $out .= '</d:prop><d:status>HTTP/1.1 404 Not Found</d:status></d:propstat>';
        }
        if ($found === [] && $missing === []) {
            $out .= '<d:propstat><d:prop/><d:status>HTTP/1.1 200 OK</d:status></d:propstat>';
        }

        return $out.'</d:response>';
    }

    /** A response that says only a status, for example 404 for an item that is gone. */
    public static function statusResponse(string $href, int $code, string $text): string
    {
        return '<d:response><d:href>'.self::e(self::href($href)).'</d:href><d:status>HTTP/1.1 '.$code.' '.self::e($text).'</d:status></d:response>';
    }

    /** One property element with its inner XML. An unknown name space is declared on the element. */
    public static function element(string $clark, string $inner): string
    {
        if (! preg_match('/^\{([^}]*)\}(.+)$/', $clark, $m)) {
            return '';
        }
        $local = preg_match('/^[A-Za-z_][A-Za-z0-9._-]*$/', $m[2]) ? $m[2] : 'unknown';
        $prefix = self::PREFIXES[$m[1]] ?? null;
        $open = $prefix !== null ? $prefix.':'.$local : 'x:'.$local.' xmlns:x="'.self::e($m[1]).'"';
        $close = $prefix !== null ? $prefix.':'.$local : 'x:'.$local;

        return $inner === '' ? '<'.$open.'/>' : '<'.$open.'>'.$inner.'</'.$close.'>';
    }

    /** An href element. */
    public static function hrefEl(string $href): string
    {
        return '<d:href>'.self::e(self::href($href)).'</d:href>';
    }

    /** Escapes text for XML. */
    public static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** A path with each part percent-encoded. */
    public static function href(string $path): string
    {
        return implode('/', array_map(fn ($p) => rawurlencode(rawurldecode($p)), explode('/', $path)));
    }
}
