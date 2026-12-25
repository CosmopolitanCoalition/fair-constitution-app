<?php

namespace App\Services\Signing\Paper;

use App\Services\Media\Decks\BuiltInDeckPdf;
use Illuminate\Support\Str;

/**
 * Row W-1115: the signature sheet of the free DocuSeal. The free edition signs a template only, and it takes a
 * new template by hand only. So the owner uploads this one page to DocuSeal one time. For each document the app
 * then fills in the title and the SHA-256 of the PDF, and the names of the people who sign.
 *
 * The page and the places on it are made here from the same numbers. arrange() gives DocuSeal the places, so
 * nobody draws them by hand. This page has ten rows, so ten people is the most for one document.
 */
final class SignatureSheet
{
    /** The most people who sign one document. */
    public const PEOPLE = 10;

    /** The name of the file. DocuSeal names the template and its page after it, and the app knows its sheet by it. */
    public const FILE = 'statecraft-signature-sheet';

    /** The mark on a template whose places the app has set. A new layout gets a new number. */
    public const MARK = 'statecraft-signature-sheet-1';

    /** The fields of the document. They belong to the first signer, who cannot change them. */
    private const DOCUMENT = ['Document' => [54, 92, 487, 30], 'File SHA-256' => [54, 140, 487, 16], 'Request' => [54, 172, 487, 16]];

    private const FIRST_ROW = 206;

    private const ROW = 60;

    public static function role(int $number): string
    {
        return 'Signer '.$number;
    }

    public static function signatureField(int $number): string
    {
        return 'Signature '.$number;
    }

    /** The empty page as a PDF. Its words are in the language of the reader when the standard fonts hold them, else in English. */
    public static function pdf(): string
    {
        $w = fn (string $text) => BuiltInDeckPdf::latin(__($text)) ?? $text;
        $out = PdfFile::text('F2', 18, 54, PdfFile::H - 62, $w('Signature sheet'));
        $labels = ['Document' => $w('Document'), 'File SHA-256' => $w('SHA-256 of the PDF of the document'), 'Request' => $w('Number of the request')];
        foreach (self::DOCUMENT as $name => [$x, $y, $width, $height]) {
            $out .= PdfFile::text('F1', 8, $x, PdfFile::H - $y + 4, $labels[$name]).self::rule($x, $y + $height, $width);
        }
        for ($i = 0; $i < self::PEOPLE; $i++) {
            $y = self::FIRST_ROW + $i * self::ROW;
            $out .= PdfFile::text('F1', 8, 54, PdfFile::H - $y - 6, ($i + 1).'. '.$w('Name')).PdfFile::text('F1', 8, 270, PdfFile::H - $y - 6, $w('Signature')).PdfFile::text('F1', 8, 460, PdfFile::H - $y - 6, $w('Date'))
                .self::rule(54, $y + self::ROW - 4, 487);
        }

        return PdfFile::make($w('Signature sheet'), [$out]);
    }

    /**
     * What DocuSeal needs to know about the uploaded page: the roles and the places.
     *
     * @return array{external_id: string, submitters: list<array{name: string, uuid: string}>, fields: list<array<string, mixed>>}
     */
    public static function arrange(string $attachment): array
    {
        $people = array_map(fn ($n) => ['name' => self::role($n), 'uuid' => (string) Str::uuid()], range(1, self::PEOPLE));
        $fields = [];
        $add = function (string $name, string $type, int $signer, array $box, bool $readonly, int $size) use (&$fields, $people, $attachment) {
            [$x, $y, $w, $h] = $box;
            $fields[] = ['uuid' => (string) Str::uuid(), 'submitter_uuid' => $people[$signer - 1]['uuid'], 'name' => $name, 'type' => $type, 'required' => ! $readonly, 'readonly' => $readonly,
                'preferences' => $type === 'signature' ? (object) [] : ['font_size' => $size],
                'areas' => [['x' => $x / PdfFile::W, 'y' => $y / PdfFile::H, 'w' => $w / PdfFile::W, 'h' => $h / PdfFile::H, 'attachment_uuid' => $attachment, 'page' => 0]]];
        };
        foreach (self::DOCUMENT as $name => $box) {
            $add($name, 'text', 1, $box, true, $name === 'Document' ? 11 : 9);
        }
        for ($n = 1; $n <= self::PEOPLE; $n++) {
            $y = self::FIRST_ROW + ($n - 1) * self::ROW;
            $add('Name '.$n, 'text', $n, [54, $y + 10, 205, 26], true, 10);
            $add('Paper '.$n, 'text', $n, [54, $y + 38, 205, 14], true, 5);
            $add(self::signatureField($n), 'signature', $n, [270, $y + 10, 180, 42], false, 0);
            $add('Date '.$n, 'date', $n, [460, $y + 10, 81, 20], true, 10);
        }

        return ['external_id' => self::MARK, 'submitters' => $people, 'fields' => $fields];
    }

    /** The values of one signer. The first one carries the fields of the document too. */
    public static function values(int $number, string $name, string $title, string $sha256, string $request): array
    {
        return ($number === 1 ? ['Document' => mb_substr($title, 0, 180), 'File SHA-256' => $sha256, 'Request' => $request] : [])
            + ['Name '.$number => mb_substr($name, 0, 120), 'Paper '.$number => $sha256, 'Date '.$number => '{{date}}'];
    }

    private static function rule(float $x, float $y, float $width): string
    {
        return sprintf("0.6 G %.2F %.2F m %.2F %.2F l S\n", $x, PdfFile::H - $y, $x + $width, PdfFile::H - $y);
    }
}
