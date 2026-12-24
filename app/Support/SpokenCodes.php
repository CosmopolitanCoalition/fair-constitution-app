<?php

namespace App\Support;

/**
 * Plain words for a stored code inside a sentence the assistant says: "You are the defendant",
 * "paid 5.00, levy". The words are lower case, because they stand in the middle of a sentence.
 * App\Support\StatusWords holds the labels a page shows on their own.
 *
 * Every word is a key of lang/en.json (pinned by tests/Unit/SpokenAnswerTextTest.php). A code that
 * is not listed is shown with spaces.
 */
final class SpokenCodes
{
    /** group => stored code => the English words */
    public const WORDS = [
        'party_role' => ['prosecution' => 'prosecution', 'plaintiff' => 'plaintiff', 'defendant' => 'defendant', 'respondent' => 'respondent',
            'intervenor' => 'intervenor', 'accused' => 'accused'],
        'case_kind' => ['civil' => 'civil', 'criminal' => 'criminal', 'administrative' => 'administrative', 'constitutional' => 'constitutional',
            'order_review' => 'order review', 'org_dissolution' => 'org dissolution'],
        'org_type' => ['political_party' => 'political party', 'business' => 'business', 'nonprofit' => 'nonprofit', 'common_good_corp' => 'common good corp',
            'informal' => 'informal', 'household' => 'household'],
        'entry_kind' => ['transfer' => 'transfer', 'order' => 'order', 'stipend' => 'stipend', 'levy' => 'levy', 'dues' => 'dues', 'grant' => 'grant', 'donation' => 'donation'],
        'account_status' => ['frozen' => 'frozen', 'closed' => 'closed'],
        'watch_state' => ['open' => 'open', 'closed' => 'closed', 'on' => 'on', 'off' => 'off', 'locked' => 'locked', 'unlocked' => 'unlocked', 'home' => 'home', 'away' => 'away',
            'arrived' => 'here', 'done' => 'done', 'motion' => 'seeing motion', 'wet' => 'wet', 'dry' => 'dry', 'playing' => 'playing', 'paused' => 'paused', 'idle' => 'idle'],
    ];

    /** The words for a code, in the language of the reader. */
    public static function word(string $group, string $code): string
    {
        return __(self::WORDS[$group][$code] ?? str_replace('_', ' ', $code));
    }
}
