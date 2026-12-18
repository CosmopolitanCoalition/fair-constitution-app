/* ============================================================================
   CGA — Components/Community/civicWords.js

   Plain words for the states the community pages show (lane R4). Every key is
   written out in full, so the catalogue scans see each one, and an unknown
   state reads "not known", never its code.

     const w = civicWords(t);
     w.electionStatus('approval_open')   -> 'Approval vote open'
     w.step('done')                      -> 'done'
   ============================================================================ */

/** @param {Function} t  vue-i18n t of the calling page */
export function civicWords(t) {
    const pick = (map, key) => (Object.prototype.hasOwnProperty.call(map, key) ? map[key]() : t('c_civic_frame.stage_unknown'));

    const ELECTION_STATUS = {
        scheduled: () => t('c_frame.civ_status_scheduled'),
        approval_open: () => t('c_frame.civ_status_approval_open'),
        finalist_cutoff: () => t('c_frame.civ_status_finalist_cutoff'),
        ranked_open: () => t('c_frame.civ_status_ranked_open'),
        voting_closed: () => t('c_frame.civ_status_voting_closed'),
        tabulating: () => t('c_frame.civ_status_tabulating'),
        certified: () => t('c_frame.civ_status_certified'),
        audit_rerun: () => t('c_frame.civ_status_audit_rerun'),
        final: () => t('c_frame.civ_status_final'),
        cancelled: () => t('c_frame.civ_status_cancelled'),
    };
    const PHASE = {
        approval: () => t('c_civic_frame.phase_approval'),
        ranked: () => t('c_civic_frame.phase_ranked'),
        certifying: () => t('c_civic_frame.phase_certifying'),
    };
    const STEP = {
        done: () => t('c_civic_frame.step_done'),
        now: () => t('c_civic_frame.step_now'),
        later: () => t('c_civic_frame.step_later'),
        stopped: () => t('c_civic_frame.step_stopped'),
    };
    const ELECTION_STAGE = {
        candidates: () => t('c_civic_frame.est_candidates'),
        open: () => t('c_civic_frame.est_open'),
        ranked: () => t('c_civic_frame.est_ranked'),
        count: () => t('c_civic_frame.est_count'),
        seated: () => t('c_civic_frame.est_seated'),
    };

    const CANDIDACY = {
        registered: () => t('c_civic_frame.cand_registered'),
        validated: () => t('c_civic_frame.cand_validated'),
        in_pool: () => t('c_civic_frame.cand_in_pool'),
        finalist: () => t('c_civic_frame.cand_finalist'),
        elected: () => t('c_civic_frame.cand_elected'),
        rejected: () => t('c_civic_frame.cand_rejected'),
        withdrawn: () => t('c_civic_frame.cand_withdrawn'),
        non_finalist: () => t('c_civic_frame.cand_non_finalist'),
        defeated: () => t('c_civic_frame.cand_defeated'),
    };

    const ORG_TYPE = {
        political_party: () => t('c_civic_frame.org_political_party'),
        business: () => t('c_civic_frame.org_business'),
        nonprofit: () => t('c_civic_frame.org_nonprofit'),
        common_good_corp: () => t('c_civic_frame.org_common_good_corp'),
        informal: () => t('c_civic_frame.org_informal'),
    };

    return {
        /** An organization type in words; a value that is not a type code passes through as it is. */
        orgType: (s) => (Object.prototype.hasOwnProperty.call(ORG_TYPE, s) ? ORG_TYPE[s]() : s),
        electionStatus: (s) => pick(ELECTION_STATUS, s),
        candidacy: (s) => pick(CANDIDACY, s),
        phase: (p) => pick(PHASE, p),
        step: (s) => pick(STEP, s),
        /** The five stages the design draws, in order: [{ key, label }]. */
        electionStages: () => Object.keys(ELECTION_STAGE).map((key) => ({ key, label: ELECTION_STAGE[key]() })),
    };
}

/* The engine's election states (ElectionController::machine) as the five stages of the design. */
export const ELECTION_STAGE_OF = Object.freeze({
    scheduled: 'candidates', approval_open: 'open', finalist_cutoff: 'open', ranked_open: 'ranked',
    voting_closed: 'count', tabulating: 'count', audit_rerun: 'count', certified: 'seated', final: 'seated',
});
