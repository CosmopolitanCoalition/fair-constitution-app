<?php

namespace App\Services\OutsideArchive;

/**
 * W-1114. Reads the items of a JSON file one by one, so a list of any length never sits in memory.
 *
 * A path names a list by its keys, for example "Video.Videos.VideoList". The empty path is the
 * outermost value: each item when it is a list, or the whole value when it is one object. A path
 * that ends in "{}" names an object whose members are the items. The parts of the file that no
 * path names are passed over.
 *
 * An item larger than the bound comes out as null, and the read goes on behind it.
 */
final class JsonItems
{
    private string $buffer = '';

    private int $at = 0;

    private int $count = 0;

    /** @param  resource  $stream */
    private function __construct(private $stream, private readonly array $paths, private readonly int $from, private readonly int $max) {}

    /**
     * The items as number => [path, text or null, the name of the member or null]. The first $from
     * items are passed over. $script is true for a file that starts like a program line
     * ("window.YTD.tweets.part0 = [").
     *
     * @param  resource  $stream
     * @param  list<string>  $paths
     * @return \Generator<int, array{0: string, 1: ?string, 2: ?string}>
     */
    public static function read($stream, array $paths, int $from, int $max, bool $script = false): \Generator
    {
        $reader = new self($stream, $paths, $from, $max);
        if ($script) {
            while (($c = $reader->take()) !== '=') {
                if ($c === null) {
                    throw new ExportRefused('damaged');
                }
            }
        } elseif ($reader->peek() === "\xEF") {
            $reader->take();
            $reader->take();
            $reader->take();
        }
        yield from $reader->walk('');
    }

    private function peek(): ?string
    {
        if ($this->at >= strlen($this->buffer)) {
            $this->at = 0;
            $this->buffer = '';
            while (! feof($this->stream)) {
                $read = fread($this->stream, 262144);
                if ($read === false) {
                    throw new ExportRefused('damaged');
                }
                $this->buffer = $read;
                if ($read !== '') {
                    break;
                }
            }
            if ($this->buffer === '') {
                return null;
            }
        }

        return $this->buffer[$this->at];
    }

    private function take(): ?string
    {
        $c = $this->peek();
        $this->at++;

        return $c;
    }

    /** The next character that is no blank, not taken. */
    private function next(): string
    {
        while (($c = $this->peek()) !== null) {
            $skip = strspn($this->buffer, " \t\r\n", $this->at);
            if ($skip === 0) {
                return $c;
            }
            $this->at += $skip;
        }
        throw new ExportRefused('damaged');
    }

    private function walk(string $path): \Generator
    {
        $c = $this->next();
        $wanted = in_array($path, $this->paths, true);
        $members = in_array($path === '' ? '{}' : $path.'.{}', $this->paths, true);
        if ($c === '[' && $wanted) {
            $this->take();
            while (($c = $this->next()) !== ']') {
                if ($c === ',') {
                    $this->take();

                    continue;
                }
                yield from $this->item($path, null);
            }
            $this->take();
        } elseif ($c === '{' && $wanted && ! $this->below($path)) {
            yield from $this->item($path, null);
        } elseif ($c === '{') {
            $this->take();
            while (($c = $this->next()) !== '}') {
                if ($c === ',') {
                    $this->take();

                    continue;
                }
                $key = $c === '"' ? json_decode((string) $this->value(65536)) : null;
                if (! is_string($key) || $this->next() !== ':') {
                    throw new ExportRefused('damaged');
                }
                $this->take();
                $this->next();
                $child = $path === '' ? $key : $path.'.'.$key;
                if ($members) {
                    yield from $this->item($path, $key);
                } elseif ($this->leads($child)) {
                    yield from $this->walk($child);
                } else {
                    $this->value(0);
                }
            }
            $this->take();
        } else {
            $this->value(0);
        }
    }

    /** True when a wanted path is $path or lies below it. */
    private function leads(string $path): bool
    {
        return in_array($path, $this->paths, true) || $this->below($path);
    }

    /** True when a wanted path lies below $path. An object is then opened, not taken whole. */
    private function below(string $path): bool
    {
        foreach ($this->paths as $p) {
            if ($p !== $path && ($path === '' || str_starts_with($p, $path.'.'))) {
                return true;
            }
        }

        return false;
    }

    private function item(string $path, ?string $key): \Generator
    {
        $n = $this->count++;
        if ($n < $this->from) {
            $this->value(0);

            return;
        }
        yield $n => [$path, $this->value($this->max), $key];
    }

    /** Takes one value. Returns its text, or null when it is longer than $max. */
    private function value(int $max): ?string
    {
        $out = '';
        $long = $max <= 0;
        $keep = function (string $part) use (&$out, &$long, $max): void {
            if (! $long) {
                $long = strlen($out) + strlen($part) > $max;
                $out = $long ? '' : $out.$part;
            }
        };
        $first = $this->next();
        if ($first !== '{' && $first !== '[' && $first !== '"') {
            // A number, true, false or null.
            while (($c = $this->peek()) !== null) {
                $n = strcspn($this->buffer, ",]} \t\r\n", $this->at);
                if ($n === 0) {
                    break;
                }
                $keep(substr($this->buffer, $this->at, $n));
                $this->at += $n;
            }
            if ($out === '' && ! $long) {
                throw new ExportRefused('damaged');
            }

            return $long ? null : $out;
        }
        $depth = 0;
        $inText = false;
        do {
            if ($this->peek() === null) {
                throw new ExportRefused('damaged');
            }
            $n = strcspn($this->buffer, $inText ? '"\\' : '"{}[]', $this->at);
            if ($this->at + $n >= strlen($this->buffer)) {
                $keep(substr($this->buffer, $this->at));
                $this->at = strlen($this->buffer);

                continue;
            }
            $c = $this->buffer[$this->at + $n];
            $keep(substr($this->buffer, $this->at, $n + 1));
            $this->at += $n + 1;
            if ($inText) {
                if ($c === '"') {
                    $inText = false;
                } else {
                    $after = $this->take(); // the character after a backslash is never the end of the text
                    if ($after === null) {
                        throw new ExportRefused('damaged');
                    }
                    $keep($after);
                }
            } elseif ($c === '"') {
                $inText = true;
            } else {
                $depth += $c === '{' || $c === '[' ? 1 : -1;
            }
        } while ($inText || $depth > 0);

        return $long ? null : $out;
    }
}
