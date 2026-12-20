/* ============================================================================
   CGA — Components/Judiciary/caseWords.js

   Plain words for the states of a court case (lane R4c), for the court pages
   of the Community space. Every key is written out in full, so the catalogue
   scans see each one; an unknown state reads "Stage not known", never its code.

     const w = caseWords(t);
     w.state('jury_empaneled')  -> { tone: 'info', icon: 'users', text: 'Jury seated' }
     w.path()                   -> the general path of a case as step rows
   ============================================================================ */

/** @param {Function} t  vue-i18n t of the calling page */
export function caseWords(t) {
    const STATE = {
        filed: ['muted', 'file-text', () => t('c_civic_courts.cs_filed')],
        accepted: ['info', 'check', () => t('c_civic_courts.cs_accepted')],
        paneled: ['info', 'users', () => t('c_civic_courts.cs_paneled')],
        jury_empaneled: ['info', 'users', () => t('c_civic_courts.cs_jury_empaneled')],
        heard: ['info', 'scale', () => t('c_civic_courts.cs_heard')],
        deliberation: ['info', 'lock', () => t('c_civic_courts.cs_deliberation')],
        decided: ['warn', 'scale', () => t('c_civic_courts.cs_decided')],
        sentenced: ['warn', 'scale', () => t('c_civic_courts.cs_sentenced')],
        closed: ['ok', 'check', () => t('c_civic_courts.cs_closed')],
        dismissed: ['muted', 'x', () => t('c_civic_courts.cs_dismissed')],
        appealed: ['warn', 'flag', () => t('c_civic_courts.cs_appealed')],
        verdict_stands: ['ok', 'scale', () => t('c_civic_courts.cs_verdict_stands')],
    };
    const PATH = {
        filed: () => t('c_civic_courts.cp_filed'),
        accepted: () => t('c_civic_courts.cp_accepted'),
        paneled: () => t('c_civic_courts.cp_paneled'),
        heard: () => t('c_civic_courts.cp_heard'),
        deliberation: () => t('c_civic_courts.cp_deliberation'),
        judgement: () => t('c_civic_courts.cp_judgement'),
        opinion: () => t('c_civic_courts.cp_opinion'),
        appeal: () => t('c_civic_courts.cp_appeal'),
    };
    return {
        /** A case state as a chip: { tone, icon, text }. */
        state(s) {
            const e = Object.prototype.hasOwnProperty.call(STATE, s) ? STATE[s] : null;
            return e ? { tone: e[0], icon: e[1], text: e[2]() } : { tone: 'muted', icon: 'minus', text: t('c_civic_frame.stage_unknown') };
        },
        /** The general path of a case, filing to appeal: [{ key, label }]. */
        path: () => Object.keys(PATH).map((key) => ({ key, label: PATH[key]() })),
    };
}
