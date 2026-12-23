<?php

namespace App\Services\Dav;

/**
 * Lane dav-sync (W-0680): the line format that iCalendar and vCard share.
 *
 * A text is a tree of components. A component has a name (VCALENDAR, VEVENT, VCARD) and an
 * ordered list of items. An item is a property or a nested component. A property keeps the line it
 * came from, so a property the node does not change is written back exactly as the app sent it.
 *
 * The text comes from an outside app. It is data only. parse() checks the shape and refuses a
 * text that is too long, has too many lines, nests too deep, or has a line it cannot read.
 */
final class DavText
{
    /** The most lines one text may hold. */
    public const MAX_LINES = 5000;

    /** The most levels of nested components. */
    public const MAX_DEPTH = 6;

    /**
     * Reads a text into its top components.
     *
     * @return array{ok: bool, error: ?string, items: list<array<string, mixed>>}
     */
    public static function parse(string $text): array
    {
        if (! mb_check_encoding($text, 'UTF-8')) {
            return ['ok' => false, 'error' => __('The text is not UTF-8.'), 'items' => []];
        }
        // A byte order mark at the start is dropped.
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        // A line that starts with a space or a tab continues the line before it.
        $text = preg_replace("/\n[ \t]/", '', $text) ?? '';
        $lines = array_values(array_filter(explode("\n", $text), fn ($l) => trim($l) !== ''));
        if (count($lines) > self::MAX_LINES) {
            return ['ok' => false, 'error' => __('The text has too many lines.'), 'items' => []];
        }
        $items = [];
        $pos = 0;
        $count = count($lines);
        while ($pos < $count) {
            $prop = self::parseLine($lines[$pos]);
            if ($prop === null) {
                return ['ok' => false, 'error' => __('A line of the text cannot be read.'), 'items' => []];
            }
            if ($prop['name'] !== 'BEGIN') {
                return ['ok' => false, 'error' => __('The text has a line outside any part.'), 'items' => []];
            }
            [$comp, $pos, $error] = self::readComp($lines, $pos, 1);
            if ($error !== null) {
                return ['ok' => false, 'error' => $error, 'items' => []];
            }
            $items[] = $comp;
        }

        return ['ok' => true, 'error' => null, 'items' => $items];
    }

    /**
     * Reads one component that starts at the BEGIN line at $pos.
     *
     * @return array{0: ?array, 1: int, 2: ?string} the component, the line after its END, and an error
     */
    private static function readComp(array $lines, int $pos, int $depth): array
    {
        $name = strtoupper(trim((string) (self::parseLine($lines[$pos])['value'] ?? '')));
        if (! preg_match('/^[A-Z0-9-]{1,40}$/', $name) || $depth > self::MAX_DEPTH) {
            return [null, $pos, __('The text nests its parts in a way the box does not read.')];
        }
        $pos++;
        $items = [];
        $count = count($lines);
        while ($pos < $count) {
            $prop = self::parseLine($lines[$pos]);
            if ($prop === null) {
                return [null, $pos, __('A line of the text cannot be read.')];
            }
            if ($prop['name'] === 'BEGIN') {
                [$child, $pos, $error] = self::readComp($lines, $pos, $depth + 1);
                if ($error !== null) {
                    return [null, $pos, $error];
                }
                $items[] = $child;

                continue;
            }
            if ($prop['name'] === 'END') {
                if (strtoupper(trim($prop['value'])) !== $name) {
                    return [null, $pos, __('A part of the text does not end where it should.')];
                }

                return [['type' => 'comp', 'name' => $name, 'items' => $items], $pos + 1, null];
            }
            $items[] = $prop;
            $pos++;
        }

        return [null, $pos, __('A part of the text is not closed.')];
    }

    /**
     * Reads one unfolded line: NAME;PARAM=value;PARAM="quoted":value. A group prefix such as
     * "item1." is kept apart from the name. Null when the line has no name or no colon.
     *
     * @return array<string, mixed>|null
     */
    public static function parseLine(string $line): ?array
    {
        $len = strlen($line);
        $i = 0;
        while ($i < $len && $line[$i] !== ';' && $line[$i] !== ':') {
            $i++;
        }
        $full = substr($line, 0, $i);
        if ($full === '' || $i >= $len || ! preg_match('/^[A-Za-z0-9.\-_]{1,80}$/', $full)) {
            return null;
        }
        $group = null;
        $name = $full;
        if (str_contains($full, '.')) {
            $dot = strrpos($full, '.');
            $group = substr($full, 0, $dot);
            $name = substr($full, $dot + 1);
        }
        $params = [];
        while ($i < $len && $line[$i] === ';') {
            $i++;
            $start = $i;
            while ($i < $len && $line[$i] !== '=' && $line[$i] !== ';' && $line[$i] !== ':') {
                $i++;
            }
            $pname = strtoupper(substr($line, $start, $i - $start));
            $values = [];
            if ($i < $len && $line[$i] === '=') {
                $i++;
                while (true) {
                    if ($i < $len && $line[$i] === '"') {
                        $end = strpos($line, '"', $i + 1);
                        if ($end === false) {
                            return null;
                        }
                        $values[] = substr($line, $i + 1, $end - $i - 1);
                        $i = $end + 1;
                    } else {
                        $start = $i;
                        while ($i < $len && $line[$i] !== ',' && $line[$i] !== ';' && $line[$i] !== ':') {
                            $i++;
                        }
                        $values[] = substr($line, $start, $i - $start);
                    }
                    if ($i < $len && $line[$i] === ',') {
                        $i++;

                        continue;
                    }
                    break;
                }
            } elseif ($pname !== '') {
                // An old-style bare parameter such as ";HOME" is a TYPE.
                $values[] = $pname;
                $pname = 'TYPE';
            }
            if ($pname === '') {
                return null;
            }
            $params[$pname] = array_merge($params[$pname] ?? [], $values);
        }
        if ($i >= $len || $line[$i] !== ':') {
            return null;
        }

        return ['type' => 'prop', 'name' => strtoupper($name), 'group' => $group, 'params' => $params,
            'value' => substr($line, $i + 1), 'line' => $line];
    }

    /** Writes one component and everything inside it, with lines folded at 75 bytes. */
    public static function write(array $comp): string
    {
        $out = self::fold('BEGIN:'.$comp['name']);
        foreach ($comp['items'] as $item) {
            $out .= $item['type'] === 'comp' ? self::write($item) : self::fold(self::lineOf($item));
        }

        return $out.self::fold('END:'.$comp['name']);
    }

    /** A new property. The value is written as given, so a text value is escaped by the caller. */
    public static function prop(string $name, string $value, array $params = []): array
    {
        return ['type' => 'prop', 'name' => strtoupper($name), 'group' => null, 'params' => $params, 'value' => $value, 'line' => null];
    }

    /** The line of a property: the line it came with, or one built from its parts. */
    public static function lineOf(array $prop): string
    {
        if (($prop['line'] ?? null) !== null) {
            return (string) $prop['line'];
        }
        $line = ($prop['group'] ? $prop['group'].'.' : '').$prop['name'];
        foreach ($prop['params'] as $k => $values) {
            $line .= ';'.$k.'='.implode(',', array_map(function ($v) {
                $v = str_replace('"', "'", (string) $v);

                return preg_match('/[:;,]/', $v) ? '"'.$v.'"' : $v;
            }, (array) $values));
        }

        return $line.':'.str_replace(["\r", "\n"], '', $prop['value']);
    }

    /** Folds one line so no line is longer than 75 bytes, never inside a character. */
    public static function fold(string $line): string
    {
        if (strlen($line) <= 75) {
            return $line."\r\n";
        }
        $out = '';
        $cur = '';
        $limit = 75;
        foreach (mb_str_split($line, 1, 'UTF-8') as $ch) {
            if (strlen($cur) + strlen($ch) > $limit) {
                $out .= $cur."\r\n ";
                $cur = '';
                $limit = 74;
            }
            $cur .= $ch;
        }

        return $out.$cur."\r\n";
    }

    /** A text value as the app means it: \n is a new line, and \, \; \\ are the plain marks. */
    public static function unescape(string $value): string
    {
        return preg_replace_callback('/\\\\(.)/s', fn ($m) => match ($m[1]) {
            'n', 'N' => "\n",
            default => $m[1],
        }, $value) ?? $value;
    }

    /** A plain value written as a text value. */
    public static function escape(string $value): string
    {
        return str_replace(['\\', ';', ',', "\r\n", "\n", "\r"], ['\\\\', '\\;', '\\,', '\\n', '\\n', ''], $value);
    }

    /**
     * Splits a value on a mark that is not escaped, for example the parts of N or ORG.
     *
     * @return list<string>
     */
    public static function split(string $value, string $mark): array
    {
        $parts = [];
        $cur = '';
        $len = strlen($value);
        for ($i = 0; $i < $len; $i++) {
            $ch = $value[$i];
            if ($ch === '\\' && $i + 1 < $len) {
                $cur .= $ch.$value[$i + 1];
                $i++;

                continue;
            }
            if ($ch === $mark) {
                $parts[] = $cur;
                $cur = '';

                continue;
            }
            $cur .= $ch;
        }
        $parts[] = $cur;

        return $parts;
    }

    /**
     * The properties of one component with this name, in order.
     *
     * @return list<array<string, mixed>>
     */
    public static function props(array $comp, string $name): array
    {
        return array_values(array_filter($comp['items'], fn ($i) => $i['type'] === 'prop' && $i['name'] === $name));
    }

    /** The first property of one component with this name, or null. */
    public static function first(array $comp, string $name): ?array
    {
        return self::props($comp, $name)[0] ?? null;
    }

    /**
     * Puts new properties in place of every property with this name. The new ones take the place
     * of the first old one, or go after the last property when there was none.
     */
    public static function replace(array $comp, string $name, array $new): array
    {
        $items = [];
        $placed = false;
        $lastProp = -1;
        foreach ($comp['items'] as $item) {
            if ($item['type'] === 'prop' && $item['name'] === $name) {
                if (! $placed) {
                    array_push($items, ...$new);
                    $placed = true;
                }

                continue;
            }
            $items[] = $item;
            if ($item['type'] === 'prop') {
                $lastProp = count($items) - 1;
            }
        }
        if (! $placed && $new !== []) {
            array_splice($items, $lastProp + 1, 0, $new);
        }
        $comp['items'] = $items;

        return $comp;
    }

    /** Removes the first property with this name. */
    public static function dropFirst(array $comp, string $name): array
    {
        foreach ($comp['items'] as $k => $item) {
            if ($item['type'] === 'prop' && $item['name'] === $name) {
                unset($comp['items'][$k]);
                break;
            }
        }
        $comp['items'] = array_values($comp['items']);

        return $comp;
    }

    /** Puts one property before the first property with this name, or after the last property. */
    public static function prepend(array $comp, string $name, array $prop): array
    {
        $lastProp = -1;
        foreach ($comp['items'] as $k => $item) {
            if ($item['type'] === 'prop' && $item['name'] === $name) {
                array_splice($comp['items'], $k, 0, [$prop]);

                return $comp;
            }
            if ($item['type'] === 'prop') {
                $lastProp = $k;
            }
        }
        array_splice($comp['items'], $lastProp + 1, 0, [$prop]);

        return $comp;
    }
}
