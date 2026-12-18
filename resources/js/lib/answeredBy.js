// Lane wb-turn-model: what answered one stored turn of the assistant.
//
// The node stores a short brain key with each answer (AssistantService::ANSWERED_BY) and, where the
// brain knew it, the model name. The Talk page shows them as a small label under the answer.
// A row from an older node has no key, and gets no label.

/** The brain keys the node stores. The same list as AssistantService::ANSWERED_BY. */
export const ANSWERED_BY = ['rules', 'local', 'own', 'subkey', 'node', 'program', 'agent', 'main'];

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

/** The facts of one message: the message itself, or its stored meta field. Empty when unknown. */
function factsOf(m) {
    if (!m || m.role !== 'assistant') return {};
    if (m.answered_by !== undefined || m.relay_note !== undefined) return m;
    if (typeof m.meta !== 'string' || m.meta === '') return {};
    try {
        const facts = JSON.parse(m.meta);
        return facts && typeof facts === 'object' ? facts : {};
    } catch {
        return {};
    }
}

/* Lane typed-relay. A satellite box sent the question to the person's main box and the main box did not
   answer, so this box answered by itself. The note is a fixed code. The words come from the i18n file. */
export const RELAY_NOTES = ['main_unreachable'];

/** The note of one message in plain words, through the i18n function t. Empty when there is none. */
export function relayNote(m, t) {
    const note = factsOf(m).relay_note;

    return RELAY_NOTES.includes(note) ? t('c_personal.jarvis_main_no_answer') : '';
}
