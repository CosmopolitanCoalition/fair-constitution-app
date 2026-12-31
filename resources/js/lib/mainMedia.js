/*
 * Lane main-media: the Media page of a helper box lists and plays the owner's own library on the
 * main box. These are the pure parts: the source choice, the player item for a file of the main
 * box, and the sentence for a refusal. The page does the requests.
 */

export const HERE = 'here';
export const MAIN = 'main';

/** The address the main box gives for one file: its own address, then /sound/out/ and the token. */
const ADDRESS = /^https?:\/\/[^\s/?#]+(\/[^\s?#]*)?\/sound\/out\/[A-Za-z0-9]{48}$/;

/** The source choice of the page. Empty when the main box is not offered, so the page shows no choice. */
export function sourceChoices(mainBox) {
    if (!mainBox) return [];
    return [
        { id: HERE, key: 'c_personal.mmb_this_box' },
        { id: MAIN, key: 'c_personal.mmb_main_box', name: mainBox.name || '' },
    ];
}

/** True when the text is an address of a file on the main box. */
export const isMainAddress = address => typeof address === 'string' && ADDRESS.test(address);

/**
 * The player item for one file of the main box. The address is the player's source, so the player
 * opens the main box directly. The path carries a mark, so it never meets a file of this box.
 * Null when the answer holds no usable address.
 */
export function mainPlayItem(entry, answer) {
    if (!entry || entry.dir || !answer || !isMainAddress(answer.address)) return null;
    const kind = answer.kind === 'audio' || answer.kind === 'video' ? answer.kind : entry.kind;
    if (kind !== 'audio' && kind !== 'video') return null;
    return { name: answer.name || entry.name, kind, dir: false, path: `main:${entry.path}`, src: answer.address, play: 'direct', source: MAIN };
}

/**
 * The files of one folder of the main box as the player's list, so the next song or film follows by itself. The one the
 * person picked has its address already. Each other file asks for its address when its turn comes (/media/main/open).
 */
export function mainPlayList(items, picked) {
    return (items || []).filter(i => !i.dir && (i.kind === 'audio' || i.kind === 'video')).map(i => (`main:${i.path}` === picked.path ? picked
        : { name: i.name, kind: i.kind, dir: false, path: `main:${i.path}`, src: `/workspace/media/main/open?path=${encodeURIComponent(i.path)}`, play: 'direct', source: MAIN }));
}

/** The player's list from a spoken "play" that the main box answered: "main:" and the files in JSON. Empty when it is not one. */
export function mainActList(arg) {
    if (typeof arg !== 'string' || !arg.startsWith('main:')) return [];
    try {
        const said = JSON.parse(arg.slice(5)).filter(i => i && typeof i.path === 'string');
        const at = said.find(i => i.at);
        return mainPlayList(said, {}).map(i => (at && i.path === `main:${at.path}` ? { ...i, at: true } : i));
    } catch { return []; }
}

/** The player's list from a spoken "play" on this box: "mix:" and the files in JSON. The one with "at" plays first. Empty when it is not one. */
export function mixActList(arg) {
    if (typeof arg !== 'string' || !arg.startsWith('mix:')) return [];
    try {
        return JSON.parse(arg.slice(4)).filter(i => i && typeof i.path === 'string' && (i.kind === 'audio' || i.kind === 'video')).map(i => ({ name: i.name, kind: i.kind, dir: false, path: i.path, ...(i.at ? { at: true } : {}) }));
    } catch { return []; }
}

/** The folder above a path. The top folder is the empty path. */
export const parentPath = path => (path || '').split('/').filter(Boolean).slice(0, -1).join('/');

/**
 * The sentence for a refused or failed request. The server names a text key. A key of this lane
 * is used as it is. Any other answer is the "did not answer" sentence.
 */
export function mainFault(t, body) {
    const key = body && typeof body.message_key === 'string' && body.message_key.startsWith('c_personal.mmb_') ? body.message_key : 'c_personal.mmb_no_answer';
    return t(key);
}
