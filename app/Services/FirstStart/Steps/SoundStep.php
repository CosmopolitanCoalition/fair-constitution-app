<?php

namespace App\Services\FirstStart\Steps;

use App\Services\Assistant\Voice\VoiceConfirm;
use App\Services\FirstStart\FirstStartContext;
use App\Services\FirstStart\FirstStartStep;
use App\Services\Node\NodeChoices;
use Illuminate\Support\Facades\Schema;

/**
 * Lane S1, the two sound buttons in the corner of every first-start screen (not a screen of its own):
 *   all    every sound of the flow (chime, voice, music). Off: the flow runs silently. For a person
 *          this is the confirmation-sound setting (VoiceConfirm), the same value as "Soft sounds".
 *   music  the ambient tone of the welcome. Kept in the person's "voice" choices as "welcome_music".
 */
class SoundStep implements FirstStartStep
{
    public function data(FirstStartContext $ctx): array
    {
        $mine = null;
        if ($ctx->hasPerson() && Schema::hasTable('node_choices')) {
            $uid = (string) $ctx->userId();
            $v = app(NodeChoices::class)->one($uid, 'voice') ?? [];
            $mine = ['all' => app(VoiceConfirm::class)->person($uid)['sounds'], 'music' => ! array_key_exists('welcome_music', $v) || (bool) $v['welcome_music']];
        }

        return ['mine' => $mine];
    }

    public function rules(FirstStartContext $ctx): array
    {
        return ['all' => ['required', 'boolean'], 'music' => ['required', 'boolean']];
    }

    public function apply(FirstStartContext $ctx, array $values): array
    {
        $answer = ['all' => (bool) ($values['all'] ?? true), 'music' => (bool) ($values['music'] ?? true)];
        if ($ctx->hasPerson() && Schema::hasTable('node_choices')) {
            $uid = (string) $ctx->userId();
            $confirm = app(VoiceConfirm::class);
            $confirm->savePerson($uid, $answer['all'], $confirm->person($uid)['speak_confirmations']);
            $choices = app(NodeChoices::class);
            $choices->put($uid, 'voice', ['welcome_music' => $answer['music']] + ($choices->get($uid, 'voice') ?? []));
        }

        return $answer;
    }
}
