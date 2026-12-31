/** The folders a person went through on the Media page, first to last. It lives as long as the app is open. */
let trail = [''];
/** What the page showed when it opened the last folder. Back makes the page new, and it goes on with these. */
export const shelf = { library: 'default', source: null };

/** A folder is opened. */
export function goDown(path) { trail.push(path); }
/** True when the folder before this one is `path`, so Back leads there. */
export const cameFrom = path => trail.length > 1 && trail[trail.length - 2] === path;
/** The page stands in `path` again after Back. Answers the folder the person came out of, or null when this is a new visit. */
export function backTo(path) {
    const at = trail.lastIndexOf(path, trail.length - 2);
    if (trail.length < 2 || at < 0) { trail = [path]; return null; }
    const from = trail[at + 1];
    trail = trail.slice(0, at + 1);
    return from;
}
