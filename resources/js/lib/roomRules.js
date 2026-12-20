// W-0504: the rules of a room of messages. An admin of the room sets who reads the earlier
// messages and who the admins are. The server checks every change again.

export const HISTORIES = ['all', 'joined'];
export const ADMIN_MODES = ['everyone', 'one', 'few'];

// The people an admin set names. "everyone" names nobody: every person in the room is an admin.
export function pickedFor(mode, picked) {
    if (mode === 'everyone') return [];
    if (mode === 'one') return picked.slice(0, 1);
    return picked;
}

// Null when the admin set may be sent, or the catalogue key of the sentence that says what is missing.
export function adminProblem(mode, picked) {
    if (mode === 'one' && picked.length !== 1) return 'c_personal.rrl_need_one';
    if (mode === 'few' && picked.length < 2) return 'c_personal.rrl_need_few';
    return null;
}

// The request body. `listName` is the name the room kind uses for the list of admins.
export function rulesBody(history, mode, picked, listName) {
    return { history, admins: mode, [listName]: pickedFor(mode, picked) };
}
