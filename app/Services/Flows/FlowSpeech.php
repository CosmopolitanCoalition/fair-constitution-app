<?php

namespace App\Services\Flows;

use App\Services\Assistant\Voice\LanguageVoices;
use App\Services\Assistant\Voice\NoBoxVoice;
use App\Services\Assistant\Voice\SpeechStyle;
use App\Services\Assistant\Voice\Synthesizer;
use App\Services\Assistant\Voice\WavFile;
use App\Services\Assistant\Voice\WyomingSpeech;
use Illuminate\Support\Facades\Cache;

/**
 * Lane GF1: the box's own voice for the captions of every guided flow (the first start's speak
 * endpoint, made general). Answers WAV bytes; throws when the box has no speech service, and the
 * caller answers 503 so the browser speaks with its own voice.
 */
class FlowSpeech
{
    /** The longest text of one call. The page sends a longer line in pieces (resources/js/firstStart/sound.js, W-1024). */
    public const MAX_TEXT = 400;

    /** The longest wait of a line for the line before it, in seconds. */
    public const WAIT = 60;

    /**
     * One line at a time for each run, and only the newest one waits. A person who goes on faster than the box
     * speaks asked for line after line; each held a worker of the web server until its sound was made, up to 94
     * seconds, and the clicks waited behind them (virtual PC, 2026-12-27). A line that a newer one replaced while
     * it waited is not made: null.
     *
     * @param  callable(): string  $make
     */
    public function turn(string $run, callable $make): ?string
    {
        $last = 'flow-speech:last:'.$run;
        $mine = (string) \Illuminate\Support\Str::uuid();
        Cache::put($last, $mine, 600);
        $lock = Cache::lock('flow-speech:turn:'.$run, 120);
        $until = microtime(true) + static::WAIT;
        while (! $lock->get()) {
            if (Cache::get($last) !== $mine || microtime(true) >= $until) {
                return null;
            }
            usleep(150_000);
        }
        try {
            return Cache::get($last) === $mine ? $make() : null;
        } finally {
            $lock->release();
        }
    }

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
            return $this->here($text, $sample, $voice, $lang);
        }
        $homes = app(\App\Services\Satellite\HomeSpeech::class);
        // A box with no speech service does not try its own first at each line: the other box answered the last one.
        if ($homes->first() && ($wav = $homes->ask((string) $text, $lang)) !== null) {
            return $wav;
        }
        try {
            return $this->here($text, $sample, $voice, $lang);
        } catch (\Throwable $e) {
            return $homes->ask((string) $text, $lang) ?? throw $e;
        }
    }

    /** The speech service of this box only. HomeSpeech answers another box with this, so a line never goes in a circle. */
    public function here(?string $text, bool $sample, ?string $voice, ?string $lang = null): string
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
