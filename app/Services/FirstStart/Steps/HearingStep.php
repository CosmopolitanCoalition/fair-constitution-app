<?php

namespace App\Services\FirstStart\Steps;

use App\Services\Assistant\Voice\SpeechStyle;
use App\Services\Assistant\Voice\VoiceConfirm;
use App\Services\FirstStart\FirstStartContext;
use App\Services\FirstStart\FirstStartStep;
use App\Services\Node\NodeChoices;
use Illuminate\Support\Facades\Schema;

/**
 * Lane S1, step "hearing" (Sounds and words): soft sounds on or off, the assistant's words on screen
 * on or off, and the speech volume.
 *
 * For a person: the sounds are the confirmation sounds (VoiceConfirm), the volume is the speech volume
 * (SpeechStyle), the captions choice is kept beside them in the person's "voice" choices. Before a
 * person exists the box run keeps the answer, and the owner gets it at sign-up (FirstStart::adopt).
 * The "sounds" value is the same value as the all-sound button of the flow (step "sound").
 */
class HearingStep implements FirstStartStep
{
    /** The three volume choices of the step, inside SpeechStyle's range. */
    public const VOLUMES = ['quieter' => 75, 'normal' => 100, 'louder' => 130];

    public function data(FirstStartContext $ctx): array
    {
        $mine = null;
        if ($ctx->hasPerson() && Schema::hasTable('node_choices')) {
            $uid = (string) $ctx->userId();
            $v = app(NodeChoices::class)->one($uid, 'voice') ?? [];
            $mine = [
                'sounds' => app(VoiceConfirm::class)->person($uid)['sounds'],
                'captions' => ! array_key_exists('captions', $v) || (bool) $v['captions'],
                'volume' => app(SpeechStyle::class)->person($uid)['volume'] ?? 100,
            ];
        }

        return ['volumes' => self::VOLUMES, 'mine' => $mine];
    }

    public function rules(FirstStartContext $ctx): array
    {
        return [
            'sounds' => ['required', 'boolean'],
            'captions' => ['required', 'boolean'],
            'volume' => ['required', 'integer', 'between:'.SpeechStyle::VOLUME_MIN.','.SpeechStyle::VOLUME_MAX],
        ];
    }

    public function apply(FirstStartContext $ctx, array $values): array
    {
        $answer = [
            'sounds' => (bool) ($values['sounds'] ?? true),
            'captions' => (bool) ($values['captions'] ?? true),
            'volume' => max(SpeechStyle::VOLUME_MIN, min(SpeechStyle::VOLUME_MAX, (int) ($values['volume'] ?? 100))),
        ];
        if ($ctx->hasPerson() && Schema::hasTable('node_choices')) {
            $uid = (string) $ctx->userId();
            $confirm = app(VoiceConfirm::class);
            $confirm->savePerson($uid, $answer['sounds'], $confirm->person($uid)['speak_confirmations']);
            $style = app(SpeechStyle::class);
            $now = $style->person($uid);
            $style->savePerson($uid, $now['speed'], $answer['volume'], $now['voice']);
            $choices = app(NodeChoices::class);
            $choices->put($uid, 'voice', ['captions' => $answer['captions']] + ($choices->get($uid, 'voice') ?? []));
        }

        return $answer;
    }
}
