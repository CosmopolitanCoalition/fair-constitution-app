// relationship-roles lane (W-0492): the label of a relationship word. A starting word has a
// translated label. A word a person added is shown as they wrote it.
export function wordLabel(t, te, word) {
    if (!word) return '';
    if (te(`c_personal.hro_rel_${word}`)) return t(`c_personal.hro_rel_${word}`);
    if (te(`c_personal.rrl_tie_word_${word}`)) return t(`c_personal.rrl_tie_word_${word}`);
    return word;
}
