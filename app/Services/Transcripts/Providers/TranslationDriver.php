<?php

namespace App\Services\Transcripts\Providers;

/**
 * Work row W-0967. One outside translation service. A driver is called only with an account the
 * owner entered.
 */
interface TranslationDriver
{
    public function id(): string;

    /**
     * The lines in the target language, one for each line given, or null.
     *
     * @param  list<string>  $lines
     * @param  array{base_url: string, key: string}  $account
     * @return list<string>|null
     */
    public function translate(array $lines, ?string $from, string $to, array $account, int $seconds): ?array;
}
