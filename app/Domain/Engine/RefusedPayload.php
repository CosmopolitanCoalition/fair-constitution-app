<?php

namespace App\Domain\Engine;

/**
 * What the audit chain keeps of a REFUSED filing (W-0660, lane sec-rest).
 *
 * The chain is append-only and federates, so a refusal must not seal a secret or a person's
 * private text into it. Three rules apply at every depth:
 *
 *   - A key on the engine's list of sensitive names is dropped with its value.
 *   - A key whose name has a secret word as one of its parts (password, secret, token, passphrase,
 *     passcode) or is a known secret name (private_key, api_key, recovery_code) is dropped.
 *   - Private text (a key on the text list, or any text longer than LONG_TEXT characters) is
 *     replaced by its SHA-256 digest and its length. The refusal stays checkable against the text
 *     the person keeps, and the chain does not hold the words.
 *
 * Short plain values (ids, form choices, numbers) are kept, so the refusal row still says what was
 * attempted.
 */
final class RefusedPayload
{
    /** Name parts (split on "_" and "-") that mark a secret. */
    public const SECRET_PARTS = ['password', 'passwd', 'secret', 'token', 'passphrase', 'passcode'];

    /** Whole names that mark a secret. */
    public const SECRET_NAMES = ['private_key', 'privatekey', 'api_key', 'apikey', 'access_key', 'recovery_code', 'recovery_codes', 'otp_code', 'pin'];

    /** Names whose value is a person's own words. */
    public const PRIVATE_TEXT_KEYS = [
        'text', 'body', 'statement', 'dispute_statement', 'motion', 'motion_text', 'description', 'reason', 'reasons',
        'note', 'notes', 'content', 'message', 'summary', 'evidence', 'testimony', 'comment', 'comments', 'details',
        'explanation', 'argument', 'arguments', 'grounds', 'facts', 'claim', 'remarks', 'justification', 'response',
    ];

    /** Text longer than this many characters is held as a digest whatever its name. */
    public const LONG_TEXT = 200;

    /**
     * @param  array<array-key, mixed>  $payload
     * @param  list<string>  $dropKeys  lowercase names dropped with their value
     * @return array<array-key, mixed>
     */
    public static function clean(array $payload, array $dropKeys = []): array
    {
        foreach ($payload as $key => $value) {
            $name = strtolower((string) $key);
            if (in_array($name, $dropKeys, true) || self::isSecretName($name)) {
                unset($payload[$key]);

                continue;
            }
            if (is_array($value)) {
                $payload[$key] = self::clean($value, $dropKeys);

                continue;
            }
            if (is_string($value) && (in_array($name, self::PRIVATE_TEXT_KEYS, true) || mb_strlen($value) > self::LONG_TEXT)) {
                $payload[$key] = self::digest($value);
            }
        }

        return $payload;
    }

    public static function isSecretName(string $name): bool
    {
        $name = strtolower($name);
        if (in_array($name, self::SECRET_NAMES, true)) {
            return true;
        }

        return array_intersect(preg_split('/[_\-]+/', $name) ?: [], self::SECRET_PARTS) !== [];
    }

    /** @return array{digest: string, length: int} */
    public static function digest(string $text): array
    {
        return ['digest' => hash('sha256', $text), 'length' => mb_strlen($text)];
    }
}
