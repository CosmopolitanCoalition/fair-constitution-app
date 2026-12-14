<?php

namespace App\Services\Integrations;

/**
 * Lane setup-recipes (W-0561). One line-based conversation with a mail server. The real line is a
 * socket (SocketMailLine). A test gives a scripted line, so no mail server is needed to prove the check.
 */
interface MailLine
{
    /** Sends one command. The line end is added here. */
    public function send(string $line): void;

    /** Reads one answer line without its line end, or null when the server closed or did not answer in time. */
    public function read(): ?string;

    /** Turns on encryption on a plain line after the server agreed to STARTTLS. False when it fails. */
    public function startTls(): bool;

    public function close(): void;
}
