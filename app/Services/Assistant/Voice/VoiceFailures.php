<?php

namespace App\Services\Assistant\Voice;

/**
 * W-0551 - every failure of the room voice loop in one plain sentence that says what to do.
 *
 * The node and the loop say the same sentences. The loop holds a copy in
 * voice-assistant/statecraft_voice/failures.py for the failures it finds itself (no microphone,
 * speech to text down, the node not reachable). The display shows the sentence of the same code
 * from the c_personal.vlp_fault_* keys. VoiceLoopTest checks that the three copies match.
 */
final class VoiceFailures
{
    public const SENTENCES = [
        'no_mic' => 'No microphone is working, so check that it is plugged in and switched on.',
        'stt_down' => 'Speech to text is not running, so restart the voice service on this box.',
        'tts_down' => 'Speech output is not running, so restart the voice service on this box.',
        'node_down' => 'I cannot reach the box, so check that it is switched on and on the network.',
        'model_down' => 'The assistant model did not answer, so try again in a minute or check Connected services.',
        'tool_refused' => 'I may not use that tool for you, so check the tool switches under This box, Assistant.',
        'no_permission' => 'You have not given me the right for that, so change it under Datastores and permissions.',
        'key_refused' => 'This speaker is not allowed to answer, so pair it again under Settings, Apps and devices.',
        'server_error' => 'The box had a problem with that request, so try again in a minute.',
    ];

    /** Refusal reasons of AssistantAccess that mean the person lacks a right. */
    private const PERMISSION = [
        'role-not-held', 'not-a-member', 'not-an-org-member', 'owner-not-shared', 'owner-policy-not-set',
        'relationship-ended', 'sealed-until-released', 'former-read-only', 'guest-read-only', 'guest-not-shared',
    ];

    /** Refusal reasons of AssistantAccess that mean the tool itself is switched off or not allowed. */
    private const TOOL = ['switched-off', 'kit-off', 'node-forbids', 'household-off', 'community-read-only', 'vault-is-never-read'];

    public static function sentence(string $code, ?string $locale = null): string
    {
        return __(self::SENTENCES[$code] ?? self::SENTENCES['server_error'], [], $locale);
    }

    /**
     * The failure code of one assistant answer, or null when the answer is not a failure.
     * A model that did not answer is model_down. A refused tool is tool_refused or no_permission.
     * A request that waits for approval is not a failure.
     */
    public static function fromReply(array $reply): ?string
    {
        if (($reply['mode'] ?? '') === 'error') {
            return 'model_down';
        }
        $denied = (string) ($reply['denied'] ?? '');
        if ($denied === '') {
            return null;
        }
        if (str_starts_with($denied, 'missing-right') || in_array($denied, self::PERMISSION, true)) {
            return 'no_permission';
        }

        return in_array($denied, self::TOOL, true) ? 'tool_refused' : null;
    }
}
