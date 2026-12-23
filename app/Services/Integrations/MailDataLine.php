<?php

namespace App\Services\Integrations;

/**
 * W-0568: a mail server line that also reads a counted block of bytes. IMAP sends each message that way.
 */
interface MailDataLine extends MailLine
{
    /** Reads exactly this many bytes, or null when the server closed or stopped before the end. */
    public function readBytes(int $count): ?string;

    /** Sets how long one answer may take, in seconds. */
    public function patience(int $seconds): void;
}
