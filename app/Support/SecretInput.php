<?php

namespace App\Support;

/**
 * W-0824, W-0539 - a key that arrives on standard input, for the commands that put a key into the
 * store of this box without a page (mesh:dns-token, node:tunnel-token-in). The value comes by a
 * pipe from the machine that holds it, so it is on no command line, in no shell history and in no
 * process list. It is never printed.
 */
class SecretInput
{
    /** The most bytes one key may have. */
    public const MAX_BYTES = 8192;

    /** True when a person would type the value at a terminal. The commands refuse that: a pipe is the way. */
    public function isTerminal(): bool
    {
        return defined('STDIN') && function_exists('posix_isatty') && @posix_isatty(STDIN);
    }

    /** What came in, without the line end. An empty text when nothing came. */
    public function read(): string
    {
        $in = @fopen('php://stdin', 'r');
        if ($in === false) {
            return '';
        }
        $text = (string) stream_get_contents($in, self::MAX_BYTES + 1);
        fclose($in);

        return strlen($text) > self::MAX_BYTES ? '' : trim($text);
    }
}
