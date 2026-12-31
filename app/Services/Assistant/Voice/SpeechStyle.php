<?php

namespace App\Services\Assistant\Voice;

use App\Services\Node\NodeChoices;
use Illuminate\Support\Facades\Schema;

/**
 * Lane voice-quality - how the assistant's speech sounds: the speaking rate, the speech volume and the voice.
 *
 * A room (the box in it) sets a speed and a speech volume. A person sets their own speed, volume and voice;
 * a person's choice wins over the room's. Nothing set means the box's own values (voice-assistant config).
 *
 * The reply to a voice request carries a "speech_style" field with the choices in force (AttachVoiceConfirm).
 * The room loop applies it at playback (voice-assistant/statecraft_voice/speechout.py).
 *
 * The speaking rate: wyoming-piper reads its length scale only from its command line at start
 * (wyoming_piper/handler.py: self.cli_args.length_scale). The Wyoming "synthesize" event carries the text
 * and the voice only. The rate the service starts with is VOICE_PIPER_LENGTH_SCALE (the compose file); a
 * change to it needs the speech service restarted. A person's or a room's speed is played by the room loop,
 * and by the browser for "Hear it", as a tempo change that keeps the pitch: base / length scale.
 *
 * The voices: wyoming-piper downloads a voice of its own list into its data folder the first time a request
 * names it (handler.py, ensure_voice_exists). The names below are in wyoming_piper/voices.json.
 */
class SpeechStyle
{
    /** The speed keys and their Piper length scale. A larger number speaks slower. */
    public const SPEEDS = ['slower' => 1.15, 'normal' => 1.0, 'quicker' => 0.88, 'quick' => 0.78];

    public const VOLUME_MIN = 50;

    public const VOLUME_MAX = 150;

    /**
     * Voices a box can get. quality "high" is clearer and needs more memory; "medium" runs on a small board.
     * mb: the download, from the size of the model file in wyoming_piper/voices.json.
     * Every voice here has a row in scripts/install/voice_licences.tsv (VoiceLicences): its licence lets anybody give copies away.
     * about: the key of the plain description in the English locale (c_personal.vsn_voice_<about>).
     */
    public const VOICES = [
        ['name' => 'en_US-ljspeech-high', 'language' => 'en_US', 'quality' => 'high', 'mb' => 114, 'about' => 'us_woman_reader'],
        ['name' => 'en_US-ryan-high', 'language' => 'en_US', 'quality' => 'high', 'mb' => 121, 'about' => 'us_man_clear'],
        ['name' => 'en_GB-cori-high', 'language' => 'en_GB', 'quality' => 'high', 'mb' => 114, 'about' => 'gb_woman_clear'],
        ['name' => 'en_US-ljspeech-medium', 'language' => 'en_US', 'quality' => 'medium', 'mb' => 63, 'about' => 'us_woman'],
        ['name' => 'en_US-ryan-medium', 'language' => 'en_US', 'quality' => 'medium', 'mb' => 63, 'about' => 'us_man'],
        ['name' => 'en_GB-northern_english_male-medium', 'language' => 'en_GB', 'quality' => 'medium', 'mb' => 63, 'about' => 'gb_man'],
        ['name' => 'en_GB-jenny_dioco-medium', 'language' => 'en_GB', 'quality' => 'medium', 'mb' => 63, 'about' => 'gb_woman'],
    ];

    /** The sentence "Hear it" says. */
    public const SAMPLE = 'Hello. This is how I sound when I answer you. Is this clear and easy to follow?';

    private static ?bool $roomColumns = null;

    public function __construct(private readonly NodeChoices $choices) {}

    /** @return list<string> */
    public static function voiceNames(): array
    {
        return array_column(self::VOICES, 'name');
    }

    /** The rate the node's speech service was started with (VOICE_PIPER_LENGTH_SCALE). */
    public static function baseLengthScale(): float
    {
        $b = (float) config('assistant.voice.piper_length_scale', 1.0);

        return $b >= 0.3 && $b <= 3.0 ? $b : 1.0;
    }

    /** The playback tempo of a speed against the node's service: above 1 is quicker. */
    public static function tempo(string $speed): float
    {
        return round(self::baseLengthScale() / (self::SPEEDS[$speed] ?? 1.0), 3);
    }

    /** True when the rooms carry a speed and a volume (the box ran its database update). */
    public static function roomsReady(): bool
    {
        return (self::$roomColumns ?? false) ?: (self::$roomColumns = Schema::hasTable('home_rooms') && Schema::hasColumn('home_rooms', 'speech_speed'));
    }

    /** Forgets the cached column check. Tests call it after they make the rooms table. */
    public static function forget(): void
    {
        self::$roomColumns = null;
    }

    /** @return array{speed: ?string, volume: ?int, voice: ?string} the person's own choices; null follows the room */
    public function person(string $userId): array
    {
        $v = Schema::hasTable('node_choices') ? ($this->choices->one($userId, 'voice') ?? []) : [];
        $speed = $v['speech_speed'] ?? null;
        $volume = $v['speech_volume'] ?? null;
        $voice = $v['speech_voice'] ?? null;

        return [
            'speed' => is_string($speed) && isset(self::SPEEDS[$speed]) ? $speed : null,
            'volume' => is_numeric($volume) ? $this->clampVolume((int) $volume) : null,
            'voice' => is_string($voice) && in_array($voice, self::voiceNames(), true) ? $voice : null,
        ];
    }

    /** Saves the person's own choices beside their other voice choices. */
    public function savePerson(string $userId, ?string $speed, ?int $volume, ?string $voice): void
    {
        $v = $this->choices->get($userId, 'voice') ?? [];
        $this->choices->put($userId, 'voice', [
            'speech_speed' => $speed !== null && isset(self::SPEEDS[$speed]) ? $speed : null,
            'speech_volume' => $volume !== null ? $this->clampVolume($volume) : null,
            'speech_voice' => $voice !== null && in_array($voice, self::voiceNames(), true) ? $voice : null,
        ] + $v);
    }

    /**
     * The speech_style field of one reply: the choices in force for the person in the room. Empty when
     * neither chose anything, so the box keeps its own values.
     *
     * @return array<string, mixed>
     */
    public function forReply(string $userId, ?object $room): array
    {
        $mine = $this->person($userId);
        $roomSpeed = $room !== null && self::roomsReady() && is_string($room->speech_speed ?? null) && isset(self::SPEEDS[$room->speech_speed]) ? $room->speech_speed : null;
        $roomVolume = $room !== null && self::roomsReady() && is_numeric($room->speech_volume ?? null) ? $this->clampVolume((int) $room->speech_volume) : null;
        $speed = $mine['speed'] ?? $roomSpeed;
        $volume = $mine['volume'] ?? $roomVolume;
        $out = [];
        if ($speed !== null) {
            $out += ['speed' => $speed, 'length_scale' => self::SPEEDS[$speed], 'base_length_scale' => self::baseLengthScale()];
        }
        if ($volume !== null) {
            $out['volume'] = $volume;
        }
        if ($mine['voice'] !== null) {
            $out['voice'] = $mine['voice'];
        }

        return $out;
    }

    /** What the settings page shows. @return array<string, mixed> */
    public function view(string $userId): array
    {
        return [
            'mine' => $this->person($userId),
            'speeds' => array_map(fn ($k) => ['key' => $k, 'tempo' => self::tempo($k)], array_keys(self::SPEEDS)),
            'voices' => self::VOICES,
            'box_voice' => (string) config('assistant.voice.piper_voice', ''),
            'volume' => ['min' => self::VOLUME_MIN, 'max' => self::VOLUME_MAX, 'default' => 100],
            'rooms_ready' => self::roomsReady(),
        ];
    }

    /**
     * The WAV bytes of the sample sentence in a voice (null: the box's own voice). The speed is not in the
     * bytes: the browser plays them at the tempo of the speed. A voice the service does not have yet is
     * downloaded by the service first, so the first "Hear it" of a voice can take a while.
     * The box's own voice speaks the language of the screens (LanguageVoices). The voices of VOICES speak English,
     * so one of them says the English sentence.
     */
    public function hear(?string $voice): string
    {
        $tts = app()->bound(Synthesizer::class) ? app(Synthesizer::class) : new WyomingSpeech;
        $named = method_exists($tts, 'synthesizeVoice');
        $own = $voice === null && $named ? LanguageVoices::voiceFor(app()->getLocale()) : null;
        $locale = $own !== null ? app()->getLocale() : (string) config('app.fallback_locale');
        $text = __(self::SAMPLE, [], $locale);
        $voice ??= $own;
        $out = $voice !== null && $named ? $tts->synthesizeVoice($text, $voice) : $tts->synthesize($text);

        return WavFile::bytes((string) $out['pcm'], (int) $out['rate'], (int) $out['width'], (int) $out['channels']);
    }

    private function clampVolume(int $v): int
    {
        return max(self::VOLUME_MIN, min(self::VOLUME_MAX, $v));
    }
}
