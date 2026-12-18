<?php

namespace App\Services\Flows;

use App\Services\Assistant\Voice\SpeechStyle;
use App\Services\Assistant\Voice\Synthesizer;
use App\Services\Assistant\Voice\WavFile;
use App\Services\Assistant\Voice\WyomingSpeech;

/**
 * Lane GF1: the box's own voice for the captions of every guided flow (the first start's speak
 * endpoint, made general). Answers WAV bytes; throws when the box has no speech service, and the
 * caller answers 503 so the browser speaks with its own voice.
 */
class FlowSpeech
{
    public const MAX_TEXT = 400;

    /** The validation rules of a speak request. */
    public static function rules(): array
    {
        return [
            'text' => ['required_without:sample', 'nullable', 'string', 'max:'.self::MAX_TEXT],
            'sample' => ['sometimes', 'boolean'],
            'voice' => ['nullable', \Illuminate\Validation\Rule::in(SpeechStyle::voiceNames())],
        ];
    }

    /** The WAV of a caption, or of the voice sample. */
    public function wav(?string $text, bool $sample, ?string $voice): string
    {
        if ($sample) {
            return app(SpeechStyle::class)->hear($voice);
        }
        $tts = app()->bound(Synthesizer::class) ? app(Synthesizer::class) : new WyomingSpeech;
        $text = trim((string) $text);
        $out = $voice !== null && method_exists($tts, 'synthesizeVoice') ? $tts->synthesizeVoice($text, $voice) : $tts->synthesize($text);

        return WavFile::bytes((string) $out['pcm'], (int) $out['rate'], (int) $out['width'], (int) $out['channels']);
    }
}
