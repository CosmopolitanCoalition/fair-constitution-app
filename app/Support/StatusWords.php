<?php

namespace App\Support;

/**
 * Plain words for a stored state.
 *
 * A row's status column holds a short code such as `ranked_open` or
 * `jury_empaneled`. A page shows the person a plain, translated word instead.
 * The API payload keeps the code; only the visible label comes from here.
 */
final class StatusWords
{
    /** Stored state => the English word a person reads (a key of lang/en.json). */
    private const WORDS = [
        'accepted' => 'Accepted',
        'active' => 'Active',
        'adjourned' => 'Adjourned',
        'adopted' => 'Adopted',
        'appealed' => 'Appealed',
        'appointed' => 'Appointed',
        'approval_open' => 'Approval open',
        'audit_rerun' => 'Audit running again',
        'cancelled' => 'Cancelled',
        'certified' => 'Certified',
        'closed' => 'Closed',
        'created' => 'Created',
        'decided' => 'Decided',
        'deliberation' => 'In deliberation',
        'delegated' => 'Delegated',
        'dismissed' => 'Dismissed',
        'dissolved' => 'Dissolved',
        'draft' => 'Draft',
        'elected' => 'Elected',
        'failed_quorum' => 'No quorum',
        'filed' => 'Filed',
        'final' => 'Final',
        'finalist_cutoff' => 'Finalist cutoff',
        'forming' => 'Not yet seated',
        'heard' => 'Heard',
        'jury_empaneled' => 'Jury seated',
        'open' => 'Open',
        'order_review' => 'Order under review',
        'paneled' => 'Panel seated',
        'pending' => 'Pending',
        'proposed' => 'Proposed',
        'ranked_open' => 'Ranked voting open',
        'scheduled' => 'Scheduled',
        'seated' => 'Seated',
        'sentenced' => 'Sentenced',
        'superseded' => 'Replaced',
        'tabulating' => 'Counting',
        'verdict_stands' => 'Verdict stands',
        'voting_closed' => 'Voting closed',
    ];

    /** The translated word for a stored state; an unknown state reads as plain words. */
    public static function word(?string $state): string
    {
        $state = (string) $state;
        if ($state === '') {
            return '';
        }

        return __(self::WORDS[$state] ?? ucfirst(str_replace('_', ' ', $state)));
    }

    /** The translated label of an election: its kind and its state. */
    public static function election(?string $kind, ?string $state): string
    {
        return __(':kind · :status', [
            'kind' => __(ucfirst(\App\Models\Election::kindLabel($kind))),
            'status' => self::word($state),
        ]);
    }

    /** @return array<string, string> every English word this class can return */
    public static function words(): array
    {
        return self::WORDS;
    }
}
