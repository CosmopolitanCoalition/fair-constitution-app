<?php

namespace App\Services\FirstStart\Steps;

use App\Services\FirstStart\FirstStartContext;
use App\Services\FirstStart\FirstStartStep;
use App\Services\Node\NodeChoices;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Lane S1, step "assistant" (Your assistant): talk with me, or show words only.
 *
 * The real setting is the person's "read_aloud" voice choice, the one the voice command
 * "talk to me" / "text only" sets (App\Services\Assistant\VoiceCommands::style).
 * "own" (Use my own assistant, lane S5): the person brings their own model. The box still speaks,
 * so read_aloud stays on. The "Connect your accounts" step then leads to the Assistant keys page
 * (/assistant-keys) and the model services, which need the account that does not exist yet here.
 */
class AssistantStep implements FirstStartStep
{
    public const MODES = ['voice', 'quiet', 'own'];

    public function data(FirstStartContext $ctx): array
    {
        $mine = null;
        if ($ctx->hasPerson() && Schema::hasTable('node_choices')) {
            $v = app(NodeChoices::class)->one((string) $ctx->userId(), 'voice') ?? [];
            $mine = ! array_key_exists('read_aloud', $v) || (bool) $v['read_aloud'] ? 'voice' : 'quiet';
        }

        return ['modes' => self::MODES, 'mine' => $mine];
    }

    public function rules(FirstStartContext $ctx): array
    {
        return ['mode' => ['required', 'string', Rule::in(self::MODES)]];
    }

    public function apply(FirstStartContext $ctx, array $values): array
    {
        $mode = in_array($values['mode'] ?? null, self::MODES, true) ? (string) $values['mode'] : 'voice';
        if ($ctx->hasPerson() && Schema::hasTable('node_choices')) {
            $choices = app(NodeChoices::class);
            $uid = (string) $ctx->userId();
            $choices->put($uid, 'voice', ['read_aloud' => $mode !== 'quiet'] + ($choices->get($uid, 'voice') ?? []));
        }

        return ['mode' => $mode];
    }
}
