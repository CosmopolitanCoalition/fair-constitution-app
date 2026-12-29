<?php

namespace App\Services\Assistant\Voice;

use App\Support\ReaderLanguage;
use RuntimeException;

/**
 * W-0551 - a client of the two local voice services in the Wyoming protocol: speech to text
 * (Whisper) and text to speech (Piper). The same protocol the room loop uses in
 * voice-assistant/statecraft_voice/wyoming.py. Each message is one JSON line, then its data and
 * its audio bytes. Nothing is written to disk here. Both services run on the CPU.
 */
class WyomingSpeech implements Synthesizer, Transcriber
{
    /** Another speech to text service of this box can be named (CaptionSpeech). Without one: the service of the settings. */
    public function __construct(private readonly ?string $sttHost = null, private readonly ?int $sttPort = null) {}

    public function name(): string
    {
        return 'whisper at '.($this->sttHost ?? config('assistant.voice.whisper_host')).':'.($this->sttPort ?? config('assistant.voice.whisper_port'));
    }

    /**
     * Lane reader-language: the languages the speech to text of the box (Whisper) hears, by the first
     * part of the language code.
     */
    public const HEARS = ['af', 'am', 'ar', 'az', 'be', 'bg', 'bn', 'bs', 'ca', 'cs', 'cy', 'da', 'de', 'el', 'en', 'es', 'et', 'eu', 'fa', 'fi',
        'fr', 'gl', 'gu', 'ha', 'he', 'hi', 'hr', 'hu', 'hy', 'id', 'is', 'it', 'ja', 'jv', 'ka', 'kk', 'km', 'kn', 'ko', 'lo', 'lt', 'lv', 'mk',
        'ml', 'mn', 'mr', 'ms', 'my', 'ne', 'nl', 'no', 'pa', 'pl', 'ps', 'pt', 'ro', 'ru', 'sd', 'si', 'sk', 'sl', 'so', 'sq', 'sr', 'sv', 'sw',
        'ta', 'te', 'tg', 'th', 'tk', 'tl', 'tr', 'uk', 'ur', 'uz', 'vi', 'yo', 'zh'];

    /**
     * The language sent to speech to text: the language in use (of the person who speaks) when the
     * engine hears it, else the VOICE_LANGUAGE setting of the box. The setting is the fallback only.
     * A recording whose language is known (a meeting, the English test phrases) names it in the setting
     * assistant.voice.named_language for the time of the call. That name wins over the language of the process.
     */
    public static function hearingLanguage(?string $locale = null): string
    {
        $named = $locale === null ? trim((string) config('assistant.voice.named_language', '')) : '';
        if ($named !== '') {
            return $named;
        }
        $code = ReaderLanguage::speechCode($locale);
        $code = ['nb' => 'no', 'nn' => 'no', 'fil' => 'tl'][$code] ?? $code;

        return in_array($code, self::HEARS, true) ? $code : (string) config('assistant.voice.language', 'en');
    }

    public function transcribe(string $pcm, int $rate, int $width, int $channels): string
    {
        $s = $this->open($this->sttHost ?? (string) config('assistant.voice.whisper_host'), $this->sttPort ?? (int) config('assistant.voice.whisper_port'));
        try {
            $format = ['rate' => $rate, 'width' => $width, 'channels' => $channels];
            $this->send($s, 'transcribe', ['language' => $this->sttHost === null ? self::hearingLanguage() : (string) config('assistant.voice.language', 'en')]);
            $this->send($s, 'audio-start', $format);
            // One second of audio in each chunk.
            $step = max(1, $rate * $width * $channels);
            for ($i = 0; $i < strlen($pcm); $i += $step) {
                $this->send($s, 'audio-chunk', $format, substr($pcm, $i, $step));
            }
            $this->send($s, 'audio-stop');
            while (true) {
                [$type, $data] = $this->read($s);
                if ($type === null) {
                    throw new RuntimeException(__('The speech to text service closed the connection.'));
                }
                if ($type === 'transcript') {
                    return trim((string) ($data['text'] ?? ''));
                }
            }
        } finally {
            fclose($s);
        }
    }

    public function synthesize(string $text): array
    {
        return $this->synthesizeVoice($text, null);
    }

    /**
     * Lane satellite-node (W-0726): says the text with a named voice, or with the service's own voice when the name is null.
     *
     * @return array{pcm: string, rate: int, width: int, channels: int}
     */
    public function synthesizeVoice(string $text, ?string $voice): array
    {
        $s = $this->open((string) config('assistant.voice.piper_host'), (int) config('assistant.voice.piper_port'));
        $pcm = '';
        $format = null;
        try {
            $data = ['text' => $text];
            if ($voice !== null && $voice !== '') {
                $data['voice'] = ['name' => $voice];
            }
            $this->send($s, 'synthesize', $data);
            while (true) {
                [$type, $data, $payload] = $this->read($s);
                if ($type === null || $type === 'audio-stop') {
                    break;
                }
                if ($type === 'audio-start') {
                    $format = $data;
                } elseif ($type === 'audio-chunk') {
                    $pcm .= $payload;
                    $format = $format ?? $data;
                }
            }
        } finally {
            fclose($s);
        }
        if ($pcm === '') {
            throw new RuntimeException(__('The speech output service returned no audio.'));
        }

        return ['pcm' => $pcm, 'rate' => (int) ($format['rate'] ?? 22050), 'width' => (int) ($format['width'] ?? 2), 'channels' => (int) ($format['channels'] ?? 1)];
    }

    /**
     * @return resource
     *
     * @throws SpeechNotListening when no connection can be made
     */
    private function open(string $host, int $port)
    {
        $s = @stream_socket_client('tcp://'.$host.':'.$port, $errno, $error, (float) config('assistant.voice.connect_s', 3));
        if ($s === false) {
            throw SpeechNotListening::at($host, $port);
        }
        SpeechNotListening::clear($host, $port);
        stream_set_timeout($s, 120);

        return $s;
    }

    /** @param  resource  $s */
    private function send($s, string $type, array $data = [], string $payload = ''): void
    {
        $head = ['type' => $type, 'data' => (object) $data];
        if ($payload !== '') {
            $head['payload_length'] = strlen($payload);
        }
        $bytes = json_encode($head)."\n".$payload;
        while ($bytes !== '') {
            $n = fwrite($s, $bytes);
            if ($n === false || $n === 0) {
                throw new RuntimeException(__('The speech service stopped reading.'));
            }
            $bytes = substr($bytes, $n);
        }
    }

    /**
     * @param  resource  $s
     * @return array{0: ?string, 1: array<string, mixed>, 2: string}
     */
    private function read($s): array
    {
        $line = fgets($s);
        if ($line === false) {
            return [null, [], ''];
        }
        $head = json_decode($line, true);
        if (! is_array($head)) {
            throw new RuntimeException(__('The speech service sent a line that is not JSON.'));
        }
        $data = is_array($head['data'] ?? null) ? $head['data'] : [];
        if (! empty($head['data_length'])) {
            $data = array_merge($data, json_decode($this->exact($s, (int) $head['data_length']), true) ?: []);
        }
        $payload = ! empty($head['payload_length']) ? $this->exact($s, (int) $head['payload_length']) : '';

        return [isset($head['type']) ? (string) $head['type'] : null, $data, $payload];
    }

    /** @param  resource  $s */
    private function exact($s, int $n): string
    {
        $buf = '';
        while (strlen($buf) < $n) {
            $chunk = fread($s, $n - strlen($buf));
            if ($chunk === false || $chunk === '') {
                throw new RuntimeException(__('The speech service stopped in the middle of a message.'));
            }
            $buf .= $chunk;
        }

        return $buf;
    }
}
