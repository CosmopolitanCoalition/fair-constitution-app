/**
 * Reads and writes the text of a mesh address (W-0495). The same rules as app/Support/AddressText.php.
 *
 * The left part of an address is a person or a group. The right part is a chain of places, read
 * from the right. The forms:
 *
 *   mailbox  Alex@rivers.meck.nc.usa.earth       a person or a group at a place, or at an own domain
 *            Alex+work@rivers.meck.nc.usa.earth  the same with a sub-profile
 *   web      Alex.rivers.meck.nc.usa.earth       the web profile: a dot in place of the @
 *   unique   Alex+7k3q-9f2m-x1b8+home@earth      a generated id, then an alias the holder chose
 *   place    @rivers.meck.nc.usa.earth           a place alone. One label with no @ is also a place
 *
 * A full address ends with the mesh root. A short address leaves the root out. The web form has
 * no sub-profile, because a host name cannot hold a plus sign.
 */
export const FORMS = ['mailbox', 'web', 'unique', 'place'];
export const MAX_LABELS = 12;
export const MAX_LENGTH = 320;

const LABEL = /^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/;
const UNIQUE = /^[0-9a-hjkmnp-tv-z]{4}-[0-9a-hjkmnp-tv-z]{4}-[0-9a-hjkmnp-tv-z]{4}$/;
const trimDots = text => String(text ?? '').replace(/^[\s.]+|[\s.]+$/g, '');

/** One label in lower case, or null when the text is not a label. */
export function labelOf(text) {
    const clean = String(text ?? '').trim().toLowerCase();
    return LABEL.test(clean) ? clean : null;
}

/** A chain of places in its stored form: lower case, labels joined by dots. Null when it is not one. */
export function chainOf(text) {
    const clean = trimDots(text).toLowerCase();
    if (clean === '' || clean.length > 255) return null;
    const labels = clean.split('.');
    if (labels.length > MAX_LABELS || labels.some(l => !LABEL.test(l))) return null;
    return clean;
}

/** Is this text a generated id? */
export function isUnique(text) {
    return UNIQUE.test(String(text ?? '').trim().toLowerCase());
}

/** Takes the mesh root off the right end of a chain. Returns [chain, root or null]. */
export function stripRoot(chain, roots = []) {
    for (const raw of roots) {
        const root = trimDots(raw).toLowerCase();
        if (root !== '' && chain.endsWith(`.${root}`)) return [chain.slice(0, -(root.length + 1)), root];
    }
    return [chain, null];
}

function parts(form, name, subs, unique, alias, chain, root) {
    return { form, name, local: name === null ? null : name.toLowerCase(), subs, unique, alias, chain, labels: chain.split('.'), root };
}

/** A text with no @: one label is a place. More labels are the web profile of the first label. */
function parseDotted(text, roots) {
    const typed = trimDots(text);
    const [stripped, root] = stripRoot(typed.toLowerCase(), roots);
    const whole = chainOf(stripped);
    if (whole === null) return null;
    const labels = whole.split('.');
    if (labels.length === 1) return parts('place', null, [], null, null, whole, root);
    return parts('web', typed.slice(0, labels[0].length), [], null, null, labels.slice(1).join('.'), root);
}

/**
 * Reads an address text. Returns null when the text is not an address. `name` keeps the letter
 * case that was typed. `root` is the mesh root the text ended with, or null for a short address.
 */
export function parse(text, roots = []) {
    const clean = String(text ?? '').trim();
    if (clean === '' || clean.length > MAX_LENGTH) return null;

    const at = clean.lastIndexOf('@');
    if (at === -1) return parseDotted(clean, roots);

    const left = clean.slice(0, at);
    const [right, root] = stripRoot(trimDots(clean.slice(at + 1)).toLowerCase(), roots);
    const chain = chainOf(right);
    if (chain === null || left.includes('@')) return null;
    if (left.trim() === '') return parts('place', null, [], null, null, chain, root);

    const pieces = left.split('+').map(p => p.trim());
    if (pieces.some(p => labelOf(p) === null)) return null;
    const name = pieces[0];
    const rest = pieces.slice(1).map(p => p.toLowerCase());

    if (rest.length > 0 && isUnique(rest[0])) {
        if (rest.length > 2) return null;
        return parts('unique', name, [], rest[0], rest[1] ?? null, chain, root);
    }
    return parts('mailbox', name, rest, null, null, chain, root);
}

/**
 * Writes an address text from its parts. Returns null when a part the form needs is missing.
 * With a root the full address is written. With no root the short address is written.
 */
export function print(given, form = null, root = null) {
    const kind = form ?? given?.form ?? 'mailbox';
    const chain = chainOf(typeof given?.chain === 'string' ? given.chain : null);
    if (chain === null || !FORMS.includes(kind)) return null;
    const cleanRoot = root === null ? '' : trimDots(root).toLowerCase();
    const right = cleanRoot === '' ? chain : `${chain}.${cleanRoot}`;
    // A place is written with a leading @, so it does not read back as a web profile.
    if (kind === 'place') return `@${right}`;

    const name = typeof given?.name === 'string' ? given.name.trim() : '';
    if (labelOf(name) === null) return null;
    if (kind === 'web') return `${name}.${right}`;
    if (kind === 'unique') {
        const unique = String(given?.unique ?? '').toLowerCase();
        if (!isUnique(unique)) return null;
        const alias = labelOf(typeof given?.alias === 'string' ? given.alias : null);
        return `${name}+${unique}${alias === null ? '' : `+${alias}`}@${right}`;
    }

    let left = name;
    for (const raw of given?.subs ?? []) {
        const sub = labelOf(typeof raw === 'string' ? raw : null);
        if (sub === null) return null;
        left += `+${sub}`;
    }
    return `${left}@${right}`;
}
