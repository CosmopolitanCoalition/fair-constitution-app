<?php

namespace App\Services\Outside;

use App\Services\Assistant\Voice\Synthesizer;
use App\Services\Assistant\Voice\Transcriber;
use App\Services\Assistant\Voice\WyomingSpeech;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The box's own ears and voice on a telephone call (W-0622).
 *
 * With the speech choice "stream" the provider sends the sound of the call to the stream bridge of
 * this box (voice-assistant, statecraft_voice/phone_stream.py). The bridge cuts the sound where the
 * caller stops speaking and posts each piece here. This class turns the piece into words with the
 * speech services of the box, gives the words to the phone assistant (PhoneAttendant::spoken, the
 * same heart as a call in turns) and returns the answer as sound.
 *
 * THE GUARD is the one-call mark. The call instructions gave it to the provider for this one call;
 * the record keeps its hash only, and the mark is dropped when the call ends. No sound is stored.
 * The bridge posts to the address of this box that it was started with, never to an address that
 * arrives on a stream.
 *
 * When a speech service of the box does not answer, the bridge closes the stream and the call goes
 * on in turns, where the provider hears and speaks. The same happens when the bridge itself is lost.
 */
class PhoneStream
{
    /** The most sound of one piece: 60 seconds at 16 kHz, 16 bit, one channel. */
    public const MAX_BYTES = 1920000;

    public function __construct(private readonly PhoneAttendant $attendant) {}

    /**
     * One piece of what the caller said, as 16-bit sound of one channel. Null when the mark is not
     * the mark of this call.
     *
     * @return array{next: string, audio: string, rate: int}|null  next is listen or close; audio is base64
     */
    public function turn(string $callId, string $mark, string $pcm, int $rate): ?array
    {
        $rec = Schema::hasTable('phone_assistant_calls') && Str::isUuid($callId) ? DB::table('phone_assistant_calls')->where('call_id', $callId)->first() : null;
        if (! $rec || $rec->stream_mark === null || $mark === '' || ! hash_equals((string) $rec->stream_mark, hash('sha256', $mark))) {
            return null;
        }
        $channel = DB::table('outside_channels')->where('id', $rec->channel_id)->first();
        [$call, $rec, $pa] = $channel ? $this->attendant->load($channel, $callId) : [null, null, null];
        if (! $call) {
            return null;
        }
        app()->setLocale((string) $rec->language);
        $words = '';
        if ($pcm !== '') {
            try {
                $stt = app()->bound(Transcriber::class) ? app(Transcriber::class) : new WyomingSpeech;
                $words = $stt->transcribe(substr($pcm, 0, self::MAX_BYTES), $rate, 2, 1);
            } catch (\Throwable $e) {
                report($e);

                return $this->handOver($rec, ['next' => 'turns']);
            }
        }
        if ($pcm !== '' && trim($words) === '' && $rec->ended_at === null && ! $this->attendant->over($pa, $rec)) {
            // A cough or a noise in the room, and no word. The box listens on; it does not say goodbye.
            return ['next' => 'listen', 'audio' => '', 'rate' => 8000];
        }
        $r = $this->attendant->spoken($channel, $call, $rec, $pa, $words, PhoneAttendant::STREAM_SECONDS);
        $sound = ['pcm' => '', 'rate' => 8000];
        if ($r['say'] !== '') {
            try {
                $tts = app()->bound(Synthesizer::class) ? app(Synthesizer::class) : new WyomingSpeech;
                $sound = $tts->synthesize($r['say']);
            } catch (\Throwable $e) {
                report($e);

                // The answer is not lost: the provider speaks it when the stream closes.
                return $this->handOver($rec, ['next' => $r['next'] === 'listen' ? 'turns' : $r['next'], 'say' => $r['say']]);
            }
        }
        if ($r['next'] === 'transfer') {
            Cache::put(PhoneAttendant::nextKey($rec), ['next' => 'transfer'], now()->addMinutes(5));
        }

        return ['next' => $r['next'] === 'listen' ? 'listen' : 'close', 'audio' => base64_encode((string) $sound['pcm']), 'rate' => (int) $sound['rate']];
    }

    /** The stream closes and the provider goes on with what is noted here. */
    private function handOver(object $rec, array $next): array
    {
        Cache::put(PhoneAttendant::nextKey($rec), $next, now()->addMinutes(5));

        return ['next' => 'close', 'audio' => '', 'rate' => 8000];
    }
}
