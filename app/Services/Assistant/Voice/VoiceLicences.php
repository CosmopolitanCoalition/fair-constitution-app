<?php

namespace App\Services\Assistant\Voice;

/**
 * Which voices Statecraft may give away. The list is scripts/install/voice_licences.tsv: one row for each voice
 * with the licence of its recordings, the page that states it and the voice it was built on. The installer reads
 * the same file, so an install image with a voice off the list is not made (scripts/install/usb/build-usb.sh).
 */
final class VoiceLicences
{
    public const FILE = 'scripts/install/voice_licences.tsv';

    /**
     * Voices Statecraft gave out before and does not use any more: their terms do not let everybody pass them on,
     * or nobody states the terms. A display can still hold the file. The assistant does not speak with it.
     */
    private const WITHDRAWN = '/^(en_US-lessac|en_GB-alan|ar_JO-kareem|cy_GB-gwryw_gogleddol|da_DK-talesyntese|it_IT-riccardo|ka_GE-natia|zh_CN-huayan)-/';

    public static function withdrawn(string $voice): bool
    {
        return preg_match(self::WITHDRAWN, $voice) === 1;
    }

    /** @return array<string, array{licence: string, source: string, built_on: string}> by voice name */
    public static function rows(): array
    {
        $out = [];
        foreach (file(base_path(self::FILE), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            if ($line[0] === '#') {
                continue;
            }
            $c = explode("\t", rtrim($line, "\r"));
            $out[$c[0]] = ['licence' => $c[1] ?? '', 'source' => $c[2] ?? '', 'built_on' => $c[3] ?? ''];
        }

        return $out;
    }
}
