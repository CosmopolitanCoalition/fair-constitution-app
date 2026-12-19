<?php

namespace App\Services\Transcripts\Providers;

/**
 * Work row W-0967. One outside speech-to-text service. A driver is called only with an account
 * the owner entered (TranscriptAccounts opens the credential at the moment of the call).
 */
interface SpeechProvider
{
    /** The short name kept with each line this driver made. */
    public function id(): string;

    /**
     * The text of one WAV piece, or null when the service gave no usable answer.
     *
     * @param  array{endpoint: string, model: string, key: string}  $account
     * @return array{text: string, language: ?string}|null
     */
    public function transcribe(string $wav, ?string $language, array $account, int $seconds): ?array;
}
