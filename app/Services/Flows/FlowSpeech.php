<?php

namespace App\Services\Flows;

use App\Services\Assistant\Voice\LanguageVoices;
use App\Services\Assistant\Voice\NoBoxVoice;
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
    /** The longest text of one call. The summary at the end of a guide names its acts, so it is longer than a caption (W-1024). */
    public const MAX_TEXT = 1200;

    /** The validation rules of a speak request. */
    public static function rules(): array
    {
        return [
            'text' => ['required_without:sample', 'nullable', 'string', 'max:'.self::MAX_TEXT],
            'sample' => ['sometimes', 'boolean'],
            'voice' => ['nullable', \Illuminate\Validation\Rule::in(SpeechStyle::voiceNames())],
            'lang' => ['nullable', 'string', 'max:16'],
        ];
    }

    /**
     * The WAV of a caption, or of the voice sample.
     *
     * W-0839: $lang is the language of the screens. English keeps the person's voice or the box's
     * own voice. Another language is said with the box voice of that language (LanguageVoices);
     * a language with no box voice throws NoBoxVoice, and the caller says so in plain words.
     */
    public function wav(?string $text, bool $sample, ?string $voice, ?string $lang = null): string
    {
        if ($sample) {
            return app(SpeechStyle::class)->hear($voice);
        }
        if (! LanguageVoices::english($lang)) {
            if (! LanguageVoices::has($lang)) {
                throw new NoBoxVoice(LanguageVoices::code($lang));
            }
            $voice = LanguageVoices::voiceFor($lang);
        }
        $tts = app()->bound(Synthesizer::class) ? app(Synthesizer::class) : new WyomingSpeech;
        if ($voice !== null && ! method_exists($tts, 'synthesizeVoice') && ! LanguageVoices::english($lang)) {
            // A speech service that cannot take a named voice would say the words in English.
            throw new NoBoxVoice(LanguageVoices::code($lang));
        }
        $text = trim((string) $text);
        $out = $voice !== null && method_exists($tts, 'synthesizeVoice') ? $tts->synthesizeVoice($text, $voice) : $tts->synthesize($text);

        return WavFile::bytes((string) $out['pcm'], (int) $out['rate'], (int) $out['width'], (int) $out['channels']);
    }
}
