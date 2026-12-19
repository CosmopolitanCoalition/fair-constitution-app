<?php

namespace App\Services\Transcripts\Providers;

use App\Services\Integrations\Integrations;
use Illuminate\Support\Facades\Http;

/**
 * Work row W-0967. Translation through the public DeepL API shape: POST {base_url}/v2/translate
 * with a JSON body {"text": [...], "target_lang": "ES", "source_lang": "EN"}; the key goes in the
 * Authorization header as "DeepL-Auth-Key <key>"; the answer is {"translations": [{"text": ...}]},
 * one for each text, in the same order.
 */
class DeepLTranslation implements TranslationDriver
{
    /** Codes the service names in its own way. Every other code is its first part in capitals. */
    private const TARGETS = ['en' => 'EN-US', 'pt' => 'PT-PT', 'zh-Hans' => 'ZH-HANS', 'zh-Hant' => 'ZH-HANT'];

    public function id(): string
    {
        return 'deepl';
    }

    public static function code(string $locale, bool $target): string
    {
        if ($target && isset(self::TARGETS[$locale])) {
            return self::TARGETS[$locale];
        }

        return strtoupper(explode('-', $locale)[0]);
    }

    public function translate(array $lines, ?string $from, string $to, array $account, int $seconds): ?array
    {
        $base = rtrim((string) ($account['base_url'] ?? ''), '/');
        $key = (string) ($account['key'] ?? '');
        if ($lines === [] || $base === '' || $key === '' || ! Integrations::safeUrl($base)) {
            return null;
        }
        $body = ['text' => array_values($lines), 'target_lang' => self::code($to, true)];
        if ($from !== null && $from !== '' && $from !== 'auto') {
            $body['source_lang'] = self::code($from, false);
        }
        try {
            $res = Http::timeout($seconds)->withHeaders(['Authorization' => 'DeepL-Auth-Key '.$key])->acceptJson()->asJson()->post($base.'/v2/translate', $body);
        } catch (\Throwable) {
            return null;
        }
        $out = $res->successful() ? $res->json('translations') : null;
        if (! is_array($out) || count($out) !== count($lines)) {
            return null;
        }
        $texts = [];
        foreach ($out as $row) {
            if (! is_array($row) || ! is_string($row['text'] ?? null)) {
                return null;
            }
            $texts[] = $row['text'];
        }

        return $texts;
    }
}
