<?php

namespace App\Support;

/**
 * Plain names for the amendable settings.
 *
 * A setting is stored under a key such as `max_days_between_meetings`. A page
 * shows a person the name below. The key stays in the payload for the form.
 */
final class SettingLabels
{
    /** Setting key => the English name a person reads (a key of lang/en.json). */
    private const NAMES = [
        'election_interval_months' => 'Months between general elections',
        'voting_method' => 'Voting method',
        'legislature_min_seats' => 'Smallest district (seats)',
        'legislature_max_seats' => 'Largest district (seats)',
        'special_election_min_days' => 'Shortest wait for a special election (days)',
        'special_election_max_days' => 'Longest wait for a special election (days)',
        'supermajority_numerator' => 'Supermajority fraction, top number',
        'supermajority_denominator' => 'Supermajority fraction, bottom number',
        'max_days_between_meetings' => 'Longest gap between meetings (days)',
        'floor_vote_hours' => 'Time a floor vote stays open (hours)',
        'emergency_powers_max_days' => 'Longest emergency power (days)',
        'mesh_unreachable_wait_days' => 'Wait for a node that does not answer (days)',
        'civil_appointment_years' => 'Civil appointment term (years)',
        'judicial_appointment_years' => 'Judicial appointment term (years)',
        'residency_confirmation_days' => 'Days of presence that confirm residency',
        'residency_vouchers_required' => 'Vouchers that verify a resident',
        'initiative_petition_threshold_pct' => 'Petition signatures needed (% of residents)',
        'judiciary_is_elected' => 'Judges are elected',
        'worker_rep_min_employees' => 'Workers for the first worker board seat',
        'worker_rep_parity_employees' => 'Workers for an equal worker share of the board',
        'type_b_seats_per_child' => 'Equal seats per member place',
        'bill_readings' => 'Readings of a bill',
        'appeal_period_days' => 'Time to appeal a closed case (days)',
        'body_vote_hours' => 'Time a committee or board vote stays open (hours)',
        'speaker_open_vote_power' => 'Power of the Speaker over an open floor vote',
        'waiting_question_days' => 'Time a waiting question stays (days)',
        'waiting_question_minority_pct' => 'Members who can require a waiting question to be put (%)',
        'jury_vote_default_days' => 'Time a jury has to vote when the judge sets none (days)',
        'critical_population_threshold' => 'Residents a place needs to start',
        'breakpoint_committees' => 'Residents at which the committees open',
        'breakpoint_executive' => 'Residents at which the executive opens',
        'breakpoint_court' => 'Residents at which the court opens',
        'breakpoint_departments' => 'Residents at which the departments open',
        'breakpoint_election_board' => 'Residents at which the place forms its own election board',
        'election_board_min_members' => 'Smallest election board',
    ];

    /** The translated name of a setting; an unknown key reads as plain words. */
    public static function name(string $key): string
    {
        return __(self::NAMES[$key] ?? ucfirst(str_replace('_', ' ', $key)));
    }

    /**
     * The settings a person may name, each with its plain name.
     *
     * @param  list<string>  $keys
     * @return list<array{key: string, label: string}>
     */
    public static function options(array $keys): array
    {
        return array_values(array_map(fn (string $key) => ['key' => $key, 'label' => self::name($key)], $keys));
    }

    /** @return array<string, string> */
    public static function names(): array
    {
        return self::NAMES;
    }
}
