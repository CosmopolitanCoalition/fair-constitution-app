// relationship-roles lane (W-0492): the label of a relationship word. A starting word has a
// translated label. A word a person added is shown as they wrote it.
const HOUSEHOLD_WORDS = ['partner', 'parent', 'child', 'relative', 'housemate', 'carer', 'friend', 'guest'];

export function wordLabel(t, te, word) {
    if (!word) return '';
    // Only a starting word has a label. Other keys with the same prefix are not labels of words.
    if (HOUSEHOLD_WORDS.includes(word) && te(`c_personal.hro_rel_${word}`)) return t(`c_personal.hro_rel_${word}`);
    if (word === 'coworker' && te('c_personal.rrl_tie_word_coworker')) return t('c_personal.rrl_tie_word_coworker');
    return word;
}
