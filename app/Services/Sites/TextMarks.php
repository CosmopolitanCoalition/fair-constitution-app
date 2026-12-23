<?php

namespace App\Services\Sites;

/**
 * Lane sites (W-0748): the small set of marks a text block allows.
 *
 * The owner writes plain text. A blank line starts a new paragraph and a single line break stays
 * a line break. Three marks are read: **bold**, *slanted* and [words](link). Everything else is
 * text and is shown as text. The result is a list of paragraphs, each a list of runs:
 * ['t' => text], ['t' => text, 'b' => true], ['t' => text, 'i' => true],
 * ['t' => text, 'href' => link] or ['br' => true]. No run ever holds markup.
 */
final class TextMarks
{
    public const MAX = 5000;

    private const MAX_PARAGRAPHS = 100;

    /** Bold, slanted, and a link: the link ends at the ")" that is followed by a space, a stop mark or the end of the line. */
    private const PATTERN = '/\*\*([^*\n]{1,500})\*\*|\*([^*\n]{1,500})\*|\[([^\[\]\n]{1,200})\]\((.{0,500}?)\)(?![^\s.,;:!?])/u';

    /** @return list<list<array<string, mixed>>> */
    public static function parse(string $source): array
    {
        $source = self::plain($source, self::MAX);
        $paras = [];
        foreach (preg_split('/\n\s*\n/u', $source) ?: [] as $chunk) {
            $chunk = trim($chunk);
            if ($chunk === '') {
                continue;
            }
            $runs = [];
            foreach (explode("\n", $chunk) as $i => $line) {
                if ($i > 0) {
                    $runs[] = ['br' => true];
                }
                foreach (self::line($line) as $run) {
                    $runs[] = $run;
                }
            }
            $paras[] = $runs;
            if (count($paras) >= self::MAX_PARAGRAPHS) {
                break;
            }
        }

        return $paras;
    }

    /** Text with valid characters only: no control characters except the line break and the tab. */
    public static function plain(string $text, int $max): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = mb_scrub($text, 'UTF-8');
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text);

        return mb_substr($text, 0, $max);
    }

    /** One line, as runs. */
    private static function line(string $line): array
    {
        $out = [];
        $pos = 0;
        if (preg_match_all(self::PATTERN, $line, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($found as $m) {
                [$whole, $at] = $m[0];
                if ($at > $pos) {
                    $out[] = ['t' => substr($line, $pos, $at - $pos)];
                }
                if (isset($m[1]) && $m[1][1] !== -1) {
                    $out[] = ['t' => $m[1][0], 'b' => true];
                } elseif (isset($m[2]) && $m[2][1] !== -1) {
                    $out[] = ['t' => $m[2][0], 'i' => true];
                } else {
                    $href = SafeLink::clean($m[4][0] ?? '');
                    if ($href === null) {
                        throw new SiteRefused(__('A link must start with https://, http:// or mailto:.'));
                    }
                    $out[] = ['t' => $m[3][0], 'href' => $href];
                }
                $pos = $at + strlen($whole);
            }
        }
        if ($pos < strlen($line)) {
            $out[] = ['t' => substr($line, $pos)];
        }

        return array_values(array_filter($out, fn ($r) => ($r['t'] ?? '') !== ''));
    }
}
