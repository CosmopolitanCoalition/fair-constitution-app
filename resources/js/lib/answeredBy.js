// Lane wb-turn-model: what answered one stored turn of the assistant.
//
// The node stores a short brain key with each answer (AssistantService::ANSWERED_BY) and, where the
// brain knew it, the model name. The Talk page shows them as a small label under the answer.
// A row from an older node has no key, and gets no label.

/** The brain keys the node stores. The same list as AssistantService::ANSWERED_BY. */
export const ANSWERED_BY = ['rules', 'local', 'own', 'subkey', 'node', 'program', 'agent'];

/**
 * The brain key and model of one message, or null. The key is read from the message itself, or from
 * its stored facts (the meta field) when the node sent the row as it is stored.
 */
export function answeredBy(m) {
    if (!m || m.role !== 'assistant') return null;
    let by = m.answered_by;
    let model = m.answered_model;
    if (by === undefined && typeof m.meta === 'string' && m.meta !== '') {
        try {
            const facts = JSON.parse(m.meta);
            by = facts?.answered_by;
            model = facts?.answered_model;
        } catch {
            return null;
        }
    }
    if (!ANSWERED_BY.includes(by)) return null;

    return { key: by, model: typeof model === 'string' && model.trim() !== '' ? model.trim() : null };
}

/** The label of one message in plain words, through the i18n function t. Empty when nothing is known. */
export function answeredLabel(m, t) {
    const a = answeredBy(m);
    if (!a) return '';
    const who = t(`c_personal.jarvis_by_${a.key}`);

    return a.model ? t('c_personal.jarvis_by_model', { who, model: a.model }) : who;
}
