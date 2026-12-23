<?php

namespace App\Services\Drafts;

/**
 * W-0592 - the one class that says what may be kept as a draft.
 *
 * A draft is unsent text for a message, a post, a mail or the edit of a note. A ballot, a ranking, a vote, a
 * password, a passkey, a PIN, a key, a token, a secret and a credential are never kept as a
 * draft. The draft store asks this class before every write, so no caller can store one.
 * The page code in resources/js/lib/drafts.js holds the same lists and refuses first.
 */
final class DraftRules
{
    /**
     * The kinds of draft the store keeps. The kind is the first part of the draft key. A "note"
     * draft is the unsaved edit of a note (W-0589), so the Continue card can offer it.
     */
    public const KINDS = ['message', 'post', 'mail', 'note'];

    /** A name that contains one of these is refused, wherever the word sits in the name. */
    public const DENIED_PARTS = ['ballot', 'ranking', 'vote', 'password', 'passkey', 'passcode', 'token', 'secret', 'credential'];

    /** A name that has one of these as a whole word is refused. */
    public const DENIED_WORDS = ['pin', 'pins', 'key', 'keys', 'rank', 'ranks', 'ranked'];

    public const MAX_KEY_LENGTH = 190;

    /** The largest text of one draft, in bytes. */
    public const MAX_TEXT_BYTES = 65536;

    /** A draft holds a few small extra fields, for example the receivers and the subject of a mail. */
    public const MAX_FIELDS = 8;

    public const MAX_FIELD_CHARS = 500;

    /** The most drafts one person holds. The oldest is removed when a new one goes over this. */
    public const MAX_PER_PERSON = 50;

    /** A draft that was not changed for this many days is removed. */
    public const KEEP_DAYS = 30;

    public const DENIED_MESSAGE = 'This kind of text is never saved as a draft.';

    /** True when a name is for a ballot, a ranking, a vote or any kind of secret. */
    public static function nameDenied(string $name): bool
    {
        // "apiKey" and "api_key" both become the words "api" and "key".
        $spaced = strtolower((string) preg_replace('/([a-z0-9])([A-Z])/', '$1 $2', $name));
        $words = preg_split('/[^a-z0-9]+/', $spaced, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (array_intersect($words, self::DENIED_WORDS) !== []) {
            return true;
        }
        // "pass_word" and "PassWord" are read as "password".
        $joined = implode('', $words);
        foreach (self::DENIED_PARTS as $part) {
            if (str_contains($joined, $part)) {
                return true;
            }
        }

        return false;
    }

    /** True when any part of the draft key is a refused name. */
    public static function keyDenied(string $key): bool
    {
        foreach (explode(':', $key) as $part) {
            if (self::nameDenied($part)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks a draft key. Returns null when the key is good.
     *
     * @return array{problem: string, denied: bool}|null
     */
    public static function checkKey(string $key): ?array
    {
        if (self::keyDenied($key)) {
            return ['problem' => __(self::DENIED_MESSAGE), 'denied' => true];
        }
        $shape = '/^[a-z][a-z0-9_]{0,31}(:[A-Za-z0-9_.\-]{1,64}){1,3}$/D';
        if (strlen($key) > self::MAX_KEY_LENGTH || preg_match($shape, $key) !== 1 || ! in_array(explode(':', $key)[0], self::KINDS, true)) {
            return ['problem' => __('This draft name is not known.'), 'denied' => false];
        }

        return null;
    }

    /**
     * Checks the extra fields of a draft. Returns null when they are good.
     *
     * @param  array<array-key, mixed>  $fields
     * @return array{problem: string, denied: bool}|null
     */
    public static function checkFields(array $fields): ?array
    {
        foreach (array_keys($fields) as $name) {
            if (self::nameDenied((string) $name)) {
                return ['problem' => __(self::DENIED_MESSAGE), 'denied' => true];
            }
        }
        if (count($fields) > self::MAX_FIELDS) {
            return ['problem' => __('This draft has too many parts.'), 'denied' => false];
        }
        foreach ($fields as $name => $value) {
            if (preg_match('/^[a-z][a-z0-9_]{0,39}$/', (string) $name) !== 1 || ! is_string($value)) {
                return ['problem' => __('This draft has a part that is not known.'), 'denied' => false];
            }
            if (mb_strlen($value) > self::MAX_FIELD_CHARS) {
                return ['problem' => __('One part of this draft is too long.'), 'denied' => false];
            }
        }

        return null;
    }
}
