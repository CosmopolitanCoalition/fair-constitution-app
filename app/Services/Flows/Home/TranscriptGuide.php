<?php

namespace App\Services\Flows\Home;

use App\Services\Flows\FlowHolder;
use App\Services\Transcripts\MeetingTranscripts;

/**
 * Work row W-0967: the service of the meeting-transcript flow (resources/flows/meeting-transcript.json).
 *
 *   transcript.captions  saves the caption language of the person through
 *                        MeetingTranscripts::setCaptionLanguage, the one write path of the caption
 *                        picker in a live room: the spoken language, or the language of the
 *                        person's own screen.
 *
 * The person sets their own caption language, so the assistant's permission check does not apply:
 * the act button is the person's own click, as in the room.
 */
final class TranscriptGuide
{
    public const CHOICES = ['spoken', 'mine'];

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        return match ($id) {
            'transcript.captions' => $this->captions($holder, $payload),
        };
    }

    private function captions(FlowHolder $holder, array $p): array
    {
        $mine = ($p['choice'] ?? null) === 'mine';
        $code = $mine ? (string) app()->getLocale() : 'auto';
        if (MeetingTranscripts::language($code) === null) {
            $code = 'auto';
        }
        try {
            app(MeetingTranscripts::class)->setCaptionLanguage((string) $holder->userId(), $code);
        } catch (\RuntimeException $e) {
            return ['status' => 'refused', 'reason' => $e->getMessage()];
        }

        return ['status' => 'accepted', 'words' => $code === 'auto'
            ? __('Saved. Your captions are in the language that is spoken.')
            : __('Saved. Your captions are in the language of your screen when the meeting has translation.')];
    }
}
