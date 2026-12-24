import { say } from './say.js';

/* Election kinds in plain words — mirrors Election::kindLabel() (PHP). Never show the raw enum. */
const LABELS = {
    general: 'general election',
    special: 'special election',
    executive: 'executive election',
    judicial: 'judicial election',
    referendum: 'referendum',
    org_board_owner: 'board election (owner seats)',
    org_board_worker: 'board election (worker seats)',
    restoration: 'restoration election',
};

/*
 * A component may pass its vue-i18n `t`. Without it lib/say.js reads the same
 * keys. Keys are literal so the wiring pin can resolve them.
 */
export function electionKindLabel(kind, t) {
    if (typeof t !== 'function') t = say;
    const fallback = LABELS[kind] ?? say('c_pagewords.election_of_kind', '{kind} election', { kind: String(kind ?? '').replace(/_/g, ' ') });
    if (!LABELS[kind]) return fallback;
    const localized = {
        general: t('c_gap_legislature.election_kind.general', 'general election'),
        special: t('c_gap_legislature.election_kind.special', 'special election'),
        executive: t('c_gap_legislature.election_kind.executive', 'executive election'),
        judicial: t('c_gap_legislature.election_kind.judicial', 'judicial election'),
        referendum: t('c_gap_legislature.election_kind.referendum', 'referendum'),
        org_board_owner: t('c_gap_legislature.election_kind.org_board_owner', 'board election (owner seats)'),
        org_board_worker: t('c_gap_legislature.election_kind.org_board_worker', 'board election (worker seats)'),
        restoration: t('c_gap_legislature.election_kind.restoration', 'restoration election'),
    };
    return localized[kind] ?? fallback;
}
