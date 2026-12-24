<?php

namespace App\Services\Assistant\Voice;

/**
 * Work row W-0935 - the speech to text of live captions. A caption must show a few seconds after
 * the words, so the streaming service of this box (whisper-live, the one that shows the words while
 * a person talks to the assistant) is asked first. On a Raspberry Pi 5 it reads a short piece in
 * under one second; the exact service takes 7 to 8 seconds for the same piece.
 * The streaming service knows English only. For a speaker with another language, and when it does not answer, the
 * exact service is used. Both run on this box: the audio goes nowhere else.
 */
class CaptionSpeech implements Transcriber
{
    private readonly Transcriber $live;

    private readonly Transcriber $exact;

    public function __construct(?Transcriber $live = null, ?Transcriber $exact = null)
    {
        $this->live = $live ?? new WyomingSpeech((string) config('assistant.voice.live_host'), (int) config('assistant.voice.live_port'));
        $this->exact = $exact ?? new WyomingSpeech;
    }

    public function name(): string
    {
        return $this->live->name().', then '.$this->exact->name();
    }

    public function transcribe(string $pcm, int $rate, int $width, int $channels): string
    {
        if ((int) config('assistant.voice.live_port') > 0 && WyomingSpeech::hearingLanguage() === 'en' && str_starts_with((string) config('assistant.voice.language', 'en'), 'en')) {
            try {
                return $this->live->transcribe($pcm, $rate, $width, $channels);
            } catch (\RuntimeException) {
                // This box does not run the streaming service, or it stopped: the exact service reads the piece.
            }
        }

        return $this->exact->transcribe($pcm, $rate, $width, $channels);
    }
}
