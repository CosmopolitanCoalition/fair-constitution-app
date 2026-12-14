<?php

namespace App\Services\Routines\Pack;

/**
 * Lane routine-pack (W-0677). Takes personal values out of the text of a feature package.
 *
 * A package is written by another program. Its text is data. Before a value of it goes into a
 * routine, this class looks at the value and at the name of the field it sits in. A value that is
 * a key, a password or a token, the address of a box or of a web service, a way to reach a person,
 * a person's name, a room or a device is replaced by a placeholder (see Placeholders). The person
 * fills each placeholder later, on their own node.
 *
 * Each replacement is listed for the import report: the placeholder, its kind, and where it was in
 * plain words. The value that was taken out is never kept and never shown.
 */
final class PackScrubber
{
    /** Field names whose value is a key, a password or a token. */
    private const SECRET_KEYS = ['token', 'key', 'api_key', 'apikey', 'password', 'passwd', 'secret', 'auth', 'authorization', 'bearer', 'credential', 'credentials', 'access_token', 'refresh_token', 'client_secret', 'webhook_secret', 'pin'];

    /** Field names whose value is the address of a box or of a web service. */
    private const ADDRESS_KEYS = ['host', 'hostname', 'url', 'base_url', 'baseurl', 'address', 'server', 'ip', 'endpoint', 'domain_name', 'path'];

    /** Field names whose value names a person or a way to reach one. */
    private const NAME_KEYS = ['to', 'from', 'person', 'who', 'contact', 'recipient', 'email', 'phone', 'number', 'user', 'username', 'owner', 'household', 'audience'];

    /** Field names whose value names a room, a speaker or an area of a home. */
    private const ROOM_KEYS = ['where', 'room', 'area', 'speaker', 'zone', 'group'];

    /** Field names whose value names a device of a home. */
    private const DEVICE_KEYS = ['device', 'entity', 'entity_id', 'entityid', 'light', 'switch', 'sensor', 'lamp'];

    /** Field names whose value names a screen. */
    private const SCREEN_KEYS = ['screen', 'display', 'tv'];

    /** @var array<string, int> the last number used for each kind */
    private array $count = [];

    /** @var list<array{key: string, kind: string, where: string}> */
    private array $fills = [];

    /**
     * One value of a field. Returns the value, or a placeholder in its place.
     * $where says in plain words where the value is, for the report.
     */
    public function value(string $field, string $text, string $where): string
    {
        $text = trim($text);
        if ($text === '') {
            return '';
        }
        // A package may not bring its own placeholders. Such a value is replaced like any other.
        if (preg_match(Placeholders::TOKEN, $text)) {
            return $this->take('text', $where);
        }
        $kind = $this->kindFor(strtolower($field), $text);

        return $kind === null ? mb_substr($text, 0, 300) : $this->take($kind, $where);
    }

    /**
     * A free sentence: words to say, a notice, a question. The same checks as a value, and one more:
     * a word with a capital letter inside the sentence may be a person's name or the name of a
     * room, so the sentence is replaced as a whole.
     */
    public function sentence(string $text, string $where): string
    {
        $text = trim($text);
        if ($text === '') {
            return '';
        }
        $kind = $this->kindFor('', $text);
        if ($kind === null && self::hasInnerCapital($text)) {
            $kind = 'text';
        }
        if ($kind === null && preg_match(Placeholders::TOKEN, $text)) {
            $kind = 'text';
        }

        return $kind === null ? mb_substr($text, 0, 300) : $this->take($kind, $where);
    }

    /** @return list<array{key: string, kind: string, where: string}> every replacement, in order */
    public function fills(): array
    {
        return $this->fills;
    }

    /** The kind of placeholder this value needs, or null when the value may be kept. */
    private function kindFor(string $field, string $text): ?string
    {
        $field = str_replace(['-', ' '], '_', $field);
        if (Placeholders::looksSecret($text) || in_array($field, self::SECRET_KEYS, true)) {
            return 'secret';
        }
        if (Placeholders::looksAddress($text) || in_array($field, self::ADDRESS_KEYS, true)) {
            return 'address';
        }
        if (Placeholders::looksContact($text) || in_array($field, self::NAME_KEYS, true)) {
            return 'name';
        }
        if (in_array($field, self::ROOM_KEYS, true)) {
            return 'room';
        }
        if (in_array($field, self::DEVICE_KEYS, true)) {
            return 'device';
        }
        if (in_array($field, self::SCREEN_KEYS, true)) {
            return 'screen';
        }

        return null;
    }

    /** A new placeholder of this kind, listed for the report. */
    private function take(string $kind, string $where): string
    {
        $n = $this->count[$kind] = ($this->count[$kind] ?? 0) + 1;
        $key = $kind.'_'.$n;
        $this->fills[] = ['key' => $key, 'kind' => $kind, 'where' => $where];

        return '[['.$key.']]';
    }

    /**
     * Does the sentence hold a word that starts with a capital letter and is not the first word of
     * a sentence? "I" alone does not count.
     */
    public static function hasInnerCapital(string $text): bool
    {
        $words = preg_split('/\s+/u', $text) ?: [];
        $start = true;
        foreach ($words as $word) {
            $bare = trim($word, '"\'()[],;:');
            if (! $start && $bare !== '' && $bare !== 'I' && ! str_starts_with($bare, "I'") && preg_match('/^\p{Lu}/u', $bare)) {
                return true;
            }
            $start = (bool) preg_match('/[.!?]["\')]*$/', $word);
        }

        return false;
    }
}
