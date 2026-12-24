<?php

namespace App\Services;

use App\Domain\Engine\ConstitutionalViolation;

/*
 * THE RULE NEVER WAITS ON THE TRANSLATOR (2026-12-18). The refusals below pass
 * their text through __(). With no translator bound (a plain unit test, an
 * early boot, a bare worker) the global helper throws a container error
 * before the ConstitutionalViolation is built, so the refusal is lost. This
 * namespace-level __() is the one the calls in this file resolve to. With a
 * translator bound it hands the call to Laravel's helper unchanged. With none
 * it returns the source text with its :placeholders filled. The decision, the
 * exception class and the citation are the same in both cases.
 */
if (! function_exists(__NAMESPACE__.'\\__')) {
    function __($key = null, $replace = [], $locale = null)
    {
        if (\Illuminate\Container\Container::getInstance()->bound('translator')) {
            return \__($key, $replace, $locale);
        }
        if (! is_string($key)) {
            return $key;
        }
        $pairs = [];
        foreach ((array) $replace as $name => $value) {
            $pairs[':'.$name] = (string) $value;
        }

        return strtr($key, $pairs);
    }
}

/**
 * ╔═══════════════════════════════════════════════════════════════════════╗
 * ║ PROTECTED FILE — CONSTITUTIONAL REVIEW REQUIRED BEFORE MODIFICATION   ║
 * ║                                                                       ║
 * ║ This service is part of the hardened layer (CLAUDE.md "Protected     ║
 * ║ Files"). It encodes rules that no UI, admin panel, or legislative    ║
 * ║ act may change. Changes require constitutional review and must keep  ║
 * ║ the constitutional test suite green.                                 ║
 * ╚═══════════════════════════════════════════════════════════════════════╝
 *
 * Hardened-rule checks invoked by the ConstitutionalEngine before any
 * handler runs. Phase A rules:
 *
 *  - settings.bounds      — hardened min/max (or whitelist) per amendable
 *                           key. Bounds sourced from ConstitutionalDefaults
 *                           (HARD_FLOOR/HARD_CEILING), the
 *                           constitutional_settings migration defaults, and
 *                           the CLAUDE.md hard-constraints table.
 *  - seats.range          — 5–9 seats per district/voter pool (Art. II §2).
 *  - supermajority        — ceil(serving × 2/3), never below majority + 1
 *                           where majority = floor(serving/2) + 1 (Art. VII).
 *                           Denominator is ALL serving members, never those
 *                           present.
 *  - rights.automatic     — the residency forms may NEVER carry eligibility
 *                           conditions beyond jurisdictional association
 *                           (Art. I — voting and candidacy are absolute
 *                           rights of residency).
 *
 * Phase B rules (WI-B4, PHASE_B_DESIGN_schema_lifecycle §C):
 *
 *  - elections.race_structure — chamber races 5–9 seats, `single` exactly
 *                           1, at-large never above the legislature max
 *                           (Art. II §2, §8 — subdivision mandatory above
 *                           the max).
 *  - rights.automatic     — extended to candidacy: F-IND-011 and F-ELB-002
 *                           join the guard; rejection knows the single
 *                           ground 'no_residency_association' (Art. I).
 *
 * Phase C rules (PHASE_C_DESIGN_chamber_ops §G.3 — additive pure asserts;
 * supermajority()/quorum() remain THE only threshold functions and are
 * untouched):
 *
 *  - speaker.tiebreak_only — the Speaker remains a serving member (every
 *                           denominator) but casts ONLY when the vote is
 *                           in tie state: every other serving member's
 *                           cast resolved AND yes == no (Art. II §3).
 *                           assertSpeakerTieState() is the rule; the
 *                           chamber vote engine calls it before any
 *                           F-SPK-004 cast records.
 *  - removal.presider     — a removal proceeding is never presided over
 *                           by its own subject (Art. II §3); the chamber
 *                           designates a substitute presider for the
 *                           Speaker's own case.
 *  - committees.kind_split — bicameral committees mirror the chamber-kind
 *                           ratio: split present, totals the seat count,
 *                           each kind ≥ 1 whenever seats ≥ 2 (Art. V §3 —
 *                           per-kind dual agreement must never be vacuous
 *                           at committee stage, q-ledger #q7).
 *  - vacancy.declarer     — F-LEG-036: the Speaker or the system may
 *                           declare any current seat vacant; a plain
 *                           legislator only their OWN (resignation) —
 *                           declaration is never a weapon (Art. II §5 ·
 *                           as implemented).
 *  - session.agenda_order — the locked agenda head (emergency review,
 *                           constitutional matters) is immutable and
 *                           precedes all general business (Art. II §2).
 *
 * Phase C batch 2 rules (PHASE_C_DESIGN_votes_laws §D/§F — additive):
 *
 *  - emergency.civic_process_shield — emergency powers cannot disrupt any
 *                           civic process (Art. II §7). Three mechanisms:
 *                           (1) structural absence — no API anywhere can
 *                           defer an election, session, ballot, or
 *                           residency process (architecture-pinned);
 *                           (2) protected-form invariance — filings of
 *                           EMERGENCY_PROTECTED_FORMS may never carry
 *                           emergency_power_id / enabling_* keys;
 *                           (3) forward rule — only forms declared in
 *                           EMERGENCY_ENABLED_FORMS may cite a power as
 *                           enabling authority (empty in Phase C; Phase D
 *                           executive orders register there).
 *  - referendum.shield    — CLK-19 (Art. II §6): an act passed by
 *                           population supermajority is immune to
 *                           legislative modification/repeal until the
 *                           next general election certifies. Evaluated at
 *                           FILING time (F-LEG-034) against
 *                           laws.shield_expires_with_election_id — no
 *                           timer exists; the gate IS the clock.
 */
class ConstitutionalValidator
{
    /**
     * rights.automatic guard — forms that establish or exercise the
     * automatic rights chain (R-02 → R-03 → R-04). Filings of these forms
     * may never carry eligibility conditions beyond jurisdictional
     * association. Art. I. The constitutional test suite pins this list.
     *
     * Phase B (WI-B4, PHASE_B_DESIGN_schema_lifecycle §C) extends the
     * guard to CANDIDACY — registration and board validation are
     * rights-automatic exactly like the residency forms: association is
     * the only gate, rejection knows a single ground.
     */
    public const RIGHTS_AUTOMATIC_FORMS = [
        'F-IND-003', // Residency Declaration
        'F-IND-005', // GPS Residency Ping
        'F-IND-006', // Residency Verification Confirmation
        'F-IND-011', // Candidacy Registration (Phase B)
        'F-ELB-002', // Candidate Validation (Phase B)
        // Phase E (PHASE_E_DESIGN_challenge_law §B.1) — the constitutional
        // challenge is an absolute right of every inhabitant (Art. IV §5.1 +
        // Art. I): no fee, no eligibility test beyond residency association. A
        // filing that smuggles ANY eligibility ground is unconstitutional.
        'F-IND-016', // Constitutional Challenge Filing
    ];

    /**
     * settings.dual_door (HARDENED — Art. IV §3 / Art. V §2): amendable
     * settings the constitution gates on MORE than a single legislature's
     * supermajority — they need the constituent door too (Door 2a). A setting
     * in this list CANNOT be amended through Door 1 (ordinary F-LEG-031) alone;
     * the validator rejects an F-LEG-031 setting bill targeting it unless the
     * filing flags requires_constituent_consent. Started minimal
     * (judiciary_is_elected — the one explicitly gated, Art. IV §3) and grows
     * only under constitutional review.
     *
     * Phase L (slice L-1) adds the MONETARY levers. Rationale, on the record:
     * the people who receive a civic stipend overlap heavily with the
     * legislators who would set its size, so Door 1 alone lets a chamber vote
     * itself a raise. Door 2a pulls that decision out to the constituent
     * jurisdictions whose money it is. This is the anti-self-dealing rail and
     * it is the reason monetary policy is a legislative lever rather than an
     * admin knob (Art. V §5 reserves currency and its regulation to the root).
     *
     * Pinned by Art4Section5Test (membership) and SettingsBoundsTest (the
     * exact bounds registry). NOTE: the docblock previously named
     * "AmendmentDualDoorTest" — no such test exists, and never did.
     */
    public const DUAL_DOOR_KEYS = [
        'judiciary_is_elected',
        // Phase L — monetary levers (see MONETARY_KEYS below; same set).
        'stipend_enabled',
        'stipend_funding_source',
        'civic_stipend_floor',
        'stipend_bump_cap',
        'pay_node_operator',
        'pay_social_moderator',
        'pay_office_holder',
        'stipend_interval',
        'stipend_period_days',
        'issuance_rate_bps',
        'inflation_target_bps',
    ];

    /**
     * Payload keys that would smuggle an eligibility condition into a
     * rights-automatic form. (Phase B adds the candidacy-shaped riders;
     * F-ELB-002's `rejection_reason` is deliberately NOT here — it is
     * value-checked instead: the single permissible ground.)
     */
    private const FORBIDDEN_ELIGIBILITY_KEYS = [
        'eligibility',
        'eligibility_conditions',
        'fee',
        'payment_required',
        'precondition',
        'preconditions',
        'qualification',
        'qualifications',
        'requires_identity_verification',
        'ground',
        'grounds',
        'disqualification',
        'criminal_record',
    ];

    /**
     * settings.bounds — hardened bounds per amendable key (F-LEG-031).
     *
     * 'min'/'max' = inclusive numeric bounds; 'allowed' = value whitelist.
     * Citations are the constitutional basis recorded with rejections.
     *
     * Sources: ConstitutionalDefaults::HARD_FLOOR/HARD_CEILING, the
     * create_constitutional_settings migration defaults, CLAUDE.md
     * hard-constraints + amendable-settings tables. Bounds without an
     * explicit constitutional number are Phase A sanity rails, marked
     * 'as implemented'; cross-field rules (min ≤ max, civil/judicial
     * lockstep) land with the bill machinery in Phase C.
     */
    public const SETTING_BOUNDS = [
        'election_interval_months' => ['min' => 1, 'max' => 60, 'citation' => 'Art. II §2'],
        // Proportionality ratchet: replaceable only by a MORE proportional
        // method. Whitelist grows solely via constitutional review.
        'voting_method' => ['allowed' => ['stv_droop'], 'citation' => 'Art. II §2'],
        'special_election_min_days' => ['min' => 1, 'max' => 180, 'citation' => 'Art. II §5'],
        'special_election_max_days' => ['min' => 1, 'max' => 180, 'citation' => 'Art. II §5'],
        'legislature_min_seats' => [
            'min' => ConstitutionalDefaults::HARD_FLOOR,
            'max' => ConstitutionalDefaults::HARD_CEILING,
            'citation' => 'Art. II §2',
        ],
        'legislature_max_seats' => [
            'min' => ConstitutionalDefaults::HARD_FLOOR,
            'max' => ConstitutionalDefaults::HARD_CEILING,
            'citation' => 'Art. II §2',
        ],
        'legislature_sizing_law' => ['allowed' => ['cube_root'], 'citation' => 'Art. II §2 · as implemented'],
        // Fraction must stay in (1/2, 1]; the supermajority() clamp
        // additionally guarantees the result never drops below majority+1.
        'supermajority_numerator' => ['min' => 1, 'max' => 255, 'citation' => 'Art. VII'],
        'supermajority_denominator' => ['min' => 2, 'max' => 255, 'citation' => 'Art. VII'],
        'max_days_between_meetings' => ['min' => 1, 'max' => 90, 'citation' => 'Art. II §2'],
        // Ruling floor-vote-closing (operator, 2026-12-19): a floor vote closes at a set
        // time. The hours from opening to closing, default 24 (ChamberVoteService). The
        // Speaker may set a time per vote inside the same range. One hour is the floor so
        // that no vote can be closed at once; one week is the ceiling. The Template names
        // no number, so the range is 'as implemented'.
        'floor_vote_hours' => ['min' => 1, 'max' => 168, 'citation' => 'Art. II §2 · as implemented'],
        'emergency_powers_max_days' => ['min' => 1, 'max' => 90, 'citation' => 'Art. II §7'],
        'civil_appointment_years' => ['min' => 1, 'max' => 10, 'citation' => 'Art. II §9'],
        'judicial_appointment_years' => ['min' => 1, 'max' => 10, 'citation' => 'Art. IV §1'],
        'judiciary_min_judges_per_race' => ['min' => 5, 'max' => 99, 'citation' => 'Art. IV §1'],
        // Flipping to elected requires supermajority + constituent
        // supermajority — that PROCESS gate lands in Phase C; the bounds
        // check here only constrains the value domain.
        'judiciary_is_elected' => ['allowed' => [true, false], 'citation' => 'Art. IV §1'],
        // Raising the first-seat threshold above 100 would weaken worker
        // representation below the constitutional floor; lowering is fine.
        'worker_rep_min_employees' => ['min' => 1, 'max' => 100, 'citation' => 'Art. III §6'],
        'worker_rep_parity_employees' => ['min' => 1, 'max' => 2000, 'citation' => 'Art. III §6'],
        // Wave 6 (item 7) — structural keys. The Type B ladder steps 5 → 2 and
        // never below 2 (CLAUDE.md Bicameral Support); the activation curve's
        // rails are ActivationTierService's absolute floor and cap.
        'type_b_seats_per_child' => ['min' => 2, 'max' => 9, 'citation' => 'Art. V §3 · as implemented'],
        'critical_population_threshold' => ['min' => 1, 'max' => 1000000000, 'citation' => 'Art. II §1 · as implemented'],
        'activation_tier_enabled' => ['min' => 0, 'max' => 1, 'citation' => 'Art. II §1 · as implemented'],
        'activation_tier_k' => ['min' => 1, 'max' => 1000000, 'citation' => 'Art. II §1 · as implemented'],
        'activation_tier_exponent' => ['min' => 1, 'max' => 10, 'citation' => 'Art. II §1 · as implemented'],
        'activation_tier_floor' => ['min' => 1, 'max' => 1000000, 'citation' => 'Art. I · as implemented'],
        'activation_tier_cap' => ['min' => 1, 'max' => 1000000, 'citation' => 'Art. I · as implemented'],
        'residency_confirmation_days' => ['min' => 1, 'max' => 365, 'citation' => 'Art. I · as implemented'],
        // Work row W-1069 (desk, 2026-12-20, rubric residency-who-verifies): the number of verified
        // residents who vouch for a person before that person is verified (default 2,
        // ResidentVerification). A verification removes the wait above and nothing else: it is
        // never a condition of the vote or of candidacy (Art. I). The Template names no number.
        'residency_vouchers_required' => ['min' => 1, 'max' => 20, 'citation' => 'Art. I · as implemented'],
        // Ruling mesh-handback-unreachable (operator, 2026-12-19, night): the days a box waits
        // for a node that does not answer. The node operators agree on the value of the mesh
        // (MeshSettings, 7 days from the desk); a seated legislature may set another value for
        // its place here. Zero means no wait. The Template names no number.
        'mesh_unreachable_wait_days' => ['min' => 0, 'max' => 365, 'citation' => 'Art. V §2 · as implemented'],
        'initiative_petition_threshold_pct' => ['min' => 0.01, 'max' => 100, 'citation' => 'Art. II §6'],
        // Phase B (WI-B4) — the open-ballot phase settings (B-12):
        // CLK-21 finalist count X = multiplier × seats.
        'finalist_multiplier' => ['min' => 1, 'max' => 10, 'citation' => 'Art. II §2 · as implemented'],
        'ranked_window_days' => ['min' => 1, 'max' => 60, 'citation' => 'Art. II §2 · as implemented'],
        'approval_min_days' => ['min' => 1, 'max' => 365, 'citation' => 'Art. II §2 · as implemented'],
        // Operator ruling 2026-12-19 (rubric bill-readings): the readings of a bill. The first
        // reading at introduction always happens; a body may set two or three (the default).
        'bill_readings' => ['min' => 1, 'max' => 3, 'citation' => 'Art. II §2 · as implemented'],
        // Operator ruling 2026-12-19 (rubric appeal-time-limit): the days a party has to appeal a
        // closed case. 0 means no limit, which is also the reading of an empty value (the default).
        // Ten years is the ceiling, the longest term of a judge. Operator ruling 2026-12-19, night
        // (rubric appeal-period-shortest): a limit that is set is 7 days or more ('shortest').
        'appeal_period_days' => ['min' => 0, 'max' => 3650, 'shortest' => 7, 'citation' => 'Art. II §8 · as implemented'],
        // Operator rulings 2026-12-19, night (rubric vote-closing-committee-board, speaker-early-close,
        // waiting-question-timer). The hours a vote of a committee or a board stays open (default 72).
        // The power of the Speaker over an open floor vote: 2 ends or moves it (the default), 1 moves
        // its closing time only, 0 none. The days a waiting question stays (default 30), and the
        // share of the serving members, in percent, that requires that it be put (default 20).
        'body_vote_hours' => ['min' => 1, 'max' => 720, 'citation' => 'Art. II §2 · as implemented'],
        'speaker_open_vote_power' => ['min' => 0, 'max' => 2, 'citation' => 'Art. II §3 · as implemented'],
        'waiting_question_days' => ['min' => 1, 'max' => 365, 'citation' => 'Art. II §2 · as implemented'],
        'waiting_question_minority_pct' => ['min' => 1, 'max' => 50, 'citation' => 'Art. II §2 · as implemented'],
        // Work row W-1059 (desk, 2026-12-20): the days a jury has to vote when the judge sets no
        // time. The default is 7 (JuryVotes). The judge may set another time for a case. One day
        // is the floor; one year is the ceiling. The Template names no number.
        'jury_vote_default_days' => ['min' => 1, 'max' => 365, 'citation' => 'Art. IV §4 · as implemented'],
        // Operator ruling 2026-12-19, night (rubric box-settings-constitutional): institutions start
        // at once and scale with the real population. Each key is the count of confirmed residents at
        // which the institution opens by itself (InstitutionBreakpoints holds the defaults; the sources
        // are in docs/architecture/INSTITUTION_BREAKPOINTS.md). A legislature may create one earlier by
        // an act. The last key is the smallest election board that takes over from the first board
        // (default 3; a board is three people or more). The Template names no number.
        'breakpoint_committees' => ['min' => 1, 'max' => 1000000, 'citation' => 'Art. II §2 · as implemented'],
        'breakpoint_executive' => ['min' => 1, 'max' => 1000000, 'citation' => 'Art. III §1 · as implemented'],
        'breakpoint_court' => ['min' => 1, 'max' => 1000000, 'citation' => 'Art. IV §1 · as implemented'],
        'breakpoint_departments' => ['min' => 1, 'max' => 1000000, 'citation' => 'Art. II §9 · as implemented'],
        'breakpoint_election_board' => ['min' => 1, 'max' => 1000000, 'citation' => 'Art. II §8 · as implemented'],
        'election_board_min_members' => ['min' => 3, 'max' => 99, 'citation' => 'Art. II §8 · as implemented'],
        // ── Phase L (slice L-1) — the monetary levers ────────────────────
        // The Template is SILENT on basic income, on compensation for office,
        // and on every rate: no clause mandates, forbids or sizes any of it.
        // So each key below is [POLICY] — the player base's to set, never the
        // app's — and the citation records the clause that AUTHORISES the
        // lever, not one that requires the payment. Art. II §9 creates the
        // Treasury that manages the money; Art. V §5 reserves currency and its
        // regulation to the root jurisdiction.
        //
        // All of them are DUAL_DOOR_KEYS: the recipients of a stipend overlap
        // the legislators who set it, so the constituents whose money it is
        // must consent too. That is the anti-self-dealing rail, and it is the
        // whole reason these are levers and not admin knobs.
        //
        // Ranges are sanity rails, not constitutional numbers — the currency
        // is abstract and unit-less, so any ceiling here is 'as implemented'.
        // The real protection on stacking is the cross-field rule below
        // (Σ pay_* ≤ stipend_bump_cap), which the setup wizard never had.
        'stipend_enabled' => ['allowed' => [true, false], 'citation' => 'Art. II §9 · [POLICY]'],
        'stipend_funding_source' => [
            'allowed' => ['minted', 'treasury_draw'],
            'citation' => 'Art. V §5 · [POLICY]',
        ],
        'civic_stipend_floor' => ['min' => 0, 'max' => 1000000, 'citation' => 'Art. II §9 · [POLICY]'],
        'stipend_bump_cap' => ['min' => 0, 'max' => 1000000, 'citation' => 'Art. II §9 · [POLICY]'],
        'pay_node_operator' => ['min' => 0, 'max' => 1000000, 'citation' => 'Art. II §9 · [POLICY]'],
        'pay_social_moderator' => ['min' => 0, 'max' => 1000000, 'citation' => 'Art. II §9 · [POLICY]'],
        'pay_office_holder' => ['min' => 0, 'max' => 1000000, 'citation' => 'Art. II §9 · [POLICY]'],
        'stipend_interval' => [
            'allowed' => ['monthly', 'quarterly', 'per_cycle'],
            'citation' => 'Art. II §9 · [POLICY]',
        ],
        'stipend_period_days' => ['min' => 1, 'max' => 365, 'citation' => 'Art. II §9 · [POLICY]'],
        // Basis points: 10000 bps = 100%.
        'issuance_rate_bps' => ['min' => 0, 'max' => 10000, 'citation' => 'Art. V §5 · [POLICY]'],
        'inflation_target_bps' => ['min' => 0, 'max' => 10000, 'citation' => 'Art. V §5 · [POLICY]'],
    ];

    /**
     * NO_FEE_FORMS (Art. II §8, HARDENED — Phase L slice L-5).
     *
     * "Individuals cannot be compelled to pay taxes, fees, liens, or costs to
     * exercise their Civic Rights and Obligations."
     *
     * This is the FIRST general no-fee rail in the codebase, not a
     * generalisation of an existing one — a distinction worth stating because
     * the plan of record said otherwise. What existed before was
     * FORBIDDEN_ELIGIBILITY_KEYS, which catches two fee-shaped keys but only
     * on the six RIGHTS_AUTOMATIC_FORMS, only at the top level of a payload,
     * and rejects citing Art. I. That is a rights-automatic ELIGIBILITY guard
     * that happens to catch a fee; it left 102 of 108 forms with no fee guard
     * at all.
     *
     * This rail is DENY-BY-DEFAULT across EVERY form and at ANY nesting
     * depth: no filing may carry a key that makes an act cost money. Money
     * still moves through the economy — but through `amount`, `price`,
     * `rate`, `principal`: fields that describe a transaction, never a toll
     * on an act of citizenship.
     *
     * Why deny-by-default rather than an allow-list of protected forms: a
     * fee attached anywhere is the failure mode. Enumerating which rights
     * deserve protection invites the argument that the others do not.
     */
    public const NO_FEE_FORMS = [
        'fee',
        'fees',
        'payment_required',
        'requires_payment',
        'charge',
        'surcharge',
        'toll',
        'levy_on_filing',
        'filing_fee',
        'cost_to_file',
        'processing_fee',
        'administrative_fee',
        'deposit_required',
        'lien',
    ];

    /**
     * The monetary levers (Phase L). Kept as a named set so the stipend
     * engine, the settings register and the dual-door list all read one
     * source instead of three drifting copies.
     *
     * NOTE currency_name/code/symbol are deliberately ABSENT: they are the
     * currency's identity, not a lever, and they change through a currency
     * definition act of the root (CurrencyService::define) rather than F-LEG-031. SETTING_BOUNDS
     * could not express them anyway — free text has neither a whitelist nor
     * a numeric range, and every bounded key must carry one.
     */
    public const MONETARY_KEYS = [
        'stipend_enabled',
        'stipend_funding_source',
        'civic_stipend_floor',
        'stipend_bump_cap',
        'pay_node_operator',
        'pay_social_moderator',
        'pay_office_holder',
        'stipend_interval',
        'stipend_period_days',
        'issuance_rate_bps',
        'inflation_target_bps',
    ];

    /**
     * emergency.civic_process_shield (Art. II §7) — the forms an emergency
     * power may NEVER touch: the whole individual-rights surface
     * (registration, residency, pings, ballots, petitions, candidacy),
     * candidates, the election board's machinery, session calling/quorum,
     * attendance/votes/vacancies, and the judiciary (Phase E). No handler
     * for these forms may read emergency_powers state, and no filing of
     * them may carry an emergency citation. This list may only ever GROW,
     * under constitutional review; EmergencyCeilingTest pins it.
     */
    public const EMERGENCY_PROTECTED_FORMS = [
        // Individuals — the rights surface (Art. I + Art. II).
        'F-IND-001', 'F-IND-002', 'F-IND-003', 'F-IND-004', 'F-IND-005', 'F-IND-006',
        'F-IND-007', 'F-IND-008', 'F-IND-009', 'F-IND-010', 'F-IND-011', 'F-IND-012',
        'F-IND-013', 'F-IND-014', 'F-IND-015', 'F-IND-016', 'F-IND-017',
        // Candidates.
        'F-CAN-001', 'F-CAN-002', 'F-CAN-003',
        // Election board machinery — elections cannot be touched.
        'F-ELB-001', 'F-ELB-002', 'F-ELB-003', 'F-ELB-004', 'F-ELB-005', 'F-ELB-006',
        // Sessions cannot be suspended; quorum cannot be gamed.
        'F-SPK-001', 'F-SPK-003',
        // Attendance, votes, vacancy machinery.
        'F-LEG-002', 'F-LEG-004', 'F-LEG-005', 'F-LEG-036',
        // Courts (Phase E) — protected from day one.
        'F-JDG-001', 'F-JDG-002', 'F-JDG-003', 'F-JDG-004', 'F-JDG-005',
        'F-JDG-006', 'F-JDG-007', 'F-JDG-008', 'F-JDG-009', 'F-JDG-010',
    ];

    /**
     * The forward rule's allowlist: forms whose handlers may accept
     * enabling_type = 'emergency_power'. Phase D registers the executive
     * branch here (PHASE_D_DESIGN_executive §D): orders (F-EXE-005) and
     * department rules (F-BOG-001) may cite an ACTIVE power as enabling
     * authority — and only within its declared area and duration; the
     * scope rules below + EnablingInstruments enforce the bounds, and
     * emergency-enabled rules EXPIRE with their power (CLK-03 cascade).
     * EmergencyCeilingTest pins this list.
     */
    public const EMERGENCY_ENABLED_FORMS = ['F-BOG-001', 'F-EXE-005'];

    /**
     * order.civic_process_protection (HARDENED — Art. II §7): the
     * target_domain values an executive order may NEVER carry. Kept in
     * the column enum so the ATTEMPT is typed honestly; rejection is
     * unconditional. Semantic evasion is Phase E judicial-review
     * territory — this is the engine-checkable floor.
     */
    public const ORDER_PROTECTED_DOMAINS = [
        'electoral_process',
        'judicial_process',
        'legislative_process',
    ];

    /**
     * Engine entry point: hardened checks for a canonical form filing.
     * Throws ConstitutionalViolation (with citation) on breach; returns
     * silently when the filing is constitutionally permissible.
     */
    public function check(string $canonicalFormId, array $payload): void
    {
        // ORDER MATTERS. guardAutomaticRights runs first so the six
        // rights-automatic forms keep rejecting under Art. I — their guard is
        // narrower and more specific (ANY eligibility condition, not just a
        // fee), and Art4Section5Test pins that citation. guardNoFee is the
        // general rail that catches the other 102 forms, at any depth.
        $this->guardAutomaticRights($canonicalFormId, $payload);
        $this->guardNoFee($canonicalFormId, $payload);
        $this->guardEmergencyCivicProcessShield($canonicalFormId, $payload);

        match ($canonicalFormId) {
            'F-LEG-031' => $this->checkSettingChange($payload),
            'F-LEG-034' => $this->checkReferendumActModification($payload),
            'F-ELB-001' => $this->checkSchedulingOrderRaces($payload),
            'F-ELB-002' => $this->checkValidationGround($payload),
            // Phase D — order pre-issuance scope validation (Art. III §2 ·
            // Art. II §7). Runs at the validator stage, OUTSIDE the engine
            // transaction, so a violation persists its rejection artifacts
            // (rejected_pre_issuance row + public record) BEFORE the
            // rejected=true chain entry and the 422 — the exit-criterion
            // mechanism (design §D "rejection-on-record").
            'F-EXE-005' => $this->checkExecutiveOrder($payload),
            // Phase D — organizations (PHASE_D_DESIGN_organizations §D.2).
            'F-IND-012' => $this->checkOrganizationRegistration($payload),
            'F-ORG-001' => $this->checkOrgProfileManagement($payload),
            'F-LEG-026' => $this->checkMonopolyAcquisition($payload),
            'F-LEG-027' => $this->checkCgcReorgSale($payload),
            // Phase E — cases (PHASE_E_DESIGN_cases_juries §D.2). A criminal
            // re-filing against the same accused for the same act is barred
            // PRE-COMMIT (Art. II §8); the engine records the rejected=true
            // chain row. F-ADV-001 is the advocate's on-behalf case filing.
            'F-IND-017', 'F-ADV-001' => $this->checkCaseFiling($payload),
            // Phase K-1 — the public-square removal carve-out gate (Art. I). A removal is
            // legitimate ONLY under a logged carve-out (judicial order / rights protection);
            // viewpoint or discretionary removal is refused. WHO may invoke (the derived
            // R-19/R-20 judicial office) is the engine's role gate; this enforces the SHAPE.
            'F-SOC-003' => $this->checkSocialRemoval($payload),
            // Phase K-3 (K3-I.4) — the M-5 PHYSICAL-LAW legal-compliance floor (NOT a viewpoint carve-out).
            // A closed legal_basis enum, per-item targeting, an active operator account, the byte-purge
            // reserved to CSAM, and no hash/locator in the payload — all structural, code-hardened.
            'F-SOC-004' => $this->checkLegalComplianceRemoval($payload),
            default => null,
        };
    }

    // -------------------------------------------------------------------------
    // settings.bounds
    // -------------------------------------------------------------------------

    /**
     * F-LEG-031 Amendable Setting Change — validate key + proposed value
     * against the hardened bounds registry. Out-of-range or non-amendable
     * keys are rejected pre-commit with citation.
     */
    public function checkSettingChange(array $payload): void
    {
        $key = $payload['setting_key'] ?? null;
        $value = $payload['value'] ?? null;

        if (! is_string($key) || $key === '') {
            throw new ConstitutionalViolation(__('Amendable setting change requires a setting_key.'),
                'Art. VII'
            );
        }

        if (! array_key_exists($key, self::SETTING_BOUNDS)) {
            throw new ConstitutionalViolation(__('[:key] is not an amendable constitutional setting.', ['key' => $key]),
                'Art. VII'
            );
        }

        // settings.dual_door (Art. IV §3 / Art. V §2): a DUAL_DOOR_KEYS setting
        // cannot be amended through Door 1 (ordinary legislative supermajority)
        // ALONE — it also needs the constituent door (Door 2a). The F-LEG-031
        // setting bill must flag requires_constituent_consent; absent it, the
        // ordinary path is structurally barred (the dual-door requirement
        // cannot be bypassed).
        if (in_array($key, self::DUAL_DOOR_KEYS, true)
            && ($payload['requires_constituent_consent'] ?? false) !== true) {
            throw new ConstitutionalViolation(__('Amending [:key] requires a Supermajority of Constituent Jurisdictions to ALSO consent — it cannot be changed by a single legislature\'s supermajority alone (Art. IV §3).', ['key' => $key]),
                'Art. IV §3'
            );
        }

        // Work row W-0712 (operator ruling C5): a place may choose no Type B seats at all. The
        // value 0 passes only with the consent of the constituent places (the two-door
        // amendment). A filing without that consent is refused. The ladder of 5 to 2 is unchanged.
        if ($key === 'type_b_seats_per_child' && ($value === 0 || $value === 0.0)) {
            if (($payload['requires_constituent_consent'] ?? false) !== true) {
                throw new ConstitutionalViolation(__('Zero Type B seats needs the consent of a supermajority of the constituent places. A single legislature cannot set it alone.'),
                    'Art. V §3'
                );
            }

            return;
        }

        $bounds = self::SETTING_BOUNDS[$key];
        $citation = $bounds['citation'];

        if (isset($bounds['allowed'])) {
            if (! in_array($value, $bounds['allowed'], true)) {
                throw new ConstitutionalViolation(__(':key value :value is not permitted; allowed: :allowed.', ['key' => $key, 'value' => json_encode($value), 'allowed' => json_encode($bounds['allowed'])]),
                    $citation
                );
            }

            return;
        }

        if (! is_int($value) && ! is_float($value)) {
            throw new ConstitutionalViolation(__(':key requires a numeric value, got :value.', ['key' => $key, 'value' => gettype($value)]),
                $citation
            );
        }

        if ($value < $bounds['min'] || $value > $bounds['max']) {
            throw new ConstitutionalViolation(__(':key = :value is outside the hardened range [:min, :max].', ['key' => $key, 'value' => $value, 'min' => $bounds['min'], 'max' => $bounds['max']]),
                $citation
            );
        }

        // A bound with 'shortest': 0 means no limit; a limit that is set is not below 'shortest'.
        if (isset($bounds['shortest']) && $value > 0 && $value < $bounds['shortest']) {
            throw new ConstitutionalViolation(__(':key = :value is too short. Set 0 for no limit, or a number of days from :shortest to :max.', ['key' => $key, 'value' => $value, 'shortest' => $bounds['shortest'], 'max' => $bounds['max']]),
                $citation
            );
        }

        // Co-determination ordering (Art. III §6 — Phase D cross-key
        // guard): the first-seat threshold must stay strictly below the
        // parity threshold or the Art. III §6 interpolation collapses.
        // Companion value defaults to the constitutional 100/2000 when the
        // filing changes only one side (the supermajority-fraction
        // pattern); the enactment-time re-run repeats the check.
        if ($key === 'worker_rep_min_employees' || $key === 'worker_rep_parity_employees') {
            $min = $key === 'worker_rep_min_employees' ? (int) $value : (int) ($payload['worker_rep_min_employees'] ?? 100);
            $parity = $key === 'worker_rep_parity_employees' ? (int) $value : (int) ($payload['worker_rep_parity_employees'] ?? 2000);

            self::assertCodeterminationOrdering($min, $parity);
        }

        // Stipend stacking cap (Phase L cross-key guard): no single role
        // differential may exceed the cap on the SUM of differentials one
        // person can stack. The setup wizard collects these four values with
        // no upper bound and no cross-field rule at all, so the field it
        // labels "max stacked" is decorative today — a founder can set a cap
        // of 20 and a per-role pay of 500. Companion values default to the
        // wizard's own defaults when the filing changes only one side (the
        // supermajority-fraction pattern); the enactment-time re-run repeats
        // the check.
        $payKeys = ['pay_node_operator', 'pay_social_moderator', 'pay_office_holder'];
        if ($key === 'stipend_bump_cap' || in_array($key, $payKeys, true)) {
            $defaults = ['pay_node_operator' => 8, 'pay_social_moderator' => 5, 'pay_office_holder' => 12];
            $cap = $key === 'stipend_bump_cap' ? (int) $value : (int) ($payload['stipend_bump_cap'] ?? 20);

            foreach ($payKeys as $payKey) {
                $pay = $key === $payKey ? (int) $value : (int) ($payload[$payKey] ?? $defaults[$payKey]);

                if ($pay > $cap) {
                    throw new ConstitutionalViolation(__('A role differential (:paykey = :pay) may not exceed the stipend bump cap (:cap) — the cap bounds the SUM a person can stack.', ['paykey' => $payKey, 'pay' => (int) ($pay), 'cap' => (int) ($cap)]),
                        'Art. II §9 · [POLICY]'
                    );
                }
            }
        }

        // Judicial/civil appointment lockstep (Art. IV §1 · Art. II §9 —
        // Phase E cross-key guard): the two term-length settings move
        // together. Companion value defaults to the constitutional 10 when
        // the filing changes only one side; the enactment-time re-run
        // repeats the check.
        if ($key === 'judicial_appointment_years' || $key === 'civil_appointment_years') {
            $judicial = $key === 'judicial_appointment_years' ? (int) $value : (int) ($payload['judicial_appointment_years'] ?? 10);
            $civil = $key === 'civil_appointment_years' ? (int) $value : (int) ($payload['civil_appointment_years'] ?? 10);

            self::assertJudicialCivilLockstep($judicial, $civil);
        }

        // Supermajority fraction must stay strictly above 1/2 and at most 1
        // (Art. VII). Companion value defaults to the constitutional 2/3
        // when the filing changes only one side of the fraction.
        if ($key === 'supermajority_numerator' || $key === 'supermajority_denominator') {
            $numerator = $key === 'supermajority_numerator' ? (int) $value : (int) ($payload['supermajority_numerator'] ?? 2);
            $denominator = $key === 'supermajority_denominator' ? (int) $value : (int) ($payload['supermajority_denominator'] ?? 3);

            if ($denominator < 1 || $numerator * 2 <= $denominator || $numerator > $denominator) {
                throw new ConstitutionalViolation(__('Supermajority fraction :numerator/:denominator must lie in (1/2, 1] — it can never produce a threshold below majority + 1.', ['numerator' => (int) ($numerator), 'denominator' => (int) ($denominator)]),
                    'Art. VII'
                );
            }
        }
    }

    // -------------------------------------------------------------------------
    // seats.range
    // -------------------------------------------------------------------------

    /**
     * 5–9 seats per district / voter pool (Art. II §2). Throws when the
     * count falls outside the hardened band.
     */
    public function assertSeatsInRange(int $seats): void
    {
        if ($seats < ConstitutionalDefaults::HARD_FLOOR || $seats > ConstitutionalDefaults::HARD_CEILING) {
            throw new ConstitutionalViolation(__(':seats seats is outside the constitutional band [:hard_floor, :hard_ceiling] — above :hard_ceiling the body must be subdivided.', ['seats' => (int) ($seats), 'hard_floor' => (int) (ConstitutionalDefaults::HARD_FLOOR), 'hard_ceiling' => (int) (ConstitutionalDefaults::HARD_CEILING)]),
                'Art. II §2'
            );
        }
    }

    // -------------------------------------------------------------------------
    // elections.race_structure (Phase B / WI-B4 — Art. II §2, §8)
    // -------------------------------------------------------------------------

    /**
     * elections.race_structure — design §B.4 ruling, enforced wherever a
     * race is created (F-ELB-001 handler with the resolved max; payload
     * pre-check below with the hardened ceiling):
     *
     *  - type_a DISTRICT races carry 5–9 seats (the hardened district band);
     *  - type_b AT-LARGE races carry 1 to type_b_seats_per_child seats. The
     *    equal-representation ladder sets a uniform rep_floor (5 → 4 → 3 → 2).
     *    A child of population 5 or below contributes min(population, rep_floor)
     *    instead, so a single-resident child's own per-child race carries 1
     *    seat. The 5–9 district band does NOT bind a Type B race (Bicameral
     *    Support, operator ruling 2026-07-29). Type B is one at-large race per
     *    child or per clump, and the generator
     *    (ElectionLifecycleService::createRaces) writes those ladder seats
     *    directly. The validator accepts the same shape;
     *  - `single` races carry exactly 1 seat (individual-executive
     *    exception — fired by Phase D);
     *  - an at-large type_a race (district_id NULL) may never exceed the
     *    legislature's max seats: above the max, subdivision into a
     *    district map is MANDATORY (Art. II §8) — a 10+-seat at-large
     *    race is unconstitutional on its face.
     *
     * $maxSeats is the resolved type_a district ceiling (legislature_max_seats,
     * capped at the hardened 9). $typeBMax is the resolved
     * type_b_seats_per_child (capped at the hardened 9); null uses the hardened
     * ceiling for the F-ELB-001 payload pre-check, and the handler re-checks
     * with the per-jurisdiction resolved value.
     */
    public function checkRaceStructure(string $seatKind, int $seats, ?string $districtId, ?int $maxSeats = null, ?int $typeBMax = null): void
    {
        // The amendable max can never exceed the hardened ceiling.
        $max = min($maxSeats ?? ConstitutionalDefaults::HARD_CEILING, ConstitutionalDefaults::HARD_CEILING);

        if ($seatKind === 'single') {
            if ($seats !== 1) {
                throw new ConstitutionalViolation(__('A \'single\' race elects exactly one seat (got :seats) — the individual-executive exception.', ['seats' => $seats]),
                    'Art. III §2'
                );
            }

            return;
        }

        // Phase D (D-1 recut): the executive-committee race floors at 5
        // with NO ceiling — Art. III §2 states no maximum; the 1–9 band
        // is a chamber (Art. II §2) rule and must not cap it.
        if ($seatKind === 'exec_committee') {
            if ($seats < ConstitutionalDefaults::HARD_FLOOR) {
                throw new ConstitutionalViolation(__('An executive-committee race elects at least 5 seats (got :seats).', ['seats' => $seats]),
                    'Art. III §2'
                );
            }

            return;
        }

        // Type B at-large race (equal representation). The 5–9 district band
        // does NOT bind it (Bicameral Support, operator ruling 2026-07-29). Its
        // seats are the child's ladder contribution: rep_floor for an ordinary
        // child, min(population, rep_floor) for a child of population 5 or
        // below. The uniform rep_floor never drops below 2, but a
        // single-resident child's own per-child race lawfully carries 1 seat.
        // The generator (ElectionLifecycleService::createRaces) emits it, so
        // the validator accepts it. The ceiling is type_b_seats_per_child
        // (hardened 9). No district-band check and no at-large-max check apply.
        // Those are Type A district rules.
        if ($seatKind === 'type_b') {
            $tbMax = min($typeBMax ?? ConstitutionalDefaults::HARD_CEILING, ConstitutionalDefaults::HARD_CEILING);

            if ($seats < 1 || $seats > $tbMax) {
                throw new ConstitutionalViolation(__('A Type B race elects 1 to :tbmax seats (got :seats). The equal-representation ladder does not bind it to the 5 to 9 district band.', ['tbmax' => (int) ($tbMax), 'seats' => (int) ($seats)]),
                    'Art. V §3'
                );
            }

            return;
        }

        if ($seatKind !== 'type_a') {
            throw new ConstitutionalViolation(__('Unknown race seat_kind [:seatkind].', ['seatkind' => $seatKind]),
                'Art. II §2'
            );
        }

        $this->assertSeatsInRange($seats);

        if ($districtId === null && $seats > $max) {
            throw new ConstitutionalViolation(__('An at-large race may not carry :seats seats (max :max) — above the maximum, subdivision into separate voter pools is mandatory.', ['seats' => (int) ($seats), 'max' => (int) ($max)]),
                'Art. II §8'
            );
        }
    }

    /**
     * F-ELB-001 payload pre-check: any explicit race list must satisfy
     * the race-structure rule at the hardened ceiling. The handler
     * re-validates with the per-jurisdiction resolved max.
     */
    private function checkSchedulingOrderRaces(array $payload): void
    {
        $races = $payload['races'] ?? null;

        if (! is_array($races)) {
            return;
        }

        foreach ($races as $race) {
            $race = (array) $race;

            $this->checkRaceStructure(
                (string) ($race['seat_kind'] ?? 'type_a'),
                (int) ($race['seats'] ?? 0),
                isset($race['district_id']) ? (string) $race['district_id'] : null,
            );
        }
    }

    /**
     * F-ELB-002 — Art. I: the ONLY permissible rejection ground is
     * 'no_residency_association'. A filing that names any other ground is
     * rejected pre-commit (the DB CHECK is the last line; this is the
     * first). The handler additionally rejects a 'reject' decision against
     * a candidate whose residency IS satisfied.
     */
    private function checkValidationGround(array $payload): void
    {
        $ground = $payload['rejection_reason'] ?? null;

        if (($payload['decision'] ?? null) === 'reject'
            && $ground !== null
            && $ground !== 'no_residency_association') {
            throw new ConstitutionalViolation(__('Candidacy rejection knows a single permissible ground — no_residency_association. Ground :ground is unconstitutional (candidacy is an absolute right of residency).', ['ground' => json_encode($ground)]),
                'Art. I'
            );
        }
    }

    // -------------------------------------------------------------------------
    // supermajority / quorum (Art. VII, Art. II §2)
    // -------------------------------------------------------------------------

    /**
     * Supermajority threshold over ALL serving members (never just those
     * present): ceil(serving × numerator/denominator), clamped so it can
     * never fall below majority + 1, i.e. floor(serving/2) + 2.
     * Operator ruling 2026-09-20: one/two serving members require unanimity;
     * a threshold may not demand a nonexistent extra member in those bodies.
     *
     *   supermajority(8) = 6   supermajority(9) = 6   supermajority(6) = 5
     */
    public static function supermajority(int $serving, int $numerator = 2, int $denominator = 3): int
    {
        if ($serving === 1 || $serving === 2) {
            return $serving;
        }
        $fraction = intdiv($serving * $numerator + $denominator - 1, $denominator); // integer ceil
        $majorityPlus1 = intdiv($serving, 2) + 2;

        return max($fraction, $majorityPlus1);
    }

    /**
     * Quorum: majority of ALL serving members = floor(serving/2) + 1
     * (Art. II §2). Vacancies stay in the denominator.
     */
    public static function quorum(int $serving): int
    {
        return intdiv($serving, 2) + 1;
    }

    // -------------------------------------------------------------------------
    // Phase C — chamber-operations rules (pure asserts; design §G.3)
    // -------------------------------------------------------------------------

    /**
     * speaker.tiebreak_only (Art. II §3) — the Speaker votes ONLY to break
     * a tie. Tie state: every other serving member's cast is resolved (all
     * have cast, or the vote is closing with non-casters counting as part
     * of the unchanged peg denominator) AND yes == no. The tie-break never
     * manufactures a supermajority — the outcome is recomputed against the
     * UNCHANGED peg threshold afterwards; this assert only gates whether
     * the Speaker's cast may record at all.
     */
    public static function assertSpeakerTieState(int $yes, int $no, bool $allOtherCastsResolved): void
    {
        if (! $allOtherCastsResolved) {
            throw new ConstitutionalViolation(__('The Speaker votes only on ties — other serving members have not yet resolved their casts.'),
                'Art. II §3'
            );
        }

        if ($yes !== $no) {
            throw new ConstitutionalViolation(__('The Speaker votes only on ties — the vote stands :yes yes / :no no, which is not a tie.', ['yes' => (int) ($yes), 'no' => (int) ($no)]),
                'Art. II §3'
            );
        }
    }

    /**
     * removal.presider (Art. II §3) — a removal proceeding may never be
     * presided over by its own subject. The subject identity is the
     * member row for legislature subjects; callers pass the resolved ids.
     */
    public static function assertRemovalPresider(string $presiderMemberId, string $subjectType, string $subjectId): void
    {
        if ($subjectType === 'legislature_members' && $presiderMemberId === $subjectId) {
            throw new ConstitutionalViolation(__('No one presides over their own removal proceeding — the chamber must designate a substitute presider.'),
                'Art. II §3'
            );
        }
    }

    /**
     * committees.kind_split (Art. V §3) — bicameral committees mirror the
     * chamber-kind ratio: a split must be present, total the seat count,
     * and give each kind at least one seat whenever seats ≥ 2 (a committee
     * containing one kind makes per-kind dual agreement vacuous at the
     * committee stage — q-ledger #q7). Unicameral committees carry no split.
     */
    public static function assertCommitteeKindSplit(int $seats, ?int $typeASeats, ?int $typeBSeats, bool $bicameral): void
    {
        if (! $bicameral) {
            if ($typeASeats !== null || $typeBSeats !== null) {
                throw new ConstitutionalViolation(__('A unicameral chamber\'s committees carry no kind split.'),
                    'Art. V §3'
                );
            }

            return;
        }

        if ($typeASeats === null || $typeBSeats === null) {
            throw new ConstitutionalViolation(__('A bicameral chamber\'s committees must carry a type_a/type_b seat split (Art. V §3 mirror).'),
                'Art. V §3'
            );
        }

        if ($typeASeats + $typeBSeats !== $seats) {
            throw new ConstitutionalViolation(__('Committee kind split :typeaseats + :typebseats must total the :seats seats.', ['typeaseats' => (int) ($typeASeats), 'typebseats' => (int) ($typeBSeats), 'seats' => (int) ($seats)]),
                'Art. V §3'
            );
        }

        if ($seats >= 2 && ($typeASeats < 1 || $typeBSeats < 1)) {
            throw new ConstitutionalViolation(__('Every committee of 2+ seats must seat both chamber kinds — per-kind dual agreement may never be vacuous.'),
                'Art. V §3'
            );
        }
    }

    /**
     * vacancy.declarer (Art. II §5 · as implemented) — F-LEG-036: the
     * Speaker or the system may declare any current seat vacant; a plain
     * legislator may declare only their OWN seat (resignation). Prevents
     * declaration-as-weapon.
     */
    public static function assertVacancyDeclarer(bool $isSystem, bool $isSpeaker, bool $ownSeat): void
    {
        if ($isSystem || $isSpeaker || $ownSeat) {
            return;
        }

        throw new ConstitutionalViolation(__('A legislator may declare only their own seat vacant (resignation); declaring another member\'s seat requires the Speaker or the system.'),
            'Art. II §5 · as implemented'
        );
    }

    /**
     * session.agenda_order (Art. II §2) — the locked agenda head is
     * immutable: every locked item of the current agenda must appear
     * unchanged, in order, at the head of the proposed agenda. Items are
     * arrays carrying at least `kind` and `locked`; locked items are
     * compared by their stable identity keys (kind, ref_type, ref_id).
     *
     * @param  list<array<string, mixed>>  $current
     * @param  list<array<string, mixed>>  $proposed
     */
    public static function assertAgendaOrder(array $current, array $proposed): void
    {
        $identity = fn (array $item): string => json_encode([
            'kind' => $item['kind'] ?? null,
            'ref_type' => $item['ref_type'] ?? null,
            'ref_id' => $item['ref_id'] ?? null,
        ]);

        $lockedHead = array_values(array_filter($current, fn ($item) => (bool) (((array) $item)['locked'] ?? false)));

        foreach ($lockedHead as $position => $item) {
            $candidate = $proposed[$position] ?? null;

            if ($candidate === null
                || ! (bool) (((array) $candidate)['locked'] ?? false)
                || $identity((array) $candidate) !== $identity((array) $item)) {
                throw new ConstitutionalViolation(__('The locked agenda head (emergency review, constitutional matters) is immutable and precedes all general business — agenda filings may only reorder or insert after it.'),
                    'Art. II §2'
                );
            }
        }

        // No NEW locked items may be smuggled in by a filing either.
        $proposedLocked = array_filter($proposed, fn ($item) => (bool) (((array) $item)['locked'] ?? false));

        if (count($proposedLocked) !== count($lockedHead)) {
            throw new ConstitutionalViolation(__('Agenda filings may not add or remove locked items — the locked head is engine-composed.'),
                'Art. II §2'
            );
        }
    }

    // -------------------------------------------------------------------------
    // emergency.civic_process_shield (Art. II §7 — Phase C batch 2)
    // -------------------------------------------------------------------------

    /**
     * Pure form of the shield (pinned by EmergencyCeilingTest):
     *  - a PROTECTED form may never carry an emergency citation key
     *    (emergency_power_id / enabling_*) — the civic process runs
     *    byte-identically with or without an active power;
     *  - NO form outside EMERGENCY_ENABLED_FORMS may cite a power as its
     *    enabling authority.
     *
     * @param  list<string>  $payloadKeys  top-level payload keys (lowercased by caller)
     */
    public static function assertEmergencyCivicProcessShield(
        string $canonicalFormId,
        array $payloadKeys,
        mixed $enablingType,
    ): void {
        if (in_array($canonicalFormId, self::EMERGENCY_PROTECTED_FORMS, true)) {
            foreach ($payloadKeys as $key) {
                if ($key === 'emergency_power_id' || str_starts_with($key, 'enabling_')) {
                    throw new ConstitutionalViolation(__(':canonicalformid is a protected civic process — emergency powers cannot touch it (offending key: :key). Elections, sessions, courts, residency, petitions, and records run identically under any emergency.', ['canonicalformid' => $canonicalFormId, 'key' => $key]),
                        'Art. II §7'
                    );
                }
            }
        }

        if ($enablingType === 'emergency_power'
            && ! in_array($canonicalFormId, self::EMERGENCY_ENABLED_FORMS, true)) {
            throw new ConstitutionalViolation(__(':canonicalformid is not declared as an emergency-enabled form — no undeclared handler may cite an emergency power as enabling authority.', ['canonicalformid' => $canonicalFormId]),
                'Art. II §7'
            );
        }
    }

    private function guardEmergencyCivicProcessShield(string $canonicalFormId, array $payload): void
    {
        self::assertEmergencyCivicProcessShield(
            $canonicalFormId,
            array_map(fn ($key) => strtolower((string) $key), array_keys($payload)),
            $payload['enabling_type'] ?? null,
        );
    }

    // -------------------------------------------------------------------------
    // referendum.shield (CLK-19, Art. II §6 — Phase C batch 2)
    // -------------------------------------------------------------------------

    /**
     * Pure form of the CLK-19 gate (pinned by ReferendumShieldTest): a
     * referendum act passed by POPULATION SUPERMAJORITY whose shield
     * election has not yet certified cannot be modified or repealed by
     * the legislature. A majority-passed referendum act is modifiable
     * same-term — at chamber supermajority (the F-LEG-034 vote class);
     * after the shield election certifies it is an ordinary law.
     */
    public static function assertReferendumActModifiable(
        bool $passedByPopulationSupermajority,
        bool $shieldElectionPending,
    ): void {
        if ($passedByPopulationSupermajority && $shieldElectionPending) {
            throw new ConstitutionalViolation(__('This act was passed by population supermajority — the legislature cannot modify or repeal it until the next general election certifies; the protection lapses there (CLK-19).'),
                'Art. II §6'
            );
        }
    }

    // -------------------------------------------------------------------------
    // social.public-square removal carve-outs (Phase K-1, Art. I)
    // -------------------------------------------------------------------------

    /**
     * F-SOC-003 — the ONLY way a public-square / hall post may be removed: a logged carve-out.
     * The public square cannot be censored (Art. I). A removal must name a real carve-out
     * (M-1 judicial order or M-2 rights protection) AND a justifying reference (a case/order
     * id) — viewpoint, "violates our values", or a removal with no order is refused. WHO may
     * invoke is the engine's role gate (R-19/R-20 judicial office); this enforces the carve-out
     * SHAPE, so a discretionary removal is structurally unrepresentable.
     */
    private function checkSocialRemoval(array $payload): void
    {
        $allowed = ['judicial_order', 'rights_protection'];
        $carveOut = is_string($payload['carve_out'] ?? null) ? $payload['carve_out'] : null;

        if ($carveOut === null || ! in_array($carveOut, $allowed, true)) {
            throw new ConstitutionalViolation(__('The public square cannot be censored — a post may be removed ONLY under a logged carve-out (a judicial order, or protecting another\'s rights), never on viewpoint or discretion.'),
                'Art. I'
            );
        }

        $reference = trim((string) ($payload['reference'] ?? ''));
        if ($reference === '') {
            throw new ConstitutionalViolation(__('A carve-out removal must cite its justifying order/case reference — a removal with no logged order is structurally impossible.'),
                'Art. I'
            );
        }
    }

    /**
     * F-SOC-004 — the M-5 PHYSICAL-LAW legal-compliance floor. This is content-NEUTRAL physical-law
     * compliance, NOT a viewpoint carve-out: World of Statecraft is an idealised world, but physical law
     * and the safety of operators take precedence. The basis set is a CLOSED, CODE-HARDENED enum (grown
     * only by code release, never by an in-game act). Six structural guards, mirroring checkSocialRemoval:
     *   (1) a closed legal_basis enum — a viewpoint/discretionary basis is unrepresentable;
     *   (2) the byte-destroying purge is reserved to a CSAM hash-match;
     *   (3) per-item only — a specific event is targeted, never a class / viewpoint / whole server;
     *   (4) operator-authenticated — a real, ACTIVE operator account (operator plane), never an office;
     *   (5) NO CSAM hash/locator carried in the payload (republishable harm) — list SOURCE only.
     */
    private function checkLegalComplianceRemoval(array $payload): void
    {
        $citation = 'A Fair Constitution — physical-law compliance floor (off-plane)';

        // (1) closed legal_basis enum.
        $allowed = ['csam_hashmatch', 'court_order_specific', 'true_threat'];
        $basis = is_string($payload['legal_basis'] ?? null) ? $payload['legal_basis'] : null;
        if ($basis === null || ! in_array($basis, $allowed, true)) {
            throw new ConstitutionalViolation(__('A legal-compliance removal must cite a physical-law basis (a CSAM hash-match, a specific court order, or a true threat) — a viewpoint or discretionary basis is structurally impossible. Disagreement with a physical law belongs in the real-world legal system.'),
                $citation
            );
        }

        // (2) ACTION_PURGE (irreversible local byte-DELETE) is reserved to a CSAM hash-match.
        $action = is_string($payload['action'] ?? null) ? $payload['action'] : null;
        if ($action === null || ! in_array($action, ['purge', 'soft_fail', 'hard_redact'], true)) {
            throw new ConstitutionalViolation(__('A legal-compliance removal must name a valid action.'), $citation);
        }
        if ($action === 'purge' && $basis !== 'csam_hashmatch') {
            throw new ConstitutionalViolation(__('The byte-destroying purge is reserved to a CSAM hash-match — a court order or true threat uses reversible content redaction, never an irreversible local DELETE.'),
                $citation
            );
        }

        // (3) per-item targeting only.
        $eventId = trim((string) ($payload['matrix_event_id'] ?? ''));
        if ($eventId === '') {
            throw new ConstitutionalViolation(__('A legal-compliance removal targets a SPECIFIC item (a single event) — never a class, a viewpoint, or a whole server. The floor is content-neutral and per-item.'),
                $citation
            );
        }

        // (4) operator-authenticated — a real, ACTIVE operator account on the operator plane.
        $operatorId = is_string($payload['operator_account_id'] ?? null) ? $payload['operator_account_id'] : null;
        $active = $operatorId !== null && \Illuminate\Support\Facades\DB::table('operator_accounts')
            ->where('id', $operatorId)
            ->where('status', 'active')
            ->whereNull('deleted_at')
            ->exists();
        if (! $active) {
            throw new ConstitutionalViolation(__('The physical-law compliance floor is exercised on the OPERATOR plane (an active operator account authenticated by key-possession) — it is not a constitutional office and carries no role code; a forged or absent operator is refused.'),
                $citation
            );
        }

        // (5) NO CSAM hash/locator may ride a filing or log — republishable harm. Transparency is the
        //     count + the list SOURCE only; matched_list_source names WHICH list, never the hash itself.
        //     Scanned recursively + case-insensitively so a nested / variant-case key cannot slip past
        //     (the engine's SENSITIVE_KEYS additionally guarantees a rejection can't seal it into the chain).
        $forbiddenKeys = ['hash', 'media_hash', 'locator', 'url', 'sha1', 'sha256', 'md5', 'pdq', 'photodna'];
        if ($this->payloadCarriesForbiddenKey($payload, $forbiddenKeys)) {
            throw new ConstitutionalViolation(__('A CSAM hash or locator may NEVER be carried in a filing or published log (republishable harm) — record the list SOURCE only.'),
                $citation
            );
        }

        // (5b) The two free-text fields reach durable artifacts (matched_list_source → the PUBLIC
        //     transparency body; statutory_citation → the trail). They may name a list / cite a statute
        //     but must NEVER smuggle a locator past guard (5): reject a URL or a hash-shaped value, and
        //     cap the length (a label/citation, not a payload).
        foreach (['matched_list_source' => 120, 'statutory_citation' => 300] as $field => $max) {
            $value = $payload[$field] ?? null;
            if ($value === null) {
                continue;
            }
            if (! is_string($value) || mb_strlen($value) > $max) {
                throw new ConstitutionalViolation(__('The :field is a short list label / statute citation, not a payload.', ['field' => $field]),
                    $citation
                );
            }
            if (preg_match('#://#', $value)                          // a URL / locator
                || preg_match('/[0-9a-f]{24,}/i', $value)            // a long hex hash (md5/sha1/sha256/pdq)
                || preg_match('#[A-Za-z0-9+/]{40,}={0,2}#', $value)) { // a base64 hash blob (e.g. PhotoDNA)
                throw new ConstitutionalViolation(__('A :field must be a list SOURCE / statute citation only — never a hash, locator, or URL (republishable harm).', ['field' => $field]),
                    $citation
                );
            }
        }
    }

    /** Recursive, case-insensitive scan for a forbidden key anywhere in a (possibly nested) payload. */
    private function payloadCarriesForbiddenKey(array $payload, array $forbidden): bool
    {
        foreach ($payload as $key => $value) {
            if (in_array(strtolower((string) $key), $forbidden, true)) {
                return true;
            }
            if (is_array($value) && $this->payloadCarriesForbiddenKey($value, $forbidden)) {
                return true;
            }
        }

        return false;
    }

    /**
     * F-LEG-034 filing gate: resolve the targeted law's shield state and
     * delegate to the pure assert. Runs PRE-VOTE — the rejection (with
     * citation) is recorded as a rejected=true chain row by the engine.
     */
    private function checkReferendumActModification(array $payload): void
    {
        $lawId = $payload['law_id'] ?? null;

        if (! is_string($lawId) || $lawId === '') {
            throw new ConstitutionalViolation(__('F-LEG-034 names the referendum act it modifies (law_id).'),
                'Art. II §6'
            );
        }

        $law = \Illuminate\Support\Facades\DB::table('laws')
            ->where('id', $lawId)
            ->whereNull('deleted_at')
            ->first(['origin', 'referendum_passed_by_supermajority', 'shield_expires_with_election_id']);

        if ($law === null) {
            throw new ConstitutionalViolation(__('F-LEG-034 targets an unknown law.'), 'Art. II §6');
        }

        if ($law->origin !== 'referendum') {
            throw new ConstitutionalViolation(__('F-LEG-034 modifies referendum-passed acts only — other laws amend through the bill path.'),
                'Art. II §6'
            );
        }

        $shieldPending = false;

        if ($law->shield_expires_with_election_id !== null) {
            $status = \Illuminate\Support\Facades\DB::table('elections')
                ->where('id', (string) $law->shield_expires_with_election_id)
                ->value('status');

            $shieldPending = $status !== null
                && ! in_array($status, ['certified', 'audit_rerun', 'final', 'cancelled'], true);
        }

        self::assertReferendumActModifiable(
            (bool) $law->referendum_passed_by_supermajority,
            $shieldPending,
        );
    }

    // -------------------------------------------------------------------------
    // Phase D — executive order scope rules (Art. III §2 · Art. II §7)
    // -------------------------------------------------------------------------

    /**
     * order.civic_process_protection (HARDENED, pure — pinned by
     * OrderScopeValidationTest): an executive order targeting the
     * electoral, judicial, or legislative process is rejected
     * UNCONDITIONALLY — no enabling instrument, including an active
     * emergency power, can reach a civic process (Art. II §7; the
     * mockups' rejected fixture: deferring a ranked-window opening).
     */
    public static function assertOrderCivicProcessProtection(string $targetDomain): void
    {
        if (in_array($targetDomain, self::ORDER_PROTECTED_DOMAINS, true)) {
            throw new ConstitutionalViolation(__('Executive orders cannot touch the :targetdomain — elections, courts, and legislatures run identically under any executive instrument, emergency powers included.', ['targetdomain' => str_replace('_', ' ', $targetDomain)]),
                'Art. II §7'
            );
        }
    }

    /**
     * settings.codetermination_ordering (Art. III §6 — Phase D): the
     * worker-representation thresholds must satisfy min < parity; the
     * linear interpolation between them is the constitutional scaling.
     */
    public static function assertCodeterminationOrdering(int $minEmployees, int $parityEmployees): void
    {
        if ($minEmployees >= $parityEmployees) {
            throw new ConstitutionalViolation(__('worker_rep_min_employees (:minemployees) must stay strictly below worker_rep_parity_employees (:parityemployees) — Art. III §6 scales worker representation linearly between the two.', ['minemployees' => (int) ($minEmployees), 'parityemployees' => (int) ($parityEmployees)]),
                'Art. III §6'
            );
        }
    }

    // -------------------------------------------------------------------------
    // Phase E — judiciary rules (Art. IV §1/§2; the Courts hook)
    // -------------------------------------------------------------------------

    /**
     * judiciary.equal_constituent_nomination (HARDENED — Art. IV §2): a
     * constituent-nominated court allocates an EQUAL number of judges to
     * EACH constituent jurisdiction. The map is nominating_jurisdiction_id
     * => seat count across all constituent_nominated seats; the counts must
     * be uniform. Asserted at seat allocation (creation writes equal slots)
     * AND re-asserted before the court can advance to `appointed`.
     *
     * @param  array<string, int>  $countsByConstituent
     */
    public static function assertEqualConstituentNomination(array $countsByConstituent): void
    {
        if ($countsByConstituent === []) {
            throw new ConstitutionalViolation(__('A constituent-nominated court allocates seats to its constituents — none were found (Art. IV §2: an equal number of Judges are nominated by each Constituent Jurisdiction).'),
                'Art. IV §2'
            );
        }

        $counts = array_values($countsByConstituent);

        if (max($counts) !== min($counts)) {
            throw new ConstitutionalViolation(__('Constituent nomination must be EQUAL across all constituents (Art. IV §2) — the allocation is uneven: :countsbyconstituent.', ['countsbyconstituent' => json_encode($countsByConstituent)]),
                'Art. IV §2'
            );
        }
    }

    /**
     * settings.judicial_civil_lockstep (HARDENED — Art. IV §1 · Art. II §9):
     * the judicial and civil appointment term lengths move in LOCKSTEP
     * (CLAUDE.md "Must stay in lockstep with civil"; CLK-09
     * semantics: lockstep_pair). A divergent pair is rejected. This is the
     * judiciary analogue of the D-2 codetermination_ordering relational
     * guard.
     */
    public static function assertJudicialCivilLockstep(int $judicialYears, int $civilYears): void
    {
        if ($judicialYears !== $civilYears) {
            throw new ConstitutionalViolation(__('judicial_appointment_years (:judicialyears) must equal civil_appointment_years (:civilyears) — judicial and civil appointments move in lockstep (Art. IV §1 · Art. II §9).', ['judicialyears' => (int) ($judicialYears), 'civilyears' => (int) ($civilYears)]),
                'Art. IV §1 · Art. II §9'
            );
        }
    }

    // -------------------------------------------------------------------------
    // Phase E — cases rules (Art. II §8 double jeopardy; Art. IV §4 panels)
    // -------------------------------------------------------------------------

    /**
     * double_jeopardy (HARDENED — Art. II §8): a criminal case may not be
     * re-filed against the same accused for the same act. Pure assert pinned
     * by DoubleJeopardyTest; the engine records the rejected=true chain row.
     *
     * "Any Individual who has been prosecuted for a criminal act cannot be
     * prosecuted for that same act again. All other Judgements can be
     * overturned only by proven contradictions in law and errors found in
     * the cases…" — non-criminal verdicts CAN be vacated (via the appeal
     * path); a CRIMINAL one is final.
     */
    public static function assertNoDoubleJeopardy(
        bool $isCriminal,
        bool $priorTerminalCriminalVerdictExists,
    ): void {
        if ($isCriminal && $priorTerminalCriminalVerdictExists) {
            throw new ConstitutionalViolation(__('This accused has already been prosecuted to a final verdict for this act — a criminal act cannot be prosecuted again.'),
                'Art. II §8'
            );
        }
    }

    /**
     * panel.size_invariants (HARDENED — Art. IV §4): a panel sat to a case is
     * "at least three (3), Odd in number, and scale with the severity…
     * Constitutional Questions of significant importance are heard by the
     * entire court." Pure assert pinned by PanelSizingTest / CaseLifecycleTest;
     * the panels.size CHECK (size >= 3 AND size % 2 = 1) is the DB belt. The
     * service computes size via PanelSizing::sizeFor and re-asserts HERE
     * before seating.
     */
    public static function assertPanelSize(int $size, bool $enBanc, string $severity, int $seatedJudges): void
    {
        if ($size < 3) {
            throw new ConstitutionalViolation(__('A panel sits at least three (3) judges (got :size).', ['size' => (int) ($size)]),
                'Art. IV §4'
            );
        }

        if ($size % 2 !== 1) {
            throw new ConstitutionalViolation(__('A panel sits an ODD number of judges (got :size).', ['size' => (int) ($size)]),
                'Art. IV §4'
            );
        }

        if ($size > $seatedJudges) {
            throw new ConstitutionalViolation(__('A panel of :size cannot exceed the :seatedjudges seated judges of the court.', ['size' => (int) ($size), 'seatedjudges' => (int) ($seatedJudges)]),
                'Art. IV §4'
            );
        }

        // A constitutional-major question is heard by the ENTIRE court (en
        // banc); any lesser severity is a sub-panel of it.
        if ($severity === 'constitutional_major' && ! $enBanc) {
            throw new ConstitutionalViolation(__('A Constitutional Question of significant importance is heard by the entire court (en banc).'),
                'Art. IV §4'
            );
        }
    }

    /**
     * F-IND-017 / F-ADV-001 filing gate: a CRIMINAL re-filing against the same
     * accused for the same act (a prior case that reached a terminal criminal
     * verdict, double_jeopardy_locked=true) is barred PRE-COMMIT (Art. II §8).
     * The DB-read-in-validator posture follows the F-LEG-034 CLK-19 precedent;
     * the same-act match is structural in E (same accused + same prior-case
     * reference). A CIVIL re-filing on the same facts is NEVER barred.
     */
    private function checkCaseFiling(array $payload): void
    {
        if (($payload['kind'] ?? null) !== 'criminal') {
            return; // double jeopardy is criminal-only (Art. II §8)
        }

        // Same-act reference: the accused (an individual party user) + the
        // prior case this filing reopens (priors_case_id). A re-filing must
        // name the prior criminal case it would re-prosecute; absent one,
        // there is nothing to bar (a fresh accusation is justiciable).
        $accusedUserId = $payload['accused_user_id'] ?? null;

        if (! is_string($accusedUserId) || $accusedUserId === '') {
            return; // no named accused individual to match against
        }

        // A terminal criminal verdict exists for this accused on a prior,
        // double-jeopardy-locked criminal case in the same judiciary (the
        // structural same-act floor; semantic "same act" is judicial).
        $priorExists = \Illuminate\Support\Facades\DB::table('cases as c')
            ->join('case_parties as p', 'p.case_id', '=', 'c.id')
            ->where('c.kind', 'criminal')
            ->where('c.double_jeopardy_locked', true)
            ->whereNull('c.deleted_at')
            ->where('p.party_user_id', $accusedUserId)
            ->where('p.party_role', 'accused')
            ->whereNull('p.deleted_at')
            ->when(
                isset($payload['judiciary_id']) && is_string($payload['judiciary_id']),
                fn ($q) => $q->where('c.judiciary_id', $payload['judiciary_id']),
            )
            ->when(
                isset($payload['prior_case_id']) && is_string($payload['prior_case_id']),
                fn ($q) => $q->where('c.id', $payload['prior_case_id']),
            )
            ->exists();

        self::assertNoDoubleJeopardy(true, $priorExists);
    }

    /**
     * F-EXE-005 filing gate: delegate to the ExecutiveOrderService
     * preflight — it resolves the acting context, runs the three scope
     * rules (rule 3 via the pure assert above), and on violation PERSISTS
     * the rejection artifacts before rethrowing (design §D
     * "rejection-on-record"; the DB-read-in-validator posture follows the
     * F-LEG-034 CLK-19 precedent).
     */
    private function checkExecutiveOrder(array $payload): void
    {
        // Drafts save without scope validation; issuance validates.
        if (($payload['action'] ?? 'issue') === 'revoke') {
            return; // revocation scope-checks in the service
        }

        app(\App\Services\Executive\ExecutiveOrderService::class)->preflight($payload);
    }

    // -------------------------------------------------------------------------
    // Phase D — organizations rules (Art. III §5/§6; PHASE_D_DESIGN_organizations)
    // -------------------------------------------------------------------------

    /**
     * orgs.fair_market_floor (HARDENED — Art. III §5): a monopoly
     * acquisition pays AT OR ABOVE the recorded fair-market floor. A
     * below-floor compensation filing is rejected pre-commit with the
     * citation (the engine records the rejected=true chain entry); the
     * org_conversions CHECK is the DB belt.
     */
    public static function assertFairMarketCompensation(?float $floor, ?float $compensation): void
    {
        if ($floor === null || $compensation === null) {
            throw new ConstitutionalViolation(__('A monopoly acquisition records the fair-market floor before compensation, and the compensation itself — both are constitutional facts.'),
                'Art. III §5'
            );
        }

        if ($compensation < $floor) {
            throw new ConstitutionalViolation(__('Compensation :compensation is below the recorded fair-market floor :floor — monopoly acquisition requires fair-market compensation to the prior owners.', ['compensation' => \App\Support\ReaderLanguage::number($compensation, 2), 'floor' => \App\Support\ReaderLanguage::number($floor, 2)]),
                'Art. III §5'
            );
        }
    }

    /**
     * orgs.mutual_consent (WF-ORG-06): an ownership transfer proceeds
     * only on BOTH consents — from-side and to-side. The only ownership
     * path that overrides owner consent is monopoly acquisition, which is
     * a conversion (Art. III §5), never a transfer.
     */
    public static function assertTransferConsents(bool $fromConsented, bool $toConsented): void
    {
        if (! $fromConsented || ! $toConsented) {
            throw new ConstitutionalViolation(__('An ownership transfer requires the consent of BOTH parties — nothing moves on one signature.'),
                'Art. I · WF-ORG-06 · as implemented'
            );
        }
    }

    /**
     * F-IND-012 — type whitelist: Common Good Corporations are created by
     * LEGISLATURES (F-LEG-019), never self-registered (Art. III §5). The
     * rejection carries the citation pre-commit.
     */
    private function checkOrganizationRegistration(array $payload): void
    {
        if (($payload['type'] ?? null) === 'common_good_corp') {
            throw new ConstitutionalViolation(__('A Common Good Corporation is created by a legislative act (F-LEG-019) — it can never be self-registered.'),
                'Art. III §5'
            );
        }
    }

    /**
     * F-ORG-001 'manage_document_package' — the package key may never
     * collide with a canonical/alias constitutional form ID: self-managed
     * internal forms live ABOVE the constitutional floor and can never
     * override it.
     */
    private function checkOrgProfileManagement(array $payload): void
    {
        if (($payload['action'] ?? null) !== 'manage_document_package') {
            return;
        }

        $key = strtoupper(trim((string) ($payload['key'] ?? '')));

        if ($key !== '' && \App\Domain\Forms\FormRegistry::exists($key)) {
            throw new ConstitutionalViolation(__('Document package key [:key] collides with a constitutional form ID — self-managed internal forms live above the constitutional floor and can never override it.', ['key' => $key]),
                'CGA Forms Catalog · as implemented'
            );
        }
    }

    /**
     * F-LEG-026 filing gates (Art. III §5): the proposal records the
     * fair-market floor + published basis BEFORE any vote; the completion
     * filing's compensation must meet the recorded floor (DB-read posture
     * per the F-LEG-034 CLK-19 precedent).
     */
    private function checkMonopolyAcquisition(array $payload): void
    {
        $action = $payload['action'] ?? 'propose';

        if ($action === 'propose') {
            $floor = $payload['fair_market_floor'] ?? null;

            if (! is_numeric($floor) || (float) $floor <= 0
                || trim((string) ($payload['fair_market_basis'] ?? '')) === '') {
                throw new ConstitutionalViolation(__('A monopoly acquisition records the fair-market floor and its published valuation basis BEFORE any vote — fair-market compensation is the constitutional condition.'),
                    'Art. III §5'
                );
            }

            return;
        }

        if ($action === 'record_compensation') {
            $conversion = \Illuminate\Support\Facades\DB::table('org_conversions')
                ->where('id', (string) ($payload['conversion_id'] ?? ''))
                ->whereNull('deleted_at')
                ->first(['fair_market_floor']);

            $compensation = $payload['compensation'] ?? null;

            self::assertFairMarketCompensation(
                $conversion?->fair_market_floor !== null ? (float) $conversion->fair_market_floor : null,
                is_numeric($compensation) ? (float) $compensation : null,
            );
        }
    }

    /**
     * F-LEG-027 — Art. III §5 irreversibility gate, pre-vote: no
     * reorganization/sale payload may carry an ip_-prefixed or reclaim
     * key — a public-domain dedication can never be privatized, and the
     * attempt itself is rejected on the record.
     */
    private function checkCgcReorgSale(array $payload): void
    {
        foreach (array_keys($payload) as $key) {
            $lower = strtolower((string) $key);

            if (str_starts_with($lower, 'ip_') || str_contains($lower, 'reclaim')) {
                throw new ConstitutionalViolation(__('CGC public-domain dedications are irreversible — no reorganization or sale may reclaim or privatize dedicated intellectual property (offending key: :key).', ['key' => $key]),
                    'Art. III §5'
                );
            }
        }
    }

    // -------------------------------------------------------------------------
    // rights.automatic
    // -------------------------------------------------------------------------

    /**
     * Art. I — residency is the ONLY gate on voting and candidacy. Any
     * attempt to attach eligibility conditions to the residency forms is a
     * constitutional violation, regardless of who files.
     */
    /**
     * Art. II §8 (HARDENED) — no filing, on any form, may carry a key that
     * makes an act of citizenship cost money.
     *
     * Runs FIRST in check() and against EVERY form, at any nesting depth: a
     * fee smuggled into payload['meta']['fee'] spends exactly as well as one
     * at the top level, and the older rights-automatic guard inspects only
     * top-level keys.
     *
     * Note what this does NOT forbid: `amount`, `price`, `rate`, `principal`,
     * `total`. The economy moves money constantly and lawfully. What is
     * forbidden is a charge levied on the act of filing itself — the toll
     * between a person and their rights.
     */
    private function guardNoFee(string $canonicalFormId, array $payload): void
    {
        $offender = $this->findFeeKey($payload);

        if ($offender === null) {
            return;
        }

        throw new ConstitutionalViolation(__(':canonicalformid may not carry a charge for filing (offending key: :offender). Individuals cannot be compelled to pay taxes, fees, liens, or costs to exercise their Civic Rights and Obligations.', ['canonicalformid' => $canonicalFormId, 'offender' => $offender]),
            'Art. II §8'
        );
    }

    /** Depth-first scan for a fee-shaped key. Returns the dotted path or null. */
    private function findFeeKey(array $payload, string $prefix = ''): ?string
    {
        foreach ($payload as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix . '.' . $key;

            if (is_string($key) && in_array(strtolower($key), self::NO_FEE_FORMS, true)) {
                return $path;
            }

            if (is_array($value)) {
                $found = $this->findFeeKey($value, $path);

                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    private function guardAutomaticRights(string $canonicalFormId, array $payload): void
    {
        if (! in_array($canonicalFormId, self::RIGHTS_AUTOMATIC_FORMS, true)) {
            return;
        }

        foreach (array_keys($payload) as $key) {
            if (in_array(strtolower((string) $key), self::FORBIDDEN_ELIGIBILITY_KEYS, true)) {
                throw new ConstitutionalViolation(__(':canonicalformid may never carry eligibility conditions beyond jurisdictional association (offending key: :key).', ['canonicalformid' => $canonicalFormId, 'key' => $key]),
                    'Art. I'
                );
            }
        }
    }
}
