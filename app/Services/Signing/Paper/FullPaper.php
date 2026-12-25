<?php

namespace App\Services\Signing\Paper;

use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;

/**
 * Row W-1115: the PDF writer for every language: scripts/signing/paper.py with the Noto fonts of the image of
 * the app. It gives null when a letter has no font here, so no paper has an empty box in place of a letter.
 */
class FullPaper implements PaperWriter
{
    public function write(string $title, array $blocks): ?string
    {
        $process = new Process([(string) config('cga.signing_paper_python', 'python3'), base_path('scripts/signing/paper.py')], sys_get_temp_dir(), ['XDG_CACHE_HOME' => sys_get_temp_dir()],
            (string) json_encode(['title' => $title, 'lang' => str_replace('_', '-', app()->getLocale()), 'blocks' => $blocks], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            (float) config('cga.signing_paper_seconds', 180));
        try {
            $process->run();
        } catch (ExceptionInterface) {
            return null;
        }

        return $process->isSuccessful() && str_starts_with($process->getOutput(), '%PDF') ? $process->getOutput() : null;
    }
}
