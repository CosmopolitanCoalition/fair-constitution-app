<?php

namespace App\Services\Media\Decks;

/**
 * Lane deck-factory (W-0646). The one strict shape of a first draft that a model returns.
 *
 * The model must answer with one JSON object and nothing else (a single code fence around it is
 * allowed):
 *
 *   {"title": "...", "slides": [
 *       {"role": "title",    "heading": "...", "body": "...", "notes": "..."},
 *       {"role": "problem",  ...}, {"role": "answer", ...}, {"role": "how", ...},
 *       {"role": "audience", ...}, {"role": "ask", ...}]}
 *
 * Exactly six slides, in exactly that order of roles. No other key is allowed anywhere. Every
 * value is a string within its length limit, and every heading has words. Any other answer is
 * refused as a whole: read() returns null and nothing is saved.
 *
 * The text from the model is data. It is stored as plain text, shown escaped, and never read as
 * an instruction.
 */
class DeckShape
{
    /** The roles of the slides of a first draft, in their order, and the layout of each. */
    public const ROLES = [
        'title' => 'title',
        'problem' => 'statement',
        'answer' => 'statement',
        'how' => 'two_columns',
        'audience' => 'picture_text',
        'ask' => 'ask',
    ];

    public const TITLE_MAX = 160;

    public const HEADING_MAX = 200;

    public const TEXT_MAX = 2000;

    /** The most characters of a model answer that are read at all. */
    public const ANSWER_MAX = 40000;

    /**
     * The draft in a model answer, or null when the answer does not have the exact shape.
     *
     * @return array{title: string, slides: list<array{role: string, layout: string, heading: string, body: string, notes: string}>}|null
     */
    public static function read(string $content): ?array
    {
        if (strlen($content) > self::ANSWER_MAX) {
            return null;
        }
        $text = trim($content);
        // One code fence around the object is allowed. Nothing else may stand around it.
        if (preg_match('/^```(?:json)?\s*\n(.*)\n```$/s', $text, $m) === 1) {
            $text = trim($m[1]);
        }
        if ($text === '' || $text[0] !== '{' || substr($text, -1) !== '}') {
            return null;
        }
        $data = json_decode($text, true, 6);
        if (! is_array($data) || array_is_list($data) || ! self::onlyKeys($data, ['title', 'slides'], ['title', 'slides'])) {
            return null;
        }
        $title = self::text($data['title'], self::TITLE_MAX, true);
        if ($title === null || ! is_array($data['slides']) || ! array_is_list($data['slides']) || count($data['slides']) !== count(self::ROLES)) {
            return null;
        }
        $slides = [];
        $roles = array_keys(self::ROLES);
        foreach ($data['slides'] as $i => $slide) {
            if (! is_array($slide) || array_is_list($slide) || ! self::onlyKeys($slide, ['role', 'heading', 'body', 'notes'], ['role', 'heading'])) {
                return null;
            }
            if (($slide['role'] ?? null) !== $roles[$i]) {
                return null;
            }
            $heading = self::text($slide['heading'], self::HEADING_MAX, true);
            $body = self::text($slide['body'] ?? '', self::TEXT_MAX, false);
            $notes = self::text($slide['notes'] ?? '', self::TEXT_MAX, false);
            if ($heading === null || $body === null || $notes === null) {
                return null;
            }
            $slides[] = ['role' => $roles[$i], 'layout' => self::ROLES[$roles[$i]], 'heading' => $heading, 'body' => $body, 'notes' => $notes];
        }

        return ['title' => $title, 'slides' => $slides];
    }

    /** Text without control characters other than new lines and tabs. */
    public static function clean(string $text): string
    {
        return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', str_replace("\r\n", "\n", $text));
    }

    /** True when the array holds every required key and no key outside the allowed ones. */
    private static function onlyKeys(array $data, array $allowed, array $required): bool
    {
        foreach (array_keys($data) as $key) {
            if (! in_array($key, $allowed, true)) {
                return false;
            }
        }
        foreach ($required as $key) {
            if (! array_key_exists($key, $data)) {
                return false;
            }
        }

        return true;
    }

    /** The cleaned string, or null when the value is not a string, is too long, or is empty when words are needed. */
    private static function text(mixed $value, int $max, bool $needsWords): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $text = trim(self::clean($value));
        if (mb_strlen($text) > $max || ($needsWords && $text === '')) {
            return null;
        }

        return $text;
    }
}
