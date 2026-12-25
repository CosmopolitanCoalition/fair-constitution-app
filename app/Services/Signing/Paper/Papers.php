<?php

namespace App\Services\Signing\Paper;

use RuntimeException;

/**
 * Row W-1115: an agreement, a contract or a version of a document as a PDF.
 *
 * A paper is plain data: 'title', 'facts' (list of [label, value]) and 'sections' (list of
 * ['heading' => ?string, 'body' => string]). The body is written letter for letter. With a list of signers the
 * paper ends with one page of places to sign. Each place is a text mark that the paid DocuSeal reads and takes away.
 *
 * FullPaper writes every letter of every language. A box whose image is older has no fonts: the built-in writer
 * still writes a text in Western European letters there.
 */
final class Papers
{
    /** What the paid DocuSeal reads as a mark. A text that holds it cannot go there as a whole. */
    public const MARK = '{{';

    public function __construct(private readonly FullPaper $full, private readonly PlainPaper $plain) {}

    /**
     * The bytes of the PDF. Throws RuntimeException with one plain sentence when the box cannot write the text.
     *
     * @param  array{title: string, facts: list<array{0: string, 1: string}>, sections: list<array{heading: ?string, body: string}>}  $paper
     * @param  list<string>  $signers  the names of the people who sign on the paper itself
     */
    public function write(array $paper, array $signers = []): string
    {
        $blocks = self::blocks($paper, $signers);

        return $this->full->write($paper['title'], $blocks) ?? $this->plain->write($paper['title'], $blocks)
            ?? throw new RuntimeException(__('This box cannot write the letters of this text as a PDF yet. The owner of the box updates the box first.'));
    }

    /** @return list<array{style: string, text?: string, gap?: int}> */
    public static function blocks(array $paper, array $signers = []): array
    {
        $out = [['style' => 'title', 'text' => self::line($paper['title']), 'gap' => 10]];
        foreach ($paper['facts'] as [$label, $value]) {
            $out[] = ['style' => 'fact', 'text' => self::line($label.': '.$value), 'gap' => 2];
        }
        $out[] = ['style' => 'fact', 'text' => '', 'gap' => 4];
        foreach ($paper['sections'] as $s) {
            if (trim((string) $s['heading']) !== '') {
                $out[] = ['style' => 'heading', 'text' => self::line((string) $s['heading']), 'gap' => 4];
            }
            foreach (preg_split('/\r\n|\r|\n/', (string) $s['body']) ?: [] as $line) {
                $out[] = ['style' => 'body', 'text' => self::line($line), 'gap' => 0];
            }
        }
        if ($signers !== []) {
            $out[] = ['style' => 'page'];
            $out[] = ['style' => 'heading', 'text' => __('Signatures'), 'gap' => 10];
            foreach (array_values($signers) as $i => $name) {
                $role = SignatureSheet::role($i + 1);
                $out[] = ['style' => 'body', 'text' => self::line($name), 'gap' => 2];
                $out[] = ['style' => 'mark', 'text' => '{{'.SignatureSheet::signatureField($i + 1).';role='.$role.';type=signature;width=220;height=46}}', 'gap' => 46];
                $out[] = ['style' => 'mark', 'text' => '{{Date '.($i + 1).';role='.$role.';type=datenow;width=120;height=16}}', 'gap' => 28];
            }
        }

        return $out;
    }

    /** One line with no control letter. A tab stays a space. */
    private static function line(string $text): string
    {
        return (string) preg_replace('/[\x00-\x1F\x7F]/u', ' ', $text);
    }
}
