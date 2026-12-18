/* ============================================================================
   CGA — Components/Community/legWords.js

   Plain words for the states the legislature pages show (lane R4b): sessions,
   committees and their meetings, votes, removal proceedings, referendums and
   emergency powers. It sits beside civicWords.js and follows its rule: every
   key is written out in full, so the catalogue scans see each one, and an
   unknown state reads "not known", never its code.

     const lw = legWords(t);
     lw.committee('seated')     -> 'Seated'
     lw.removalKind('censure')  -> 'Censure'
   ============================================================================ */

/** @param {Function} t  vue-i18n t of the calling page */
export function legWords(t) {
    const has = (map, key) => Object.prototype.hasOwnProperty.call(map, key);
    const pick = (map, key) => (has(map, key) ? map[key]() : t('c_civic_frame.stage_unknown'));

    const SESSION = {
        scheduled: () => t('c_civic_frame.ses_scheduled'),
        open: () => t('c_civic_frame.ses_open'),
        adjourned: () => t('c_civic_frame.ses_adjourned'),
        failed_quorum: () => t('c_civic_frame.ses_failed_quorum'),
        cancelled: () => t('c_civic_frame.ses_cancelled'),
    };
    const COMMITTEE = {
        created: () => t('c_civic_leg.lw_cm_created'),
        seated: () => t('c_civic_leg.lw_cm_seated'),
        dissolved: () => t('c_civic_leg.lw_cm_dissolved'),
    };
    const SEAT = {
        allocated: () => t('c_civic_leg.lw_seat_allocated'),
        assigned: () => t('c_civic_leg.lw_seat_assigned'),
        tie_broken: () => t('c_civic_leg.lw_seat_tie_broken'),
        seated: () => t('c_civic_leg.lw_seat_seated'),
        vacated: () => t('c_civic_leg.lw_seat_vacated'),
    };
    const MEETING = {
        scheduled: () => t('c_civic_leg.lw_mt_scheduled'),
        open: () => t('c_civic_leg.lw_mt_open'),
        adjourned: () => t('c_civic_leg.lw_mt_adjourned'),
        closed: () => t('c_civic_leg.lw_mt_closed'),
        cancelled: () => t('c_civic_leg.lw_mt_cancelled'),
    };
    const CAST = {
        yes: () => t('c_civic_leg.lw_cast_yes'),
        no: () => t('c_civic_leg.lw_cast_no'),
        abstain: () => t('c_civic_leg.lw_cast_abstain'),
    };
    const OUTCOME = {
        adopted: () => t('c_civic_leg.lw_out_adopted'),
        failed: () => t('c_civic_leg.lw_out_failed'),
        tied: () => t('c_civic_leg.lw_out_tied'),
        open: () => t('c_civic_leg.lw_out_open'),
        closed: () => t('c_civic_leg.lw_out_closed'),
    };
    const STAGE = {
        committee: () => t('c_civic_leg.lw_stage_committee'),
        floor: () => t('c_civic_leg.lw_stage_floor'),
    };
    const REMOVAL_KIND = {
        impeachment: () => t('c_civic_leg.lw_rk_impeachment'),
        censure: () => t('c_civic_leg.lw_rk_censure'),
        expulsion: () => t('c_civic_leg.lw_rk_expulsion'),
        judge_removal: () => t('c_civic_leg.lw_rk_judge_removal'),
        executive_removal: () => t('c_civic_leg.lw_rk_executive_removal'),
    };
    const REMOVAL_STATUS = {
        opened: () => t('c_civic_leg.lw_rs_opened'),
        presiding_designated: () => t('c_civic_leg.lw_rs_presiding_designated'),
        voted: () => t('c_civic_leg.lw_rs_voted'),
        closed: () => t('c_civic_leg.lw_rs_closed'),
    };
    const REFERENDUM = {
        queued: () => t('c_civic_leg.lw_rf_queued'),
        scheduled: () => t('c_civic_leg.lw_rf_scheduled'),
        voted: () => t('c_civic_leg.lw_rf_voted'),
        passed: () => t('c_civic_leg.lw_rf_passed'),
        failed: () => t('c_civic_leg.lw_rf_failed'),
        invalidated: () => t('c_civic_leg.lw_rf_invalidated'),
    };
    const EMERGENCY = {
        active: () => t('c_civic_leg.lw_em_active'),
        renewed: () => t('c_civic_leg.lw_em_renewed'),
        expired: () => t('c_civic_leg.lw_em_expired'),
        under_review: () => t('c_civic_leg.lw_em_under_review'),
        narrowed: () => t('c_civic_leg.lw_em_narrowed'),
        struck: () => t('c_civic_leg.lw_em_struck'),
        terminated: () => t('c_civic_leg.lw_em_terminated'),
        revoked: () => t('c_civic_leg.lw_em_revoked'),
    };

    return {
        session: (s) => pick(SESSION, s),
        committee: (s) => pick(COMMITTEE, s),
        seat: (s) => pick(SEAT, s),
        meeting: (s) => pick(MEETING, s),
        cast: (s) => pick(CAST, s),
        outcome: (s) => pick(OUTCOME, s),
        /** A vote stage in words; an unknown stage passes through as it is. */
        stage: (s) => (has(STAGE, s) ? STAGE[s]() : s),
        removalKind: (s) => pick(REMOVAL_KIND, s),
        removalStatus: (s) => pick(REMOVAL_STATUS, s),
        referendum: (s) => pick(REFERENDUM, s),
        emergency: (s) => pick(EMERGENCY, s),
        /** The committee seat path in order: [{ key, label }]. */
        seatSteps: () => ['allocated', 'assigned', 'seated'].map((key) => ({ key, label: SEAT[key]() })),
    };
}
