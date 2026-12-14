<?php

namespace App\Services\Media\Recording;

/**
 * Lane raw-recording (W-0635). The speech-to-text program of this node.
 *
 * The program runs on the node, so no recording leaves it. The default is whisper-cli, the
 * command line program of whisper.cpp, which runs on a Raspberry Pi. The node operator installs
 * it and one model file, and may name another program that takes the same options:
 *
 *   CGA_MEDIA_STT_PROGRAM   the bare program name (default whisper-cli)
 *   CGA_MEDIA_STT_MODEL     the full path of the model file
 *
 * The worker page names the program, and says when it is missing. No model is part of the app.
 */
final class SpeechToText
{
    public const DEFAULT_PROGRAM = 'whisper-cli';

    /** The bare name of the program. A name with a folder or a space in it is not used. */
    public static function program(): string
    {
        $name = trim((string) \App\Services\Media\Worker\MediaWorkerEnv::get('CGA_MEDIA_STT_PROGRAM', ''));

        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $name) ? $name : self::DEFAULT_PROGRAM;
    }

    /** The path of the model file, or null when none is set or the file is not there. */
    public static function model(): ?string
    {
        $path = trim((string) \App\Services\Media\Worker\MediaWorkerEnv::get('CGA_MEDIA_STT_MODEL', ''));

        return $path !== '' && is_file($path) ? $path : null;
    }

    /**
     * The arguments for one chunk. The program writes its lines as JSON to $outBase.json.
     *
     * @return list<string>
     */
    public static function argv(string $model, string $wav, string $outBase, string $lang, int $threads): array
    {
        return [
            self::program(), '-m', $model, '-f', $wav, '-l', $lang === '' ? 'auto' : $lang,
            '-t', (string) max(1, $threads), '-oj', '-of', $outBase, '-np',
        ];
    }
}
