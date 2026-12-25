// W-1113: the messages of a saved chat on the Assistant page, and the models it can be set to.
//
// The node sends the newest page of messages. Older pages come on request. These functions join the
// pages, so a message never shows two times and a page that was read stays on the screen.

const unseen = (list, seen) => {
    const ids = new Set(seen.map((m) => m.id));

    return list.filter((m) => m.id !== 'pending' && !ids.has(m.id));
};

/** The messages on the screen with one older page in front of them. */
export function joinOlder(shown, page) {
    return [...unseen(page, shown), ...shown];
}

/**
 * The messages on the screen after a turn: the older ones stay and the newest page takes the end.
 * When the two do not touch, another device added more than one page. Then only the newest page shows,
 * so the screen never hides a gap.
 */
export function joinNewest(shown, page) {
    const ids = new Set(page.map((m) => m.id));
    if (!shown.some((m) => ids.has(m.id))) return [...page];

    return [...unseen(shown, page), ...page];
}

/** The connections with a label in the language of the screen. A shared connection keeps the name its owner gave it. */
const NAMED = { local: 'jarvis_brain_local', own: 'jarvis_brain_main', main: 'jarvis_brain_main', program: 'jarvis_brain_program', agent: 'jarvis_brain_agent', rules: 'jarvis_brain_rules' };

/**
 * The model choices of a chat: the connections of the person, and the choice in use when it is not one
 * of them any more, so the form always shows what is set.
 *
 * @param {Array<{key: string, name: string, model: ?string}>} brains
 * @param {string} chosen the choice in use, or an empty text
 * @param {(key: string) => string} t
 */
export function brainChoices(brains, chosen, t) {
    const label = (b) => {
        const name = NAMED[b.key] ? t(`c_personal.${NAMED[b.key]}`) : b.name || b.key;

        return b.model && b.model !== name ? `${name} (${b.model})` : name;
    };
    const list = [...brains];
    if (chosen && !list.some((b) => b.key === chosen)) list.push({ key: chosen, name: chosen, model: null });

    return list.map((b) => ({ key: b.key, label: label(b) }));
}
