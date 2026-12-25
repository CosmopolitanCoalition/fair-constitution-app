<?php

namespace App\Services\OutsideArchive;

/**
 * W-1114. Reads the rows of a CSV file one by one. The first row gives the names of the columns, in
 * small letters. A row larger than the bound is cut at the bound.
 */
final class CsvItems
{
    /**
     * @param  resource  $stream
     * @return \Generator<int, array<string, string>>
     */
    public static function read($stream, int $from, int $max): \Generator
    {
        $head = null;
        $n = 0;
        while (($row = fgetcsv($stream, $max, ',', '"', '')) !== false) {
            if ($row === [null]) {
                continue;
            }
            if ($head === null) {
                $row[0] = preg_replace('/^\xEF\xBB\xBF"?|"$/', '', (string) $row[0]);
                $head = array_map(fn ($h) => mb_strtolower(trim((string) $h)), $row);

                continue;
            }
            if ($n++ < $from) {
                continue;
            }
            $out = [];
            foreach ($head as $i => $name) {
                $out[$name] = (string) ($row[$i] ?? '');
            }
            yield $n - 1 => $out;
        }
    }
}
