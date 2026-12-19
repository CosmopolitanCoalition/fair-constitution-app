<?php

namespace App\Services\Transcripts\Providers;

use App\Services\Integrations\Integrations;
use Illuminate\Support\Facades\Http;

/**
 * Work row W-0967. Speech to text through a service with the public OpenAI audio API shape:
 * POST {endpoint}/audio/transcriptions, a multipart form with `file`, `model`, an optional
 * `language` and `response_format=json`; the key goes in the Authorization header as a bearer
 * token; the answer is a JSON object with `text`. Other services copy this shape, so the owner
 * gives the endpoint and the model name with the key.
 */
class OpenAiSpeech implements SpeechProvider
{
    public function id(): string
    {
        return 'openai-audio';
    }

    public function transcribe(string $wav, ?string $language, array $account, int $seconds): ?array
    {
        $endpoint = rtrim((string) ($account['endpoint'] ?? ''), '/');
        $key = (string) ($account['key'] ?? '');
        if ($endpoint === '' || $key === '' || ! Integrations::safeUrl($endpoint)) {
            return null;
        }
        $fields = ['model' => (string) $account['model'], 'response_format' => 'json'];
        if ($language !== null && preg_match('/^[a-z]{2,3}$/', $language)) {
            $fields['language'] = $language;
        }
        try {
            $res = Http::timeout($seconds)->withToken($key)->acceptJson()
                ->attach('file', $wav, 'piece.wav', ['Content-Type' => 'audio/wav'])
                ->post($endpoint.'/audio/transcriptions', $fields);
        } catch (\Throwable) {
            return null;
        }
        if (! $res->successful() || ! is_string($res->json('text'))) {
            return null;
        }

        return ['text' => trim((string) $res->json('text')), 'language' => is_string($res->json('language')) && preg_match('/^[a-z]{2,3}$/', $res->json('language')) ? (string) $res->json('language') : null];
    }
}
