<?php

namespace App\Services\Transcripts;

use App\Services\Credentials\ServiceUses;
use App\Services\Integrations\Integrations;
use App\Services\Messages\Translation\MessageTranslateEngines;
use App\Services\Transcripts\Providers\DeepLTranslation;
use App\Services\Transcripts\Providers\OpenAiSpeech;
use App\Services\Transcripts\Providers\SpeechProvider;
use App\Services\Transcripts\Providers\TranslationDriver;
use Illuminate\Support\Facades\DB;

/**
 * Work row W-0967. The outside accounts a transcript may use. They are connections of the person
 * who turned the transcript on, saved on the Connections page ("Speech to text account",
 * "Translation account"). The credential is opened from the owner's vault at the moment of a call
 * (Integrations::load, CredentialAccess). With no saved connection no outside service is called.
 */
class TranscriptAccounts
{
    public const SPEECH = 'speech_to_text';

    public const TRANSLATION = 'translation';

    public function __construct(private readonly Integrations $integrations) {}

    /** True when the person saved a connection of this kind. Nothing is opened. */
    public function saved(?string $userId, string $kind): bool
    {
        if ($userId === null) {
            return false;
        }

        return (bool) rescue(fn () => DB::table('user_integrations')->where('user_id', $userId)->where('provider', $kind)->where('enabled', true)->exists(), false, false);
    }

    /** @return array{endpoint: string, model: string, key: string}|null */
    public function speech(?string $userId): ?array
    {
        $c = $userId === null ? null : rescue(fn () => $this->integrations->load($userId, self::SPEECH, ServiceUses::CONNECT), null, false);
        if (! $c || empty($c['config']['endpoint']) || empty($c['config']['model']) || empty($c['secret'])) {
            return null;
        }

        return ['endpoint' => (string) $c['config']['endpoint'], 'model' => (string) $c['config']['model'], 'key' => (string) $c['secret']];
    }

    /** @return array{base_url: string, key: string}|null */
    public function translation(?string $userId): ?array
    {
        $c = $userId === null ? null : rescue(fn () => $this->integrations->load($userId, self::TRANSLATION, ServiceUses::CONNECT), null, false);
        if (! $c || empty($c['config']['base_url']) || empty($c['secret'])) {
            return null;
        }

        return ['base_url' => (string) $c['config']['base_url'], 'key' => (string) $c['secret']];
    }

    /**
     * The person's own model for a translation or a summary: the local model first, then the key
     * model. For private text only a local model on the box or the home network counts.
     *
     * @return array{endpoint: string, model: string, key: string, source: string}|null
     */
    public function model(?string $userId, bool $private, bool $localOnly = false): ?array
    {
        if ($userId === null) {
            return null;
        }
        $local = rescue(fn () => $this->integrations->load($userId, 'local_model', ServiceUses::CONNECT), null, false);
        if ($local && ! empty($local['config']['endpoint']) && ! empty($local['config']['model'])
            && (! $private || MessageTranslateEngines::onNode((string) $local['config']['endpoint']))) {
            return ['endpoint' => (string) $local['config']['endpoint'], 'model' => (string) $local['config']['model'], 'key' => (string) ($local['secret'] ?? ''), 'source' => 'self_hosted'];
        }
        if ($private || $localOnly) {
            return null;
        }
        $own = rescue(fn () => $this->integrations->load($userId, 'model', ServiceUses::CONNECT), null, false);
        if ($own && ! empty($own['config']['endpoint']) && ! empty($own['config']['model']) && ! empty($own['secret'])) {
            return ['endpoint' => (string) $own['config']['endpoint'], 'model' => (string) $own['config']['model'], 'key' => (string) $own['secret'], 'source' => 'own_key'];
        }

        return null;
    }

    public function speechDriver(): SpeechProvider
    {
        return app(OpenAiSpeech::class);
    }

    public function translationDriver(): TranslationDriver
    {
        return app(DeepLTranslation::class);
    }
}
