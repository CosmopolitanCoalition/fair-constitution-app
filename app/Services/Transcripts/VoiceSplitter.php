<?php

namespace App\Services\Transcripts;

use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Work row W-1119, lane 4: the client of the service of this box that tells the voices of one piece of sound
 * apart (voice-assistant/statecraft_voice/meeting_voices.py, the compose service "meeting-voices").
 *
 * The service is optional: its speaker model is large. The sound goes only to that service on this box. An
 * outside account is never asked. One message is one JSON line, then the sound.
 */
class VoiceSplitter
{
    /** The answer to "is the model there" is asked again after this time, so a page never waits for it. */
    private const ASK_SECONDS = 60;

    /** The form of the sound the service takes: what the devices of a meeting send (MeetingTranscripts::accept). */
    public const FORM = ['rate' => 16000, 'width' => 2, 'channels' => 1];

    /** True when this box runs the service and the service has its speaker model. */
    public function ready(): bool
    {
        if (trim((string) config('transcripts.speakers.host')) === '' || (int) config('transcripts.speakers.port') <= 0) {
            return false;
        }

        return Cache::remember('meeting-speakers:ready', self::ASK_SECONDS, function () {
            try {
                return ($this->ask('describe', [], '', 2)['speakers']['ready'] ?? false) === true ? 1 : 0;
            } catch (RuntimeException) {
                return 0;
            }
        }) === 1;
    }

    /**
     * The voices of one piece. Throws RuntimeException when the service gives no answer.
     *
     * @return array{model: string, voices: list<list<float>>, parts: list<array{start: float, end: float, voice: int, level: int}>}
     */
    public function split(#[\SensitiveParameter] string $pcm, int $seconds = 60): array
    {
        $a = $this->ask('voices', self::FORM + ['same' => (float) config('transcripts.speakers.same')], $pcm, max(5, $seconds));
        $voices = array_values(array_map(fn ($v) => array_map('floatval', array_values((array) $v)), (array) ($a['voices'] ?? [])));
        $parts = [];
        foreach ((array) ($a['parts'] ?? []) as $p) {
            if (is_array($p) && isset($voices[(int) ($p['voice'] ?? -1)]) && (float) $p['end'] > (float) $p['start']) {
                $parts[] = ['start' => max(0.0, (float) $p['start']), 'end' => (float) $p['end'], 'voice' => (int) $p['voice'], 'level' => max(-120, min(0, (int) ($p['level'] ?? -120)))];
            }
        }

        return ['model' => mb_substr((string) ($a['model'] ?? ''), 0, 60), 'voices' => $voices, 'parts' => $parts];
    }

    /** @return array<string, mixed> */
    private function ask(string $type, array $data, #[\SensitiveParameter] string $payload, int $seconds): array
    {
        $s = @stream_socket_client('tcp://'.config('transcripts.speakers.host').':'.(int) config('transcripts.speakers.port'), $errno, $error, 2);
        if ($s === false) {
            throw new RuntimeException(__('The speaker service of this box did not answer.'));
        }
        try {
            stream_set_timeout($s, $seconds);
            $bytes = json_encode(['type' => $type, 'data' => (object) $data] + ($payload === '' ? [] : ['payload_length' => strlen($payload)]))."\n".$payload;
            while ($bytes !== '') {
                $n = @fwrite($s, $bytes);
                if ($n === false || $n === 0) {
                    throw new RuntimeException(__('The speaker service of this box did not answer.'));
                }
                $bytes = substr($bytes, $n);
            }
            $answer = json_decode((string) stream_get_line($s, 4194304, "\n"), true);
            if (! is_array($answer) || ($answer['type'] ?? 'error') === 'error') {
                throw new RuntimeException(__('The speaker service of this box did not answer.'));
            }

            return (array) ($answer['data'] ?? []);
        } finally {
            fclose($s);
        }
    }
}
