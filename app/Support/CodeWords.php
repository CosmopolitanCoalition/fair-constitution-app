<?php

namespace App\Support;

/**
 * Plain words for a stored code, in the language of the reader.
 *
 * A column holds a code such as `worker_cooperative` or `ordinary_bill`. A page shows the person
 * words. The English words are the code with spaces ("worker cooperative"), and they are a key of
 * lang/en.json, so the translation run reaches them. The payload keeps the code.
 *
 * lists() names the codes that go through here. Tests\Support\ServerText::dataTexts keeps an
 * English entry for each of them. A state of a record has its own class: StatusWords.
 */
final class CodeWords
{
    /** The words of a code. With $capital the first letter is a capital. */
    public static function of(?string $code, bool $capital = false): string
    {
        $words = trim(str_replace('_', ' ', (string) $code));
        if ($words === '') {
            return '';
        }
        $words = $capital ? ucfirst($words) : $words;
        // A single word can be the name of a language file (auth, validation): __() then gives a list.
        $line = __($words);

        return is_string($line) ? $line : $words;
    }

    /**
     * The codes that go through of(), by the place that shows them. A list whose name ends with
     * "+" is shown with a capital first letter. The types of a chamber vote come from
     * config/constitution/vote_types.php and the money settings from ConstitutionalValidator.
     *
     * @return array<string, list<string>>
     */
    public static function lists(): array
    {
        return [
            'structure of an organization' => \App\Models\Organization::STRUCTURES,
            'kind of a public record' => \App\Models\PublicRecord::KINDS,
            'subject of a public record' => ['bill', 'bills', 'petition', 'petitions', 'election', 'elections', 'emergency_power', 'referendum_question'],
            'money setting+' => \App\Services\ConstitutionalValidator::MONETARY_KEYS,
        ];
    }
}
