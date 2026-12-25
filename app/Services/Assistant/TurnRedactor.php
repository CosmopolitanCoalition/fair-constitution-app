<?php

namespace App\Services\Assistant;

/**
 * Removes secret values from a turn before it is stored (operator ruling 2026-12-13).
 *
 * A ballot ranking, a password, a key, a token, a PIN and any field marked secret never enter
 * a conversation record. This class has no state and reads nothing: it only rewrites the
 * text and the tool arguments it is given. When in doubt it removes more, not less.
 */
class TurnRedactor
{
    /** What stands in the stored turn where a secret value was. */
    public const MARK = '[not kept]';

    /** What is stored in place of a whole turn that states a ballot ranking. */
    public const BALLOT = 'A ballot choice. It is not kept in the conversation.';

    /** A tool argument whose name holds one of these words is never stored. */
    private const SECRET_NAMES = ['rank', 'ballot', 'preference', 'vote', 'password', 'passcode', 'passphrase', 'pin', 'key', 'token', 'secret', 'credential', 'otp', 'code', 'cookie', 'authorization', 'signature', 'seed'];

    /** Tools whose turns are about a ballot. Their words are never stored. */
    private const BALLOT_TOOL = '/ballot|vote|rank/i';

    /** One character that stands for the mark while the rules run. It is from the private use area, so no person types it. ReadContent uses U+E000 and U+E001 for the ids of rows, so this is another one. */
    private const HELD = "\u{E002}";

    /** The text of one turn with secret values replaced by the mark. A text that went through this before comes out the same. */
    public static function text(string $text): string
    {
        $mark = self::MARK;
        // A mark holds a blank. Without this a second pass would take its first word as the value.
        $text = str_replace($mark, self::HELD, $text);
        // A private key block.
        $text = (string) preg_replace('/-----BEGIN [A-Z ]*PRIVATE KEY-----.*?(-----END [A-Z ]*PRIVATE KEY-----|\z)/s', $mark, $text);
        // A value that follows a word that always names a secret: "password is x", "api key x".
        $value = '("[^"]*"|\'[^\']*\'|\S+)';
        $text = (string) preg_replace(
            '/\b(pass ?word|pass ?code|pass ?phrase|pin (?:code|number)|api[ _-]?key|secret key|access[ _-]?token|one[ -]time code|security code|verification code|recovery code)\b(\s*(?:is|was|to|:|=)?\s*)'.$value.'/iu',
            '$1$2'.$mark, $text);
        // A value that follows a common word used as a name for a secret: "PIN is 1234", "token: x".
        $text = (string) preg_replace('/\b(pin|token|secret|key|code)\b(\s*(?:is|was|:|=)\s*)'.$value.'/iu', '$1$2'.$mark, $text);
        // The same two rules in the words of the person's language. The English rules above run in every language.
        $lex = \App\Services\Assistant\Voice\CommandWords::current();
        if ($lex->locale !== 'en') {
            // A script with no spaces writes the value at once after the word: "密码是1234". The value of a word that
            // always names a secret then ends at the next space or mark, so more is removed and not less.
            $edge = \App\Services\Assistant\Voice\CommandWords::AFTER;
            $part = fn (string $list): string => \App\Services\Assistant\Voice\CommandWords::BEFORE.'('.$lex->rawPart($list).')'.$edge;
            $is = '(?:'.$lex->rawPart('secret_is').$edge.'|:|=|：|＝)';
            $text = \App\Services\Flows\Spoken\SpokenScript::composed($text);
            $text = (string) preg_replace('/'.$part('secret_names').'(\s*'.$is.'?\s*)'.$value.'/iu', '$1$2'.$mark, $text);
            $text = (string) preg_replace('/'.$part('secret_names_common').'(\s*'.$is.'\s*)'.$value.'/iu', '$1$2'.$mark, $text);
        }
        $text = (string) preg_replace('/\b(bearer)(\s+)[A-Za-z0-9._~+\/\-]{8,}=*/i', '$1$2'.$mark, $text);
        // Key shapes with a known start, and long runs of letters and digits that read as a key or a token.
        $text = (string) preg_replace('/\b(sk|pk|rk|ghp|gho|ghs|xox[abprs]|AKIA|AIza|ya29)[-_][A-Za-z0-9_\-]{8,}/', $mark, $text);
        $text = (string) preg_replace('/\bAKIA[A-Z0-9]{12,}\b/', $mark, $text);
        $text = (string) preg_replace('/\beyJ[A-Za-z0-9_\-]{8,}\.[A-Za-z0-9_\-]{8,}\.[A-Za-z0-9_\-]{4,}/', $mark, $text);
        $text = (string) preg_replace_callback('/[A-Za-z0-9+\/_\-]{32,}={0,2}/', fn (array $m) => preg_match('/\d/', $m[0]) && preg_match('/[A-Za-z]/', $m[0]) ? $mark : $m[0], $text);

        return str_replace(self::HELD, $mark, $text);
    }

    /** True when the person's words state a ballot ranking, or the tool that answered is a ballot tool. */
    public static function isBallot(string $said, ?string $tool = null): bool
    {
        if ($tool !== null && $tool !== '' && preg_match(self::BALLOT_TOOL, $tool)) {
            return true;
        }

        return self::ballotWords($said)
            || (bool) preg_match('/\brank(?:ing|ed|s)?\b.{0,200}\b(first|second|third|1st|2nd|3rd|number (?:one|two|three|\d)|#?\d)\b/isu', $said)
            || (bool) preg_match('/\b(first|second|third|1st|2nd|3rd|top|last) (choice|preference|pick)\b/iu', $said)
            || (bool) preg_match('/\b(i|we|i\'ll|i will) vote(?:d)? for\b/iu', $said)
            || (bool) preg_match('/\b(my|cast (?:my|a)|mark (?:my|the)) ballot\b.{0,200}\b(first|second|third|1st|2nd|3rd|\d)\b/isu', $said)
            // W-0602: the words that start a ballot tool. The names that follow them are a ballot choice with or without "first" and "second".
            || (bool) preg_match('/\b(cast|rank|mark|fill in|fill out) (my|a|the) ballot\b/iu', $said)
            || (bool) preg_match('/\bopen ballot\b.{0,60}\bapprov|\bapprov\w*\b.{0,60}\bopen ballot\b/isu', $said)
            // W-0911: the words that start the board chair ballot. The ranking is public only after the person casts it.
            || (bool) preg_match('/\b(cast|rank|mark|vote for) (my|a|the) (?:board )?chair\b/iu', $said)
            // Ruling 2026-12-19 (`voice-ballot-kinds`): a yes or a no said with the word referendum is a ballot choice.
            || (bool) preg_match('/\breferendum\b.{0,80}\b(yes|no)\b|\b(yes|no)\b.{0,80}\breferendum\b/isu', $said);
    }

    /**
     * True when the words of the person's language state a ballot choice. This only adds to the English
     * patterns of isBallot(), which run in every language: when in doubt the turn is not kept.
     */
    private static function ballotWords(string $said): bool
    {
        $lex = \App\Services\Assistant\Voice\CommandWords::current();
        if ($lex->locale === 'en') {
            return false;
        }
        $t = \App\Services\Assistant\Voice\CommandWords::norm(str_replace('’', "'", $said));

        return $lex->holds('ballot_words', $t)
            || ($lex->holds('ballot_rank_words', $t) && $lex->holds('ballot_place_words', $t))
            // Every word that BallotTools reads as a yes or a no: "a favor" is a ballot choice as much as "sí".
            || ($lex->holds('ballot_question_words', $t) && ($lex->holds('ballot_yes_no', $t) || $lex->holds('referendum_yes', $t) || $lex->holds('referendum_no', $t)));
    }

    /**
     * Tool arguments with every secret field removed. A field is secret when its name holds a
     * secret word. The other values pass the text rule, so a key pasted into a plain field is
     * removed too. Only a small, shallow copy is kept.
     *
     * @param  array<array-key, mixed>  $args
     * @return array<array-key, mixed>
     */
    public static function args(array $args, int $depth = 0): array
    {
        $out = [];
        foreach (array_slice($args, 0, 24, true) as $name => $value) {
            if (is_string($name) && self::secretName($name)) {
                $out[$name] = self::MARK;
            } elseif (is_array($value)) {
                $out[$name] = $depth >= 2 ? self::MARK : self::args($value, $depth + 1);
            } elseif (is_string($value)) {
                $out[$name] = mb_substr(self::text($value), 0, 300);
            } elseif (is_scalar($value) || $value === null) {
                $out[$name] = $value;
            }
        }

        return $out;
    }

    private static function secretName(string $name): bool
    {
        $name = strtolower($name);
        foreach (self::SECRET_NAMES as $word) {
            if (str_contains($name, $word)) {
                return true;
            }
        }

        return false;
    }
}
