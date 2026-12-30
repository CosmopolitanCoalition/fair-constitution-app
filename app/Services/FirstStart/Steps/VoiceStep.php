<?php

namespace App\Services\FirstStart\Steps;

use App\Services\Assistant\Voice\LanguageVoices;
use App\Services\Assistant\Voice\SpeechStyle;
use App\Services\FirstStart\FirstStartContext;
use App\Services\FirstStart\FirstStartStep;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Lane S1, step "voice" (The voice): the box's voices and speeds (SpeechStyle). Shown only after
 * "talk with me". The person's choice is SpeechStyle::savePerson. "Hear it" plays the sample through
 * POST /settings/voice-sounds/hear for a signed-in person, and POST /api/flows/first-start/speak before any
 * person exists.
 */
class VoiceStep implements FirstStartStep
{
    public function data(FirstStartContext $ctx): array
    {
        $mine = null;
        if ($ctx->hasPerson() && Schema::hasTable('node_choices')) {
            $p = app(SpeechStyle::class)->person((string) $ctx->userId());
            $mine = ['voice' => $p['voice'], 'speed' => $p['speed']];
        }

        // The voices to choose from speak English. Another language has one voice (LanguageVoices), so it is the only row.
        $english = LanguageVoices::english(app()->getLocale());

        return [
            'voices' => $english ? SpeechStyle::VOICES : [],
            'speeds' => array_map(fn ($k) => ['key' => $k, 'tempo' => SpeechStyle::tempo($k)], array_keys(SpeechStyle::SPEEDS)),
            'box_voice' => $english ? (string) config('assistant.voice.piper_voice', '') : (string) LanguageVoices::voiceFor(app()->getLocale()),
            'mine' => $mine,
        ];
    }

    public function rules(FirstStartContext $ctx): array
    {
        return [
            'voice' => ['present', 'nullable', Rule::in(SpeechStyle::voiceNames())],
            'speed' => ['required', Rule::in(array_keys(SpeechStyle::SPEEDS))],
        ];
    }

    public function apply(FirstStartContext $ctx, array $values): array
    {
        $voice = in_array($values['voice'] ?? null, SpeechStyle::voiceNames(), true) ? (string) $values['voice'] : null;
        $speed = isset(SpeechStyle::SPEEDS[$values['speed'] ?? '']) ? (string) $values['speed'] : 'normal';
        if ($ctx->hasPerson() && Schema::hasTable('node_choices')) {
            $style = app(SpeechStyle::class);
            $uid = (string) $ctx->userId();
            $style->savePerson($uid, $speed, $style->person($uid)['volume'], $voice);
        }

        return ['voice' => $voice, 'speed' => $speed, 'tempo' => SpeechStyle::tempo($speed)];
    }
}
