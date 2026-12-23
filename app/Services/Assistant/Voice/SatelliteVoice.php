<?php

namespace App\Services\Assistant\Voice;

use App\Services\Devices\DeviceIdentity;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane voice-satellite (W-0726). The node side of a voice satellite.
 *
 * A voice satellite is a small board that runs only the wake word. It records the request and sends
 * the audio to the node in pieces of a bounded size. The node joins the pieces, turns them into text
 * with its own speech to text, answers through the same voice path as a full room box, and turns the
 * answer into speech with its own text to speech when the board asks for it.
 *
 * Only a key of a paired device is taken. The device must still be paired, and a room the board
 * names must be the room the device was paired for. The pieces of a request stay in the cache only
 * until the request is sent, or until chunk_keep_s runs out. The joined audio lives in memory for
 * one request. Nothing here writes audio to a table or a file.
 */
class SatelliteVoice
{
    /** The failure sentences a board keeps as sound files, so it can say them when the node is slow or gone. */
    public const STORED_SENTENCES = ['node_down', 'key_refused', 'server_error'];

    /** Whether device_pairings has satellite_at. Read once for each instance. */
    private ?bool $hasSeenColumn = null;

    public function __construct(private readonly DeviceIdentity $identity) {}

    /** @return array{chunk_max_bytes: int, max_seconds: int, rates: list<int>, chunk_keep_s: int, speak_max_chars: int, reply_max_bytes: int} */
    public function bounds(): array
    {
        $c = (array) config('assistant.satellite', []);
        $rates = array_values(array_filter(array_map('intval', explode(',', (string) ($c['rates'] ?? '16000'))), fn ($r) => $r >= 8000 && $r <= 48000));

        return [
            'chunk_max_bytes' => max(2048, (int) ($c['chunk_max_bytes'] ?? 65536)),
            'max_seconds' => max(1, (int) ($c['max_seconds'] ?? 60)),
            'rates' => $rates !== [] ? $rates : [16000],
            'chunk_keep_s' => max(5, (int) ($c['chunk_keep_s'] ?? 60)),
            'speak_max_chars' => max(50, (int) ($c['speak_max_chars'] ?? 1200)),
            'reply_max_bytes' => max(65536, (int) ($c['reply_max_bytes'] ?? 8388608)),
        ];
    }

    /**
     * The paired device behind the key, or the reason it is refused.
     * "pair": the key is not the key of a paired device. "room": the board names another room.
     *
     * @return array{0: ?object, 1: ?string}
     */
    public function device(string $userId, string $apiKeyId, ?string $claimedRoom): array
    {
        $row = $this->identity->ofKey($apiKeyId);
        if ($row === null || (string) $row->status !== 'paired' || (string) $row->user_id !== $userId) {
            return [null, 'pair'];
        }
        $claimed = trim((string) $claimedRoom);
        if ($claimed !== '') {
            $room = $this->roomName($userId, $apiKeyId, $row);
            if ($room === null || mb_strtolower($room) !== mb_strtolower($claimed)) {
                return [null, 'room'];
            }
        }

        return [$row, null];
    }

    /** The room the device was paired for: its room in the household's rooms, else the room name set at pairing. */
    public function roomName(string $userId, string $apiKeyId, object $row): ?string
    {
        $home = rescue(fn () => app(VoiceConfirm::class)->roomOfKey($userId, $apiKeyId), null, false);
        $name = $home !== null ? (string) ($home->name ?? '') : (string) ($row->room ?? '');

        return trim($name) !== '' ? trim($name) : null;
    }

    /** Marks the device as a satellite. Written at most once a minute. */
    public function seen(object $row): void
    {
        // The column check is read once for each instance: the audio route calls this for every piece.
        $this->hasSeenColumn ??= Schema::hasColumn('device_pairings', 'satellite_at');
        if (! $this->hasSeenColumn) {
            return;
        }
        $last = $row->satellite_at ?? null;
        if ($last !== null && now()->diffInSeconds($last, true) < 60) {
            return;
        }
        DB::table('device_pairings')->where('id', $row->id)->update(['satellite_at' => now()]);
    }

    /**
     * Keeps one piece of a request. Returns null when the piece is taken, else the refusal:
     * [HTTP status, plain sentence].
     *
     * @return array{0: int, 1: string}|null
     */
    public function addChunk(string $apiKeyId, string $utterance, int $seq, int $rate, string $bytes): ?array
    {
        $b = $this->bounds();
        if (! in_array($rate, $b['rates'], true)) {
            return [422, __('The box does not take audio at this sample rate.')];
        }
        $len = strlen($bytes);
        if ($len === 0 || $len % 2 !== 0) {
            return [422, __('A piece of audio must hold whole 16-bit samples.')];
        }
        if ($len > $b['chunk_max_bytes']) {
            return [413, __('This piece of audio is too large.')];
        }
        $metaKey = $this->key($apiKeyId, $utterance, 'meta');
        $meta = Cache::get($metaKey) ?? ['n' => 0, 'bytes' => 0, 'rate' => $rate];
        if ($seq !== (int) $meta['n'] || $rate !== (int) $meta['rate']) {
            $this->forget($apiKeyId, $utterance, (int) $meta['n']);

            return [409, __('The pieces of this request came out of order. Say it again.')];
        }
        $total = (int) $meta['bytes'] + $len;
        if ($total > $b['max_seconds'] * $rate * 2) {
            $this->forget($apiKeyId, $utterance, (int) $meta['n']);

            return [413, __('This request is too long.')];
        }
        $keep = now()->addSeconds($b['chunk_keep_s']);
        // Base64: a database cache store on PostgreSQL keeps text, and raw samples are not valid text.
        Cache::put($this->key($apiKeyId, $utterance, (string) $seq), base64_encode($bytes), $keep);
        Cache::put($metaKey, ['n' => $seq + 1, 'bytes' => $total, 'rate' => $rate], $keep);

        return null;
    }

    /**
     * Joins the pieces of a request and forgets them. Null when no piece is held.
     *
     * @return array{pcm: string, rate: int}|null
     */
    public function take(string $apiKeyId, string $utterance): ?array
    {
        $meta = Cache::get($this->key($apiKeyId, $utterance, 'meta'));
        if (! is_array($meta) || (int) ($meta['n'] ?? 0) < 1) {
            return null;
        }
        $n = (int) $meta['n'];
        $pcm = '';
        for ($i = 0; $i < $n; $i++) {
            $piece = Cache::get($this->key($apiKeyId, $utterance, (string) $i));
            $raw = is_string($piece) ? base64_decode($piece, true) : false;
            if ($raw === false) {
                $this->forget($apiKeyId, $utterance, $n);

                return null;
            }
            $pcm .= $raw;
        }
        $this->forget($apiKeyId, $utterance, $n);

        return ['pcm' => $pcm, 'rate' => (int) $meta['rate']];
    }

    /** Turns request audio into text with the node's engine. Throws when the engine does not answer. */
    public function transcribe(string $pcm, int $rate): string
    {
        $stt = app()->bound(Transcriber::class) ? app(Transcriber::class) : new WyomingSpeech;

        return trim($stt->transcribe($pcm, $rate, 2, 1));
    }

    /**
     * The bytes of a WAV file that says the text, made with the node's engine. Throws when the engine does not answer.
     * Lane satellite-node (W-0726): with a voice name, the engine speaks with that voice, the voice of the brain that answered.
     */
    public function speak(string $text, ?string $voice = null): string
    {
        $tts = app()->bound(Synthesizer::class) ? app(Synthesizer::class) : new WyomingSpeech;
        if ($voice !== null && $voice !== '' && method_exists($tts, 'synthesizeVoice')) {
            try {
                $out = $tts->synthesizeVoice($text, $voice);
            } catch (\Throwable $e) {
                // Lane voice-quality: a voice the service cannot give (not downloaded yet, or gone) never leaves the
                // board silent. The service's own voice says the text.
                report($e);
                $out = $tts->synthesize($text);
            }
        } else {
            $out = $tts->synthesize($text);
        }

        return WavFile::bytes((string) $out['pcm'], (int) $out['rate'], (int) $out['width'], (int) $out['channels']);
    }

    /** @return array<string, string> the failure sentences a board keeps as sound files */
    public function storedSentences(): array
    {
        $out = [];
        foreach (self::STORED_SENTENCES as $code) {
            $out[$code] = VoiceFailures::sentence($code);
        }

        return $out;
    }

    private function key(string $apiKeyId, string $utterance, string $part): string
    {
        return 'vst:'.$apiKeyId.':'.$utterance.':'.$part;
    }

    private function forget(string $apiKeyId, string $utterance, int $n): void
    {
        for ($i = 0; $i < $n; $i++) {
            Cache::forget($this->key($apiKeyId, $utterance, (string) $i));
        }
        Cache::forget($this->key($apiKeyId, $utterance, 'meta'));
    }
}
