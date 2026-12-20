<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConstitutionalSettings extends Model
{
    protected $table = 'constitutional_settings';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'jurisdiction_id',
        'election_interval_months',
        'voting_method',
        'special_election_min_days',
        'special_election_max_days',
        'legislature_min_seats',
        'legislature_max_seats',
        'legislature_sizing_law',
        // Mixed-autoseed default line-split method (Setup Option 2026-07-17):
        // shortest | vertical_strips | horizontal_strips | community_cells.
        'districting_autoseed_template',
        'supermajority_numerator',
        'supermajority_denominator',
        'max_days_between_meetings',
        // Ruling floor-vote-closing (2026-12-19): hours a floor vote stays open. Empty = the default.
        'floor_vote_hours',
        'emergency_powers_max_days',
        'civil_appointment_years',
        'judicial_appointment_years',
        'judiciary_min_judges_per_race',
        'judiciary_is_elected',
        'worker_rep_min_employees',
        'worker_rep_parity_employees',
        // Ruling mesh-handback-unreachable (2026-12-19, night): days to wait for a node that does not answer. Empty = the value of the mesh.
        'mesh_unreachable_wait_days',
        'residency_confirmation_days',
        'initiative_petition_threshold_pct',
        // Economy defaults (setup-wizard v2). The currency's existence is
        // Art. V §5 root-reserved; these founding defaults are amendable.
        'currency_name',
        'currency_code',
        'currency_symbol',
        'civic_stipend_floor',
        'stipend_bump_cap',
        'pay_node_operator',
        'pay_social_moderator',
        'pay_office_holder',
        'stipend_interval',
        // Phase L (slice L-1) — the monetary levers. Nullable by design so
        // SettingsResolver can actually inherit them up the jurisdiction
        // chain; defaults live in ConstitutionalDefaults, not the DDL.
        'stipend_enabled',
        'stipend_funding_source',
        'stipend_period_days',
        'issuance_rate_bps',
        'inflation_target_bps',
        'type_b_seats_per_child',
        // Operator ruling 2026-12-19 (rubric bill-readings): the number of readings of a bill.
        // Nullable: a place inherits; the default (three) is in BillReadings.
        'bill_readings',
        // Operator ruling 2026-12-19 (rubric appeal-time-limit): the days to appeal a closed case.
        // Nullable: a place inherits; with no value in the chain there is no limit.
        'appeal_period_days',
        // Operator rulings 2026-12-19, night: the hours a committee or board vote stays open, the
        // power of the Speaker over an open floor vote, and the two numbers of a waiting question.
        // Nullable: a place inherits; the defaults are in ChamberVoteService and SessionService.
        'body_vote_hours',
        'speaker_open_vote_power',
        'waiting_question_days',
        'waiting_question_minority_pct',
        // Work row W-1059: the days a jury has to vote when the judge sets no time. Nullable: a
        // place inherits; the default is in JuryVotes.
        'jury_vote_default_days',
        // Work row W-1069: the vouchers that verify a resident. Nullable: a place inherits; the
        // default is in ResidentVerification.
        'residency_vouchers_required',
        // Wave 6 (item 7) — the activation curve + CLK-06 threshold, amendable.
        'critical_population_threshold',
        'activation_tier_enabled',
        'activation_tier_k',
        'activation_tier_exponent',
        'activation_tier_floor',
        'activation_tier_cap',
        // Operator ruling 2026-12-19, night (rubric box-settings-constitutional): the count of confirmed
        // residents at which each institution opens, and the smallest election board. Nullable: a place
        // inherits; the defaults are in InstitutionBreakpoints.
        'breakpoint_committees',
        'breakpoint_executive',
        'breakpoint_court',
        'breakpoint_departments',
        'breakpoint_election_board',
        'election_board_min_members',
        'last_amended_by_act_id',
        'last_amended_at',
        // Phase E (PHASE_E_DESIGN_challenge_law §E.5) — the two-door amendment
        // provenance: which route last amended a setting + the non-legislative
        // process row (NULL for the ordinary F-LEG-031 legislative path).
        'last_amendment_route',
        'last_amendment_process_id',
    ];

    protected $casts = [
        'election_interval_months' => 'integer',
        'legislature_min_seats' => 'integer',
        'legislature_max_seats' => 'integer',
        'supermajority_numerator' => 'integer',
        'supermajority_denominator' => 'integer',
        'max_days_between_meetings' => 'integer',
        'floor_vote_hours' => 'integer',
        'emergency_powers_max_days' => 'integer',
        'civil_appointment_years' => 'integer',
        'judicial_appointment_years' => 'integer',
        'judiciary_min_judges_per_race' => 'integer',
        'judiciary_is_elected' => 'boolean',
        'worker_rep_min_employees' => 'integer',
        'worker_rep_parity_employees' => 'integer',
        'residency_confirmation_days' => 'integer',
        'mesh_unreachable_wait_days' => 'integer',
        'initiative_petition_threshold_pct' => 'float',
        'civic_stipend_floor' => 'integer',
        'stipend_bump_cap' => 'integer',
        'pay_node_operator' => 'integer',
        'pay_social_moderator' => 'integer',
        'pay_office_holder' => 'integer',
        'stipend_enabled' => 'boolean',
        'stipend_period_days' => 'integer',
        'issuance_rate_bps' => 'integer',
        'inflation_target_bps' => 'integer',
        'type_b_seats_per_child' => 'integer',
        'bill_readings' => 'integer',
        'appeal_period_days' => 'integer',
        'body_vote_hours' => 'integer',
        'speaker_open_vote_power' => 'integer',
        'waiting_question_days' => 'integer',
        'waiting_question_minority_pct' => 'integer',
        'jury_vote_default_days' => 'integer',
        'residency_vouchers_required' => 'integer',
        'critical_population_threshold' => 'integer',
        'activation_tier_enabled' => 'integer',
        'activation_tier_k' => 'integer',
        'activation_tier_exponent' => 'integer',
        'activation_tier_floor' => 'integer',
        'activation_tier_cap' => 'integer',
        'breakpoint_committees' => 'integer',
        'breakpoint_executive' => 'integer',
        'breakpoint_court' => 'integer',
        'breakpoint_departments' => 'integer',
        'breakpoint_election_board' => 'integer',
        'election_board_min_members' => 'integer',
        'last_amended_at' => 'datetime',
    ];

    public function jurisdiction(): BelongsTo
    {
        return $this->belongsTo(Jurisdiction::class, 'jurisdiction_id');
    }
}
